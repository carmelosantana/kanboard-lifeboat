<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Header;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Core\Export\Exporter;
use Kanboard\Plugin\Lifeboat\Core\Export\ExportRequest;
use Kanboard\Plugin\Lifeboat\Core\Export\ExportResult;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PDO;
use Pimple\Container;

/**
 * Container key `lifeboatBackup`: one backup run (spec: Flows → Backup, steps 3–5; ruling R21).
 *
 * 1. Takes an exclusive, non-blocking flock on DATA_DIR/lifeboat/run.lock for the whole run (another run holds
 *    it: lease_held). Every Lifeboat run that uses tmp/ holds this lock, so whatever is in tmp/ while we hold it
 *    is ours or a crashed run's: TempFiles::sweep() runs only under it.
 * 2. Exports (plaintext zip in tmp/, released by the Exporter) and encrypts to archives/<name>.part, then
 *    renames it to archives/<name>. Lifeboat's own directory is never walked.
 * 3. Registers the row, applies retention, logs `backup ok` with the skipped files (relative paths only).
 *
 * On any throw the part file (and the cipher's own `<part>.<12 hex>.part`), the renamed-but-unregistered
 * archive and tmp/ are deleted, nothing is registered, and `backup fail` is logged with the error code only.
 * A fatal (the host's time limit) skips that catch, so a shutdown function does the same for every run still in
 * flight (Review Focus 2). Its state is static and holds paths only, never the container.
 *
 * Exceptions out of the export other than LifeboatException and PDOException (an unreadable files tree, a write
 * that fails) become archive_invalid {reason: io}; a missing or unreadable files directory is archive_invalid
 * {reason: files_dir} before anything is written.
 */
class BackupService extends Base
{
    public const KINDS = ['manual', 'safety', 'scheduled'];
    /** At most this many skipped files are listed in the log row; skipped_count has the total. */
    private const SKIPPED_LOGGED = 50;

    /**
     * Runs in flight, by run id. The lock handle is kept here too, so after a fatal the shutdown function still
     * sweeps tmp/ while this process holds the run lock.
     *
     * @var array<string, array{tmp: TempFiles, part: string, final?: string, lock: resource}>
     */
    private static array $inFlight = [];
    private static bool $shutdownRegistered = false;

    /** @var \Closure(PDO, TempFiles): \Closure(ExportRequest): ExportResult */
    private readonly \Closure $exporter;

    /**
     * @param ?\Closure(PDO, TempFiles): \Closure(ExportRequest): ExportResult $exporter builds the export
     *     function for one run; defaults to Core's Exporter (tests pass a stand-in)
     */
    public function __construct(Container $container, ?\Closure $exporter = null)
    {
        parent::__construct($container);
        $this->exporter = $exporter ?? static fn (PDO $pdo, TempFiles $tmp): \Closure => (new Exporter($pdo, $tmp))->export(...);
    }

    /** Runs one backup and answers the new archive's row id. */
    public function create(bool $includeFiles, #[\SensitiveParameter] ?string $passphrase, string $kind, ?int $userId): int
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown backup kind');
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $lock = null;
        $run = null;
        try {
            $lock = $this->lock();
            $tmp = $this->tempFiles();
            $tmp->sweep();

            $archives = $this->paths()->archives();
            $final = $archives.'/lifeboat-'.gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(8)).'.zip.lbx';
            $part = $final.'.part';
            $run = bin2hex(random_bytes(8));
            self::$inFlight[$run] = ['tmp' => $tmp, 'part' => $part, 'final' => $final, 'lock' => $lock];
            self::registerShutdown();

            [$key, $keyKind] = $this->key($passphrase);
            $result = $this->export($tmp, new ExportRequest(
                kanboardVersion: $this->env()->kanboardVersion(),
                plugins: $this->env()->plugins(),
                filesDir: $includeFiles ? $this->filesDir() : null,
                outPath: $part,
                key: $key,
                excludeDirs: [$this->paths()->root()],
            ));
            unset($key);

            if (!@rename($part, $final)) {
                throw new LifeboatException('archive_invalid', ['reason' => 'io']);
            }
            $published = new ExportResult($result->archiveId, $final, $result->size, $result->sha256, $result->manifest, $result->skipped);
            $id = $this->archives()->register($published, $kind, $keyKind, $userId);
            unset(self::$inFlight[$run]);
        } catch (\Throwable $e) {
            if ($run !== null && isset(self::$inFlight[$run])) {
                self::discard(self::$inFlight[$run]);
                unset(self::$inFlight[$run]);
            }
            $this->log()->add('backup', 'fail', ['code' => self::errorCode($e)], $userId);
            throw $e;
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        $deleted = $this->retention($id, $userId);
        $this->log()->add('backup', 'ok', [
            'archive' => $id,
            'kind' => $kind,
            'key_kind' => $keyKind,
            'includes_files' => $includeFiles,
            'size' => $result->size,
            'skipped' => array_slice($result->skipped, 0, self::SKIPPED_LOGGED),
            'skipped_count' => count($result->skipped),
            'retention_deleted' => $deleted,
        ], $userId);

        return $id;
    }

