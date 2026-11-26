<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles;
use Kanboard\Plugin\Lifeboat\Core\ConfigLines;
use Kanboard\Plugin\Lifeboat\Core\Copy\CopyPlan;
use Kanboard\Plugin\Lifeboat\Core\Copy\RowCopier;
use Kanboard\Plugin\Lifeboat\Core\Copy\Verifier;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Identity;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\Export\Exporter;
use Kanboard\Plugin\Lifeboat\Core\Export\Snapshot;
use Kanboard\Plugin\Lifeboat\Core\Fs\InFlight;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Core\Policy;
use Kanboard\Plugin\Lifeboat\Core\Schema\TargetSchemaBuilder;
use PDO;
use Pimple\Container;

/**
 * Container key `lifeboatMove`: move the live database to another engine (spec: Flows → Move, steps 1–5;
 * Decisions 3, 5, 13, 14; rulings R40–R45). The source is never written, apart from the lease and the log row.
 *
 * The target is Connection::open() settings. A SQLite target (ruling R42) is a bare file name matching
 * SQLITE_NAME, created in DATA_DIR (never a path: UI and CLI alike); it must not exist or be an empty regular
 * file, and a symlink is refused. Settings a connection string cannot carry (Connection's own checks, a SQLite name
 * that is not one) are InvalidArgumentException before anything is tried. Any connect or authentication failure
 * is target_unreachable {engine} (ruling R43): the driver's message is never shown, logged or chained.
 *
 * check() answers the target's identity (Core\Db\Identity) for the admin to confirm. It refuses target_is_source
 * when that is the running Kanboard's database (SQLite: the realpath of DB_FILENAME) and target_not_empty when the
 * target has any table. It writes nothing and takes no lock.
 *
 * run() holds run.lock from start to end (rulings R21, R25, R44), then:
 *  1. the plugins whose schemas the target gets (ruling R40): Lifeboat always, and every installed plugin that
 *     ships Schema/<TargetEngine>.php. A plugin with tables here but no schema for the target engine is
 *     table_unowned {plugin, engine}, before anything is written. A source table none of those schemas creates
 *     (ruling R51) is table_unowned {table, tables}, here too (assertSourceTablesOwned()). Free disk for the local
 *     writes is checked here too (assertDiskSpace(): disk_space);
 *  2. the target again: the identity must equal $confirmedIdentity (else target_is_source {reason:
 *     identity_changed}: the settings now reach another database than the one confirmed), must not be the
 *     source's, and the target must have no table;
 *  3. with $lease: the maintenance lease (its one-time unlock code to $onLeaseCode), then the drain (ruling R38:
 *     DRAIN_SECONDS for requests already running, else requests_running). Without it, neither: writes made
 *     during the copy are not carried over;
 *  4. the snapshot (Core\Export\Snapshot) of the source, read once to count and hash every table but
 *     Policy::NEVER_COPIED and lifeboat_lease;
 *  5. the target schema, built in this process by Kanboard's own migrations (TargetSchemaBuilder, cache in
 *     DATA_DIR/lifeboat/schema-cache). The target's migrations write its own version rows;
 *  6. the pre-flight against the built target, before any row is written: MySQL case folding and the value scan
 *     (ValueChecks: length_exceeded, nul_in_text, invalid_utf8, float_range);
 *  7. the copy (RowCopier, the restore's copier) from the snapshot, Lifeboat's own tables included, verified
 *     before commit (Verifier: counts, hashes, orphans);
 *  8. the snapshot ends, the lease is released, `migrate ok` is logged, and the report carries the config lines.
 *
 * The lease is released in one `finally`, whatever happened (the source was never changed); a release that fails
 * is the warning lease_not_released. A failure is logged `migrate fail`. The target is left as it is, never
 * dropped: after step 5 it holds the built schema (and, before a rollback, nothing else), so the next attempt
 * needs an empty database again. $onFailure hears {code, phase, target_state}: `untouched` (nothing was created
 * or built), `created_empty` (this run created the SQLite target file, still empty; a retry may use it) or
 * `left_as_is` (the schema was built).
 *
 * Log rows (ruling R45) hold the two engines, the elapsed seconds and the first 12 hex of sha256(identity), plus
 * the error code and phase on a failure: never the identity, host, port, database name, user or password.
 */
