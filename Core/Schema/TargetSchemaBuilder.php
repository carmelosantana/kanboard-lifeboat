<?php
namespace Kanboard\Plugin\Lifeboat\Core\Schema;

use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PDO;
use RuntimeException;

/**
 * Builds a move target's schema in this process with the target engine's own migrations (spec "Move to another
 * engine", step 2).
 *
 * Kanboard's engine schema files all declare `namespace Schema`, and the source engine's is already loaded, so the
 * target engine's app/Schema/<Engine>.php (and the Migration.php it requires) is copied into the cache under
 * Lifeboat\TargetSchema\<Engine>, and each plugin's Schema/<Engine>.php under
 * Lifeboat\TargetSchema\<Engine>\Plugin\<Name>. The copy rewrites exactly two anchored lines (ruling R39): the
 * namespace line and Kanboard's literal Migration require, pointed at the cached Migration copy. Anything else that
 * could load code or switch namespace (another namespace, require or include, a second Migration reference) is
 * refused with archive_invalid. A plugin schema may also load its own code (ruling R47): each
 * `require_once __DIR__.'/../<rel>.php';` line, inside a function body too, becomes the absolute path literal,
 * which must be a regular .php file inside that plugin's directory, outside Schema/, reached through no symlink.
 * A copy is named for the sha256 of its own content and checked against that hash again right before it is
 * included. Its extension is never .php (ruling R53, pentest F1): the cache lives under data/, and a web server that
 * runs `\.php$` before it denies data/ would execute a copy; require_once takes any extension. A .php file an
 * earlier version left in the cache is deleted when the cache is used. A refusal in a plugin's schema names it:
 * archive_invalid {reason, plugin} (final review M2).
 *
 * The migrations then run the way Kanboard's database layer runs them (ruling R40): core per version (foreign keys
 * off, begin, version_<i>(), record the version, commit, foreign keys on), with the version in a schema_version
 * table on MySQL and Postgres and in PRAGMA user_version on SQLite; each plugin in one transaction over its
 * versions, then its plugin_schema_versions row (the plugin name lowercased), as Kanboard's SchemaHandler does.
 */
final class TargetSchemaBuilder
{
    private const DIALECTS = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'];

    private const NAMESPACE_ROOT = 'Lifeboat\\TargetSchema\\';

    private const MIGRATION_REQUIRE = "require_once __DIR__.'/Migration.php';";

    // Statements a copy may not carry besides its two rewritten lines; \b keeps cfd_include_closed_tasks clear.
    private const FORBIDDEN = '/\bnamespace\b|\b(?:require|include)(?:_once)?\b|Migration\.php/i';

    // R47's line: indentation, then a require of a path under the plugin dir, relative to Schema/.
    private const PLUGIN_REQUIRE = "/^([ \t]*)require_once __DIR__\\.'\\/\\.\\.\\/([^']*)';$/m";

    // The path itself: plain segments (no `.` or `..`, no empty one) ending in .php.
    private const PLUGIN_REQUIRE_PATH = '/^[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*\.php$/D';

    // A cached copy's extension (ruling R53): anything but .php.
    private const EXTENSION = '.lbschema';

    /**
     * Namespace => sha256 of the copy loaded into it in this process. The same content from another cache path
     * is not included twice (it would redeclare its functions); different content into a loaded namespace is
     * refused rather than left to a fatal redeclare.
     *
     * @var array<string, string>
     */
    private static array $loaded = [];

    public function __construct(private readonly string $kanboardRoot, private readonly string $cacheDir)
    {
    }