    /**
     * The shutdown function: discards every run still in flight (a fatal skipped its catch). A no-op after a
     * normal exit. Public so tests can stand in for PHP calling it after a fatal.
     */
    public static function onShutdown(): void
    {
        foreach (self::$inFlight as $run => $state) {
            unset(self::$inFlight[$run]);
            try {
                self::discard($state);
            } catch (\Throwable) {
                // Best effort at shutdown; the next run's sweep covers tmp/.
            }
        }
    }

    private static function registerShutdown(): void
    {
        if (!self::$shutdownRegistered) {
            register_shutdown_function([self::class, 'onShutdown']);
            self::$shutdownRegistered = true;
        }
    }

    /** @param array{tmp: TempFiles, part: string, final?: string, lock: resource} $state */
    private static function discard(array $state): void
    {
        $part = $state['part'];
        $dir = dirname($part);
        $prefix = basename($part).'.';
        foreach (scandir($dir) ?: [] as $name) {
            // ArchiveCipher writes "<part>.<12 hex>.part" and renames it to <part> at the end.
            if (str_starts_with($name, $prefix) && preg_match('/^[0-9a-f]{12}\.part$/D', substr($name, strlen($prefix)))) {
                @unlink($dir.'/'.$name);
            }
        }
        foreach ([$part, $state['final'] ?? null] as $path) {
            if ($path !== null && (is_link($path) || is_file($path))) {
                @unlink($path);
            }
        }
        $state['tmp']->sweep();
    }

    /** @return resource the held run lock */
    private function lock()
    {
        $path = $this->paths()->runLock();
        if (is_link($path)) {
            throw new \RuntimeException('The run lock is a symlink');
        }
        $old = umask(0077);
        try {
            $fh = @fopen($path, 'c');
        } finally {
            umask($old);
        }
        if ($fh === false) {
            throw new \RuntimeException('Cannot open the run lock');
        }
        @chmod($path, 0600);
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            throw new LifeboatException('lease_held', ['operation' => 'backup']);
        }

        return $fh;
    }

    /** TempFiles on DATA_DIR/lifeboat/tmp, which must resolve inside the Lifeboat root (the Exporter excludes its parent). */
    private function tempFiles(): TempFiles
    {
        $tmp = new TempFiles($this->paths()->tmp());
        $root = realpath($this->paths()->root());
        if ($root === false || !str_starts_with($tmp->dir(), $root.'/')) {
            throw new \LogicException('The temp directory is outside the Lifeboat directory');
        }

        return $tmp;
    }

    /** @return array{0: Key, 1: string} the archive key and its key_kind */
    private function key(#[\SensitiveParameter] ?string $passphrase): array
    {
        if ($passphrase !== null) {
            return [Key::passphrase($passphrase, Header::forPassphrase()), 'passphrase'];
        }
        $store = new KeyStore($this->paths()->keyDir(), $this->env()->envKey());

        return [Key::instance($store->instanceKey()), 'instance'];
    }

    private function filesDir(): string
    {
        $dir = $this->env()->filesDir();
        if (!is_dir($dir) || !is_readable($dir)) {
            throw new LifeboatException('archive_invalid', ['reason' => 'files_dir']);
        }

        return $dir;
    }

    private function export(TempFiles $tmp, ExportRequest $request): ExportResult
    {
        try {
            return (($this->exporter)($this->env()->pdo(), $tmp))($request);
        } catch (LifeboatException | \PDOException $e) {
            throw $e;
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            throw new LifeboatException('archive_invalid', ['reason' => 'io'], $e);
        }
    }

    /** @return int[] archives retention deleted; a retention failure is logged, never fails the backup */
    private function retention(int $id, ?int $userId): array
    {
        try {
            $keep = (int) $this->settings()->get(SettingsModel::RETENTION_LOCAL, SettingsModel::RETENTION_DEFAULT);

            return $this->archives()->applyRetention($keep, $id);
        } catch (\Throwable $e) {
            $this->log()->add('retention', 'fail', ['code' => self::errorCode($e)], $userId);

            return [];
        }
    }

    private static function errorCode(\Throwable $e): string
    {
        return match (true) {
            $e instanceof LifeboatException => $e->code(),
            $e instanceof \PDOException => 'database',
            default => 'error',
        };
    }

    private function paths(): Paths
    {
        return $this->container['lifeboatPaths'];
    }

    private function env(): Environment
    {
        return $this->container['lifeboatEnv'];
    }

    private function archives(): ArchiveModel
    {
        return $this->container['lifeboatArchives'];
    }

    private function settings(): SettingsModel
    {
        return $this->container['lifeboatSettings'];
    }

    private function log(): LogModel
    {
        return $this->container['lifeboatLog'];
    }
}