class MoveService extends Base
{
    /** Ruling R42: a SQLite target's file name, created in DATA_DIR. */
    public const SQLITE_NAME = '/^[a-z0-9][a-z0-9._-]{0,62}\.sqlite$/D';

    /** The settings a target takes (Connection::open's, less `timeout`); the ssl_* files only where allowed. */
    public const SETTINGS = ['driver', 'hostname', 'port', 'username', 'password', 'database', 'filename', 'ssl_key', 'ssl_cert', 'ssl_ca'];
    private const FILE_SETTINGS = ['ssl_key', 'ssl_cert', 'ssl_ca'];

    /** Ruling R38/R44: how long a move with the lease waits for requests already running. */
    public const DRAIN_SECONDS = 30.0;

    /** Seconds a target connection may take before it counts as unreachable. */
    public const CONNECT_TIMEOUT = 10;

    private const ENGINES = ['sqlite', 'mysql', 'postgres'];
    private const DIALECTS = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'];

    /** @var array<string, TempFiles> runs in flight: their tmp/ (the SQLite snapshot copy) is emptied at shutdown */
    private static array $inFlight = [];
    private static bool $shutdownRegistered = false;

    private float $drainSeconds;

    /** @var \Closure(string): (int|float|false) */
    private \Closure $freeBytes;

    /**
     * @param ?\Closure(string): (int|float|false) $freeBytes free bytes under a directory; disk_free_space() unless a
     *     test says otherwise (false: unknown)
     */
    public function __construct(Container $container, ?float $drainSeconds = null, ?\Closure $freeBytes = null)
    {
        parent::__construct($container);
        $this->drainSeconds = $drainSeconds ?? self::DRAIN_SECONDS;
        $this->freeBytes = $freeBytes ?? static fn (string $dir): float|false => @disk_free_space($dir);
    }