    /**
     * Builds Kanboard's core schema and each plugin's on the empty $target.
     *
     * @param string $engine `sqlite`, `mysql` or `postgres`: $target's engine
     * @param list<array{name: string, dir: string}> $plugins plugins that ship Schema/<Engine>.php, in load order
     */
    public function build(PDO $target, string $engine, array $plugins): void
    {
        // A target that hides SQL errors would let a failed migration pass as built.
        if ($target->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LifeboatException('archive_invalid', ['reason' => 'pdo_errmode']);
        }
        if (!isset(self::DIALECTS[$engine]) || Connection::driver($target) !== $engine) {
            throw new InvalidArgumentException('The target is not a database of that engine');
        }
        foreach ($plugins as $plugin) {
            $name = $plugin['name'] ?? null;
            if (!is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1 || !is_string($plugin['dir'] ?? null)) {
                throw new InvalidArgumentException('A plugin name must be a PHP identifier');
            }
        }
        $dialect = self::DIALECTS[$engine];
        $namespace = self::NAMESPACE_ROOT.$dialect;

        // 1. Rewrite every source and store its copy. A source is refused before anything is included or run.
        $copies = [];
        $core = self::read($this->kanboardRoot.'/app/Schema/'.$dialect.'.php');
        [, $hasMigration] = self::strip($core, 'Schema', true);
        $migration = null;
        if ($hasMigration) {
            $source = self::read($this->kanboardRoot.'/app/Schema/Migration.php');
            self::strip($source, 'Schema', false);
            $migration = self::rewrite($source, 'Schema', $namespace);
        }
        $dir = $this->engineDir($dialect);
        if ($migration !== null) {
            $copies[] = [$this->store($dir, $migration), $namespace.'\\Migration', null];
        }
        $rewritten = self::rewrite($core, 'Schema', $namespace);
        if ($hasMigration) {
            $rewritten = preg_replace('/^'.preg_quote(self::MIGRATION_REQUIRE, '/').'$/m',
                "require_once __DIR__.'/".hash('sha256', $migration).self::EXTENSION."';", $rewritten, 1);
        }
        $copies[] = [$this->store($dir, $rewritten), $namespace, null];
        $pluginNamespaces = [];
        foreach ($plugins as $plugin) {
            $from = 'Kanboard[\\\\]Plugin[\\\\]'.$plugin['name'].'[\\\\]Schema';
            $pluginNamespaces[$plugin['name']] = $namespace.'\\Plugin\\'.$plugin['name'];
            $copies[] = self::naming($plugin['name'], function () use ($plugin, $dialect, $from, $dir, $pluginNamespaces): array {
                $source = self::read(rtrim($plugin['dir'], '/').'/Schema/'.$dialect.'.php');
                [$source, $checked] = self::pluginRequires($source, $plugin['dir']);
                self::strip($checked, $from, false);

                return [$this->store($dir, self::rewrite($source, $from, $pluginNamespaces[$plugin['name']])), $pluginNamespaces[$plugin['name']], $plugin['name']];
            });
        }

        // 2. Include each copy after checking it still holds what was written. Nothing has run yet.
        foreach ([$namespace, ...array_values($pluginNamespaces)] as $name) {
            self::defineDriver($name, $engine);
        }
        foreach ($copies as [$path, $key, $plugin]) {
            self::naming($plugin, fn () => self::includeVerified($path, $key));
        }

        // 3. Run the migrations: core, then each plugin.
        $this->migrateCore($target, $engine, $namespace);
        foreach ($pluginNamespaces as $name => $pluginNamespace) {
            $this->migratePlugin($target, $engine, $name, $pluginNamespace);
        }
    }

    /**
     * Kanboard's Migration.php picks its last-insert-id query by reading the database driver constant, unqualified;
     * a plugin schema may do the same. PHP resolves such a name against the copy's own namespace first, so this
     * constant there gives the copy the target's engine (a Postgres process building MySQL would otherwise send
     * LASTVAL() to MySQL). It defines a new constant in Lifeboat's namespace and never reads Kanboard's global one.
     */
    private static function defineDriver(string $name, string $engine): void
    {
        defined($name.'\\DB_DRIVER') || define($name.'\\DB_DRIVER', $engine);
    }

    /**
     * Runs $fn; an archive_invalid refusal from it names $plugin, whose schema file it is (final review M2). Null:
     * Kanboard's own, named by nothing.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private static function naming(?string $plugin, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (LifeboatException $e) {
            if ($plugin === null || $e->code() !== 'archive_invalid') {
                throw $e;
            }
            throw new LifeboatException('archive_invalid', $e->context() + ['plugin' => $plugin]);
        }
    }

    /**
     * R47: every `require_once __DIR__.'/../<rel>.php';` line of a plugin schema, rewritten to the absolute path.
     * <rel> is plain segments ending in .php and must name a regular file inside $pluginDir, outside Schema/ (in any
     * case), with no symlink on the way (its realpath is exactly the joined path). Answers the rewritten source and the
     * source with those lines removed, which strip() then checks for anything else.
     *
     * @return array{0: string, 1: string}
     */
    private static function pluginRequires(string $source, string $pluginDir): array
    {
        $root = realpath($pluginDir);
        if ($root === false) {
            throw new RuntimeException('A plugin directory is missing');
        }
        $rewritten = preg_replace_callback(self::PLUGIN_REQUIRE, function (array $m) use ($root): string {
            $path = $root.'/'.$m[2];
            if (preg_match(self::PLUGIN_REQUIRE_PATH, $m[2]) !== 1 || str_starts_with(strtolower($m[2]), 'schema/')
                || is_link($path) || !is_file($path) || realpath($path) !== $path) {
                throw new LifeboatException('archive_invalid', ['reason' => 'plugin require']);
            }

            return $m[1].'require_once '.var_export($path, true).';';
        }, $source);
        $checked = preg_replace(self::PLUGIN_REQUIRE, '', $source);
        if ($rewritten === null || $checked === null) {
            throw new LifeboatException('archive_invalid', ['reason' => 'plugin require']);
        }

        return [$rewritten, $checked];
    }

    private static function read(string $path): string
    {
        $source = is_file($path) ? file_get_contents($path) : false;
        if ($source === false) {
            throw new RuntimeException('A schema file is missing');
        }

        return $source;
    }

    /**
     * Checks $source: exactly one anchored `namespace <$from>;` line, at most one anchored Migration require when
     * $migrationAllowed, and nothing else FORBIDDEN. Answers the rest and whether the Migration require is there.
     *
     * @return array{0: string, 1: bool}
     */
    private static function strip(string $source, string $from, bool $migrationAllowed): array
    {
        $namespaces = preg_match_all('/^namespace '.$from.';$/m', $source);
        $rest = preg_replace('/^namespace '.$from.';$/m', '', $source, 1);
        $requires = 0;
        if ($migrationAllowed && $rest !== null) {
            $rest = preg_replace('/^'.preg_quote(self::MIGRATION_REQUIRE, '/').'$/m', '', $rest, 1, $requires);
        }
        if ($namespaces !== 1 || $rest === null || preg_match(self::FORBIDDEN, $rest) !== 0) {
            throw new LifeboatException('archive_invalid', ['reason' => 'unexpected statement']);
        }

        return [$rest, $requires === 1];
    }

    /** $source with its namespace line (checked by strip()) moved to $to. */
    private static function rewrite(string $source, string $from, string $to): string
    {
        return preg_replace('/^namespace '.$from.';$/m', 'namespace '.$to.';', $source, 1);
    }

    private function engineDir(string $dialect): string
    {
        PrivateFile::directory($this->cacheDir);
        $this->deleteLegacyCopies();
        $dir = $this->cacheDir.'/'.strtolower($dialect);
        PrivateFile::directory($dir);
        $real = realpath($dir);
        if ($real === false) {
            throw new RuntimeException('Cannot resolve the schema cache');
        }

        return $real;
    }

    /**
     * R53: deletes every *.php (any case) in the cache dir and in each engine dir under it, as an earlier version
     * wrote them. A symlinked engine dir is not followed (engineDir() refuses it anyway), so nothing outside the
     * cache is touched; a symlink named *.php is removed itself.
     */
    private function deleteLegacyCopies(): void
    {
        $dirs = [$this->cacheDir];
        foreach (scandir($this->cacheDir) ?: [] as $entry) {
            $path = $this->cacheDir.'/'.$entry;
            if ($entry !== '.' && $entry !== '..' && !is_link($path) && is_dir($path)) {
                $dirs[] = $path;
            }
        }
        foreach ($dirs as $dir) {
            foreach (scandir($dir) ?: [] as $entry) {
                $path = $dir.'/'.$entry;
                if (str_ends_with(strtolower($entry), '.php') && (is_link($path) || is_file($path)) && !unlink($path)) {
                    throw new RuntimeException('Cannot delete an old schema cache file');
                }
            }
        }
    }