    /**
     * A target's settings from outside (the wizard's form, the CLI's JSON): SETTINGS keys only, each a string (a
     * port may be an integer), null meaning unset, and a driver Lifeboat moves to. The ssl_* settings name files on
     * this server, so only the CLI passes $files; the web never takes a path (constraints). Everything else is
     * Connection's to check.
     *
     * @throws \InvalidArgumentException an unknown key, a value of another type, an unsupported driver
     */
    public static function settingsFrom(array $raw, bool $files = false): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            if (!in_array($key, self::SETTINGS, true) || (!$files && in_array($key, self::FILE_SETTINGS, true))) {
                throw new \InvalidArgumentException('Unknown target setting');
            }
            if ($value === null) {
                continue;
            }
            if ($key === 'port' && is_int($value)) {
                $value = (string) $value;
            }
            if (!is_string($value)) {
                throw new \InvalidArgumentException('A target setting is not a string');
            }
            $out[$key] = $value;
        }
        self::engine($out);

        return $out;
    }

    /**
     * The config lines run() would report for $targetSettings (ConfigLines::for, a SQLite name resolved to its path
     * in DATA_DIR), for a page that is sent before the run ends. Connects to nothing.
     *
     * @return array{config: list<string>, env: list<string>}
     */
    public function configLines(array $targetSettings): array
    {
        $engine = self::engine($targetSettings);

        return ConfigLines::for($engine === 'sqlite' ? ['driver' => 'sqlite', 'filename' => $this->sqlitePath($targetSettings)] : $targetSettings);
    }

    /**
     * @return array{identity: string, engine: string} the target's identity, shown to the admin to confirm
     * @throws LifeboatException target_is_source, target_not_empty, target_unreachable
     */
    public function check(array $targetSettings): array
    {
        $engine = self::engine($targetSettings);
        if ($engine === 'sqlite') {
            $path = $this->sqlitePath($targetSettings);
            $identity = 'sqlite:'.$path;
            $this->notSource($identity);
            self::assertFreshFile($path);

            return ['identity' => $identity, 'engine' => $engine];
        }
        $pdo = $this->connect($engine, $targetSettings);
        $identity = $this->probe($engine, fn () => Identity::of($pdo));
        $this->notSource($identity);
        $this->assertEmpty($engine, $pdo);

        return ['identity' => $identity, 'engine' => $engine];
    }

    /**
     * @param string $confirmedIdentity check()'s identity, as the admin confirmed it
     * @param bool $lease take the maintenance lease and drain (on by default in the wizard; `--no-lease` skips it)
     * @param ?callable(string): void $onLeaseCode receives the one-time unlock code right after the lease is taken
     * @param ?callable(string): void $onPhase told each phase as it starts (target, lease, drain, snapshot, build,
     *     preflight, copy), once run.lock is held; whatever it throws is ignored
     * @param ?callable(array): void $onFailure receives {code, phase, target_state}, plus `lease: held` when the
     *     lease could not be released, right before the throw; whatever it throws is ignored
     */
    public function run(array $targetSettings, string $confirmedIdentity, bool $lease, ?int $userId, ?callable $onLeaseCode = null, ?callable $onPhase = null, ?callable $onFailure = null): MoveReport
    {
        $started = hrtime(true);
        $phase = 'target';
        $enter = static function (string $next) use (&$phase, $onPhase): void {
            $phase = $next;
            if ($onPhase !== null) {
                try {
                    $onPhase($next);
                } catch (\Throwable) {
                }
            }
        };
        self::longRunning();
        $engine = self::engine($targetSettings);
        $sourceEngine = $this->env()->driver();
        $base = ['from' => $sourceEngine, 'to' => $engine, 'target' => substr(hash('sha256', $confirmedIdentity), 0, 12)];
        $lock = null;
        $leased = false;
        $leaseStuck = false;
        $drain = null;
        $snapshot = null;
        $tmp = null;
        $run = null;
        $created = false;
        $built = false;
        try {
            try {
                $lock = RunLock::acquire($this->paths()->runLock(), 'move');
                $enter('target');
                $plugins = $this->env()->plugins();
                $schemas = $this->schemaPlugins($engine, $plugins);
                $this->assertSourceTablesOwned($schemas);
                $tmp = $this->tempFiles();
                $this->assertDiskSpace($sourceEngine, $tmp, $engine === 'sqlite' ? dirname($this->sqlitePath($targetSettings)) : null);
                [$target, $settings] = $this->openTarget($engine, $targetSettings, $confirmedIdentity, $created);

                if ($lease) {
                    $enter('lease');
                    $code = $this->lease()->acquire('move', $userId);
                    $leased = true;
                    Lease::own();
                    if ($onLeaseCode !== null) {
                        $onLeaseCode($code);
                    }
                    unset($code);
                    $enter('drain');
                    $drain = InFlight::drain($this->paths()->inFlight(), $this->drainSeconds);
                }

                $enter('snapshot');
                $tmp->sweep();
                $run = self::track($tmp);
                $snapshot = new Snapshot();
                $read = $snapshot->begin($this->env()->pdo(), $tmp);
                [$manifest, $sourceInfo] = $this->describe($read, $sourceEngine, $plugins);
                $rowsFor = fn (string $table) => self::rows($read, $sourceInfo[$table]);

                $enter('build');
                $built = true;
                (new TargetSchemaBuilder($this->env()->rootDir(), $this->paths()->schemaCache()))->build($target, $engine, $schemas);

                $enter('preflight');
                $plan = CopyPlan::forMove(new Introspector($target), $manifest);
                $preflight = (new Preflight($rowsFor))->forMove($manifest, $plan, $engine);
                $blocking = $preflight->firstBlocking();
                if ($blocking !== null) {
                    throw new LifeboatException($blocking['id'], $blocking['detail']);
                }

                $enter('copy');
                $warnings = (new RowCopier($target))->replace($plan, $rowsFor, fn () => (new Verifier())->verify($target, $plan, $manifest, $rowsFor));
            } finally {
                // The read transaction ends before anything writes to the source (lease, log). The lease goes
                // whatever happened: the source was never changed, so there is nothing for it to protect.
                unset($read, $rowsFor);
                $snapshot?->end();
                if ($leased) {
                    try {
                        $this->lease()->release();
                        $leased = false;
                    } catch (\Throwable) {
                        $leaseStuck = true;
                    }
                }
            }

            if ($leaseStuck) {
                $warnings[] = 'lease_not_released';
            }
            $seconds = self::seconds($started);
            $report = new MoveReport($sourceEngine, $engine, $plan->tables, $seconds, ConfigLines::for($settings), $warnings, $lease, $preflight);
            $this->log()->addSafely('migrate', 'ok', $base + ['seconds' => $seconds], $userId);

            return $report;
        } catch (\Throwable $e) {
            $code = LogModel::errorCode($e);
            $this->log()->addSafely('migrate', 'fail', $base + ['seconds' => self::seconds($started), 'code' => $code, 'phase' => $phase], $userId);
            if ($onFailure !== null) {
                try {
                    // The lease could not be released: Kanboard stays in maintenance until the admin unlocks it.
                    $onFailure(['code' => $code, 'phase' => $phase, 'target_state' => $built ? 'left_as_is' : ($created ? 'created_empty' : 'untouched')] + ($leaseStuck ? ['lease' => 'held'] : []));
                } catch (\Throwable) {
                }
            }
            throw $e;
        } finally {
            Lease::disown();
            if ($drain !== null) {
                InFlight::end($drain);
            }
            $tmp?->sweep();
            if ($run !== null) {
                unset(self::$inFlight[$run]);
            }
            if ($lock !== null) {
                RunLock::release($lock);
            }
        }
    }

    /**
     * Free disk for the move's local writes, before any is made, as the Exporter checks a backup's: a SQLite source
     * is copied whole into tmp/ (Snapshot's VACUUM INTO), and a SQLite target fills a file in DATA_DIR. Each needs
     * the source's size (Exporter::tableBytes); two on one device need the sum. Unknown free space (false) does not
     * refuse.
     *
     * @param ?string $targetDir the SQLite target's directory (DATA_DIR), null for a server target
     * @throws LifeboatException disk_space {need, free, where: tmp|data}
     */
    private function assertDiskSpace(string $sourceEngine, TempFiles $tmp, ?string $targetDir): void
    {
        $writes = [];
        if ($sourceEngine === 'sqlite') {
            $writes['tmp'] = $tmp->dir();
        }
        if ($targetDir !== null) {
            $writes['data'] = $targetDir;
        }
        if ($writes === []) {
            return;
        }
        $size = Exporter::tableBytes($this->env()->pdo());
        $needs = [];
        foreach ($writes as $where => $dir) {
            $device = @stat($dir)['dev'] ?? $dir;
            $needs[$device] = ($needs[$device] ?? 0) + $size;
            $free = ($this->freeBytes)($dir);
            if ($free !== false && $free < $needs[$device]) {
                throw new LifeboatException('disk_space', ['need' => $needs[$device], 'free' => (int) $free, 'where' => $where]);
            }
        }
    }

    /**
     * Ruling R40: Lifeboat always, and every installed plugin shipping Schema/<Engine>.php for $engine, by name.
     *
     * @param list<array{name: string, version: string, has_tables: bool}> $plugins
     * @return list<array{name: string, dir: string}>
     * @throws LifeboatException table_unowned {plugin, engine}: a plugin with tables and no schema for $engine
     */
    private function schemaPlugins(string $engine, array $plugins): array
    {
        $dialect = self::DIALECTS[$engine];
        $dir = rtrim($this->env()->pluginsDir(), '/');
        $out = ['Lifeboat' => ['name' => 'Lifeboat', 'dir' => dirname(__DIR__)]];
        foreach ($plugins as $p) {
            $name = (string) $p['name'];
            if (strtolower($name) === 'lifeboat') {
                continue;
            }
            if (is_file($dir.'/'.$name.'/Schema/'.$dialect.'.php')) {
                $out[$name] = ['name' => $name, 'dir' => $dir.'/'.$name];
            } elseif ($p['has_tables']) {
                throw new LifeboatException('table_unowned', ['plugin' => $name, 'engine' => $engine]);
            }
        }
        ksort($out, SORT_STRING);

        return array_values($out);
    }

    /**
     * Ruling R51: a source table that no schema the move builds creates (a plugin removed, its table left behind)
     * is refused here, before the target is touched, the lease is taken or anything is built. Which tables the build
     * creates is read off a scratch build in memory: SQLite, with each of $schemas' Schema/Sqlite.php. When that
     * cannot tell (a plugin ships no SQLite schema, or a scratch migration fails), nothing is refused here: the copy
     * plan refuses such a table after the build instead, by name (table_unowned {table}). There is no skip.
     *
     * @param list<array{name: string, dir: string}> $schemas schemaPlugins()
     * @throws LifeboatException table_unowned {table, tables}: the first and every unowned source table, sorted
     */
    private function assertSourceTablesOwned(array $schemas): void
    {
        foreach ($schemas as $plugin) {
            if (!is_file($plugin['dir'].'/Schema/Sqlite.php')) {
                return;
            }
        }
        try {
            $scratch = Connection::open(['driver' => 'sqlite', 'filename' => ':memory:']);
            (new TargetSchemaBuilder($this->env()->rootDir(), $this->paths()->schemaCache()))->build($scratch, 'sqlite', $schemas);
            $built = array_flip((new Introspector($scratch))->tables());
        } catch (\Throwable) {
            return;
        }
        $unowned = [];
        foreach ((new Introspector($this->env()->pdo()))->tables() as $table) {
            if (!isset($built[$table]) && !in_array($table, Policy::NEVER_COPIED, true) && $table !== Policy::LEASE_TABLE) {
                $unowned[] = $table;
            }
        }
        if ($unowned !== []) {
            throw new LifeboatException('table_unowned', ['table' => $unowned[0], 'tables' => $unowned]);
        }
    }

    /**
     * The target for run(): its identity checked against the confirmed one and the source's, and empty. A SQLite
     * file is created (0600) only once its name and identity check out.
     *
     * @param bool $created set once this run has created the SQLite target file (empty until the copy)
     * @return array{0: PDO, 1: array} the connection, and the settings for the config lines
     */
    private function openTarget(string $engine, array $settings, string $confirmed, bool &$created): array
    {
        if ($engine === 'sqlite') {
            $path = $this->sqlitePath($settings);
            $this->sameIdentity($confirmed, 'sqlite:'.$path);
            $this->notSource($confirmed);
            $created = $this->createSqlite($path);
            $settings = ['driver' => 'sqlite', 'filename' => $path];
            $pdo = $this->connect($engine, $settings);
            // The file opened is the file checked (no link swapped in between).
            $this->sameIdentity($confirmed, $this->probe($engine, fn () => Identity::of($pdo)));
        } else {
            $pdo = $this->connect($engine, $settings);
            $this->sameIdentity($confirmed, $this->probe($engine, fn () => Identity::of($pdo)));
        }
        $this->notSource($confirmed);
        $this->assertEmpty($engine, $pdo);

        return [$pdo, $settings];
    }

    private function sameIdentity(string $confirmed, string $identity): void
    {
        if (!hash_equals($confirmed, $identity)) {
            throw new LifeboatException('target_is_source', ['reason' => 'identity_changed']);
        }
    }

    /** @throws LifeboatException target_is_source */
    private function notSource(string $identity): void
    {
        if (hash_equals($this->sourceIdentity(), $identity)) {
            throw new LifeboatException('target_is_source');
        }
    }

    /** The running Kanboard's database: SQLite by the realpath of DB_FILENAME (through the glue), else Identity. */
    private function sourceIdentity(): string
    {
        $env = $this->env();
        if ($env->driver() === 'sqlite') {
            try {
                return Identity::ofSqliteFile($env->dbFilename());
            } catch (\InvalidArgumentException) {
                // No file (`:memory:`): nothing a target file can be.
                return 'sqlite:'.$env->dbFilename();
            }
        }

        return Identity::of($env->pdo());
    }

    /** @throws LifeboatException target_not_empty when the target has any table */
    private function assertEmpty(string $engine, PDO $pdo): void
    {
        if (!$this->probe($engine, fn () => (new Introspector($pdo))->isEmpty())) {
            throw new LifeboatException('target_not_empty');
        }
    }

    /**
     * Ruling R42: realpath(DATA_DIR)/<name>, for a name matching SQLITE_NAME (else InvalidArgumentException).
     * Whether a file is already there is assertFreshFile()'s, after the source check: the source's own file would
     * otherwise read as merely not empty.
     */
    private function sqlitePath(array $settings): string
    {
        $name = (string) ($settings['filename'] ?? '');
        if (preg_match(self::SQLITE_NAME, $name) !== 1) {
            throw new \InvalidArgumentException('A SQLite target is a file name such as kanboard.sqlite, created in the data directory');
        }
        $dir = realpath($this->env()->dataDir());
        if ($dir === false || !is_dir($dir)) {
            throw new LifeboatException('archive_invalid', ['reason' => 'io', 'where' => 'lifeboat']);
        }
        return $dir.'/'.$name;
    }

    /** An existing target file must be an empty regular file: a link, a directory or content is target_not_empty {reason: file}. */
    private static function assertFreshFile(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && (!is_file($path) || filesize($path) !== 0))) {
            throw new LifeboatException('target_not_empty', ['reason' => 'file']);
        }
    }

    /**
     * Creates the SQLite target file (0600) unless it is already there; it must then be an empty regular file.
     *
     * @return bool true when this call created the file
     */
    private function createSqlite(string $path): bool
    {
        $created = false;
        if (!file_exists($path) && !is_link($path)) {
            $old = umask(0077);
            try {
                $fh = @fopen($path, 'x');
            } finally {
                umask($old);
            }
            if ($fh !== false) {
                fclose($fh);
                $created = true;
            }
        }
        self::assertFreshFile($path);
        if (!is_file($path)) {
            throw new LifeboatException('target_unreachable', ['engine' => 'sqlite']);
        }

        return $created;
    }

    /**
     * Ruling R43: a connection to the target, or target_unreachable {engine} with nothing of the driver's error
     * (its message can carry a server banner or the host). Malformed settings stay InvalidArgumentException.
     */
    private function connect(string $engine, array $settings): PDO
    {
        $settings['driver'] = $engine;
        $settings['timeout'] ??= self::CONNECT_TIMEOUT;
        try {
            return Connection::open($settings);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new LifeboatException('target_unreachable', ['engine' => $engine]);
        }
    }

    /**
     * Runs a query on the target: a database error there (a role that may not read the catalogue, a dropped
     * connection) is target_unreachable {engine} too, never the driver's message.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function probe(string $engine, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (LifeboatException|\InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new LifeboatException('target_unreachable', ['engine' => $engine]);
        }
    }

    /**
     * The source as an archive manifest would describe it, read from the snapshot: every table but
     * Policy::NEVER_COPIED and the lease, with its row count, hash, columns and float precision (as ArchiveWriter
     * records them), and each table's TableInfo for reading it again.
     *
     * @param list<array{name: string, version: string, has_tables: bool}> $plugins
     * @return array{0: Manifest, 1: array<string, TableInfo>}
     */
    private function describe(PDO $read, string $sourceEngine, array $plugins): array
    {
        $introspector = new Introspector($read);
        $tables = [];
        $info = [];
        foreach ($introspector->tables() as $name) {
            if (in_array($name, Policy::NEVER_COPIED, true) || $name === Policy::LEASE_TABLE) {
                continue;
            }
            $t = $introspector->table($name);
            $columns = array_keys($t->columns);
            $precision = array_filter(array_map(fn (array $c) => $c['float'], $t->columns), fn ($p) => $p !== null);
            $hasher = new TableHasher($columns, $precision);
            foreach (self::rows($read, $t) as $row) {
                try {
                    $hasher->add($row);
                } catch (\JsonException) {
                    throw self::invalidUtf8($t, $row, $hasher->rows() + 1);
                }
            }
            $tables[] = ['name' => $name, 'rows' => $hasher->rows(), 'sha256' => $hasher->digest(), 'columns' => $columns, 'float_precision' => $precision];
            $info[$name] = $t;
        }
        $manifest = new Manifest(bin2hex(random_bytes(16)), time(), $this->env()->kanboardVersion(), $sourceEngine, $plugins, $tables, [], false);

        return [$manifest, $info];
    }

    /**
     * Final review I2 / ruling R52: a row the hash pass cannot encode, as the pre-flight's invalid_utf8 finding
     * {code, table, column, id} (the id only for one integer key, as ValueChecks), never the value. A row with no
     * such column (nothing else should fail to encode) keeps the table and its read-order row.
     *
     * @param array<string, int|string|null> $row
     */
    private static function invalidUtf8(TableInfo $t, array $row, int $ordinal): LifeboatException
    {
        $key = $t->intPrimaryKey ? $t->primaryKey[0] : null;
        foreach ($row as $column => $value) {
            if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                $id = $key !== null && is_int($row[$key] ?? null) ? $row[$key] : null;

                return new LifeboatException('invalid_utf8', ['findings' => [['code' => 'invalid_utf8', 'table' => $t->name, 'column' => (string) $column, 'id' => $id]], 'truncated' => false]);
            }
        }

        return new LifeboatException('invalid_utf8', ['table' => $t->name, 'row' => $ordinal]);
    }

    /** @return \Generator<int, array<string, int|string|null>> */
    private static function rows(PDO $pdo, TableInfo $info): \Generator
    {
        foreach ((new RowReader($pdo, $info))->rows() as $row) {
            yield Normaliser::row($row, $info);
        }
    }

    /** @throws \InvalidArgumentException for an engine Lifeboat does not move to */
    private static function engine(array $settings): string
    {
        $engine = (string) ($settings['driver'] ?? '');
        if (!in_array($engine, self::ENGINES, true)) {
            throw new \InvalidArgumentException('Unsupported database driver');
        }

        return $engine;
    }

    private static function seconds(int $started): float
    {
        return round((hrtime(true) - $started) / 1e9, 3);
    }

    /** No time limit, and a closed browser tab does not stop the run. */
    private static function longRunning(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        ignore_user_abort(true);
    }

    /** TempFiles on DATA_DIR/lifeboat/tmp, which must resolve inside the Lifeboat root. */
    private function tempFiles(): TempFiles
    {
        $tmp = new TempFiles($this->paths()->tmp());
        $root = realpath($this->paths()->root());
        if ($root === false || !str_starts_with($tmp->dir(), $root.'/')) {
            throw new \LogicException('The temp directory is outside the Lifeboat directory');
        }

        return $tmp;
    }

    /** Registers this run's tmp/ for the shutdown function (a fatal skips every finally). */
    private static function track(TempFiles $tmp): string
    {
        $run = bin2hex(random_bytes(8));
        self::$inFlight[$run] = $tmp;
        if (!self::$shutdownRegistered) {
            register_shutdown_function([self::class, 'onShutdown']);
            self::$shutdownRegistered = true;
        }

        return $run;
    }

    /** Empties tmp/ of every move still in flight (the SQLite snapshot copy; this process holds their run lock). */
    public static function onShutdown(): void
    {
        foreach (self::$inFlight as $run => $tmp) {
            unset(self::$inFlight[$run]);
            try {
                $tmp->sweep();
            } catch (\Throwable) {
            }
        }
    }

    private function paths(): Paths
    {
        return $this->container['lifeboatPaths'];
    }

    private function env(): Environment
    {
        return $this->container['lifeboatEnv'];
    }

    private function lease(): Lease
    {
        return $this->container['lifeboatLease'];
    }

    private function log(): LogModel
    {
        return $this->container['lifeboatLog'];
    }
}