    /**
     * Writes $content to <dir>/<sha256>.lbschema unless it is there already: through a private temporary file and a
     * rename, so a crash never leaves a partial copy under the final name. Answers the path.
     */
    private function store(string $dir, string $content): string
    {
        $path = $dir.'/'.hash('sha256', $content).self::EXTENSION;
        if (is_link($path)) {
            throw new LifeboatException('archive_invalid', ['reason' => 'cache copy is a link']);
        }
        if (!file_exists($path)) {
            $tmp = $dir.'/.'.bin2hex(random_bytes(8)).'.tmp';
            $fh = PrivateFile::create($tmp);
            try {
                PrivateFile::writeAll($fh, $content);
            } catch (\Throwable $e) {
                fclose($fh);
                @unlink($tmp);
                throw $e;
            }
            fclose($fh);
            if (!rename($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException('Cannot write the schema cache');
            }
        }

        return $path;
    }

    /** Includes $path, the copy for $key, once its bytes hash to its name; at most once per content and process. */
    private static function includeVerified(string $path, string $key): void
    {
        $hash = basename($path, self::EXTENSION);
        $content = is_link($path) ? false : @file_get_contents($path);
        if ($content === false || !hash_equals($hash, hash('sha256', $content))) {
            throw new LifeboatException('archive_invalid', ['reason' => 'cache copy changed']);
        }
        if (isset(self::$loaded[$key])) {
            if (self::$loaded[$key] !== $hash) {
                throw new RuntimeException('Another schema version is already loaded in this process');
            }

            return;
        }
        require_once $path;
        self::$loaded[$key] = $hash;
    }

    /** Kanboard's core migrations, version by version, as its database layer's schema runner does. */
    private function migrateCore(PDO $pdo, string $engine, string $namespace): void
    {
        $last = (int) constant($namespace.'\\VERSION');
        $current = $this->schemaVersion($pdo, $engine);
        try {
            for ($i = $current + 1; $i <= $last; $i++) {
                $this->foreignKeys($pdo, $engine, false);
                if (!$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                }
                $function = $namespace.'\\version_'.$i;
                if (function_exists($function)) {
                    $function($pdo);
                }
                $this->setSchemaVersion($pdo, $engine, $i);
                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }
                $this->foreignKeys($pdo, $engine, true);
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->foreignKeys($pdo, $engine, true);
            throw $e;
        }
    }

    /** One plugin's migrations in one transaction, then its plugin_schema_versions row, as Kanboard's SchemaHandler. */
    private function migratePlugin(PDO $pdo, string $engine, string $name, string $namespace): void
    {
        $plugin = strtolower($name);
        $last = (int) constant($namespace.'\\VERSION');
        $q = fn (string $id) => Connection::quoteIdentifier($engine, $id);
        $read = $pdo->prepare('SELECT '.$q('version').' FROM '.$q('plugin_schema_versions').' WHERE '.$q('plugin').' = ? LIMIT 1');
        $read->execute([$plugin]);
        $current = (int) $read->fetchColumn();

        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }
            $this->foreignKeys($pdo, $engine, false);
            for ($i = $current + 1; $i <= $last; $i++) {
                $function = $namespace.'\\version_'.$i;
                if (function_exists($function)) {
                    $function($pdo);
                }
            }
            $this->foreignKeys($pdo, $engine, true);
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->foreignKeys($pdo, $engine, true);
            throw $e;
        }
        $this->upsertPluginVersion($pdo, $engine, $plugin, $i - 1);
    }

    /** The core schema version; on MySQL and Postgres the schema_version table is created (with a 0 row) first. */
    private function schemaVersion(PDO $pdo, string $engine): int
    {
        if ($engine === 'sqlite') {
            return (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        }
        if ($engine === 'mysql') {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `schema_version` (`version` INT DEFAULT '0') ENGINE=InnoDB CHARSET=utf8");
            $version = $pdo->query('SELECT `version` FROM `schema_version`')->fetchColumn();
            if ($version === false) {
                $pdo->exec('INSERT INTO `schema_version` VALUES(0)');
            }
        } else {
            $pdo->exec('CREATE TABLE IF NOT EXISTS schema_version (version INTEGER DEFAULT 0)');
            $version = $pdo->query('SELECT "version" FROM "schema_version"')->fetchColumn();
            if ($version === false) {
                $pdo->exec('INSERT INTO schema_version VALUES(0)');
            }
        }

        return (int) $version;
    }

    private function setSchemaVersion(PDO $pdo, string $engine, int $version): void
    {
        match ($engine) {
            'sqlite' => $pdo->exec('PRAGMA user_version='.$version),
            'mysql' => $pdo->prepare('UPDATE `schema_version` SET `version`=?')->execute([$version]),
            'postgres' => $pdo->prepare('UPDATE schema_version SET version=?')->execute([$version]),
        };
    }

    private function foreignKeys(PDO $pdo, string $engine, bool $on): void
    {
        if ($engine === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = '.($on ? 'ON' : 'OFF'));
        } elseif ($engine === 'mysql') {
            $pdo->exec('SET FOREIGN_KEY_CHECKS='.($on ? '1' : '0'));
        }
    }

    /**
     * The plugin_schema_versions row, written as Kanboard's drivers write it (REPLACE on MySQL, INSERT OR REPLACE
     * on SQLite, update-else-insert on Postgres). Kanboard ignores a failure here; Lifeboat throws.
     */
    private function upsertPluginVersion(PDO $pdo, string $engine, string $plugin, int $version): void
    {
        if ($engine === 'mysql') {
            $pdo->prepare('REPLACE INTO `plugin_schema_versions` (`plugin`, `version`) VALUES (?, ?)')->execute([$plugin, $version]);

            return;
        }
        $pdo->beginTransaction();
        try {
            if ($engine === 'sqlite') {
                $pdo->prepare('INSERT OR REPLACE INTO "plugin_schema_versions" ("plugin", "version") VALUES (?, ?)')->execute([$plugin, $version]);
            } else {
                $exists = $pdo->prepare('SELECT 1 FROM "plugin_schema_versions" WHERE "plugin"=?');
                $exists->execute([$plugin]);
                $exists->fetchColumn()
                    ? $pdo->prepare('UPDATE "plugin_schema_versions" SET "version"=? WHERE "plugin"=?')->execute([$version, $plugin])
                    : $pdo->prepare('INSERT INTO "plugin_schema_versions" ("plugin", "version") VALUES (?, ?)')->execute([$plugin, $version]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
