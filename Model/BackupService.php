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
 * A \RuntimeException out of the export (an unreadable files tree, a write that fails) becomes disk_space {where}
 * when tmp/ or archives/ has under max(64 MiB, twice the part written) free, else archive_invalid {reason: io};
 * LifeboatException, PDOException and logic errors surface unchanged. A missing or unreadable files directory is
 * archive_invalid {reason: files_dir} before anything is written. After sweep(), part files in archives/ left by
 * a killed run (no shutdown function ran) are removed. Retention runs inside the lock; log writes never fail
 * the run or mask its exception.
 *
 * createWithHeldLock() runs the same backup under a run lock its caller already holds (the restore's safety
 * backup, ruling R25): no second flock, no sweep of tmp/ before or after, since tmp/ holds the caller's files.
 *
 * createStarted() is a whole run of its own whose lock was taken, and whose exposure check was made, before the
 * answer went out (RunStarter): tmp/ is swept as in create(), and the caller releases the lock.
 */
class BackupService extends Base
{
    public const KINDS = ['manual', 'safety', 'scheduled', 'agent'];
    /** The steps a run reports (create()'s $onStep), in order: prepare starts with the run lock; files only with attachments. */
    private const STEPS = ['prepare', 'database', 'files', 'encrypt', 'store'];
    /** At most this many skipped files are listed in the log row; skipped_count has the total. */
    private const SKIPPED_LOGGED = 50;
    /** A part file a crashed or killed run left in archives/ (the cipher's own "<part>.<12 hex>.part" too). */
    private const STALE_PART = '/^lifeboat-\d{8}T\d{6}Z-[0-9a-f]{16}\.zip\.lbx\.part(\.[0-9a-f]{12}\.part)?$/D';
    /** A failed export with less free space than this (or twice the part written so far) is disk_space. */
    private const DISK_FLOOR = 64 * 1024 * 1024;

    /**
     * Runs in flight, by run id. The lock handle is kept here too, so after a fatal the shutdown function still
     * sweeps tmp/ while this process holds the run lock.
     *
     * @var array<string, array{tmp: TempFiles, part: string, final?: string, lock: resource, sweep: bool}>
     */
    private static array $inFlight = [];
    private static bool $shutdownRegistered = false;

    /** @var \Closure(PDO, TempFiles): \Closure(ExportRequest): ExportResult */
    private readonly \Closure $exporter;
    /** @var \Closure(string): (int|float|false) */
    private readonly \Closure $freeBytes;

    /**
     * @param ?\Closure(PDO, TempFiles): \Closure(ExportRequest): ExportResult $exporter builds the export
     *     function for one run; defaults to Core's Exporter (tests pass a stand-in)
     * @param ?\Closure(string): (int|float|false) $freeBytes free bytes under a directory; disk_free_space()
     */
    public function __construct(Container $container, ?\Closure $exporter = null, ?\Closure $freeBytes = null)
    {
        parent::__construct($container);
        $this->exporter = $exporter ?? static fn (PDO $pdo, TempFiles $tmp): \Closure => (new Exporter($pdo, $tmp))->export(...);
        $this->freeBytes = $freeBytes ?? static fn (string $dir): float|false => @disk_free_space($dir);
    }

    /** @return list<string> the steps of a run, in order, for the progress list it starts with */
    public static function steps(bool $includeFiles): array
    {
        return array_values(array_filter(self::STEPS, fn (string $s) => $includeFiles || $s !== 'files'));
    }

    /**
     * Runs one backup and answers the new archive's row id.
     *
     * @param ?callable(): void $onLocked called once the run lock is held (the progress display starts there, so
     *     a run that loses the lock never touches the progress of the run that holds it; ruling R29); whatever it
     *     throws is ignored
     * @param ?callable(string): void $onStep called as each step after prepare starts (see steps()); whatever it
     *     throws is ignored
     */
    public function create(bool $includeFiles, #[\SensitiveParameter] ?string $passphrase, string $kind, ?int $userId, ?callable $onLocked = null, ?callable $onStep = null): int
    {
        return $this->run($includeFiles, $passphrase, $kind, $userId, null, [], $onLocked, null, $onStep);
    }

    /**
     * A backup under a run lock the caller already holds (ruling R25: the restore's safety backup). No second
     * flock, and tmp/ is neither swept first nor emptied on failure: it holds the caller's own files (the
     * decrypted archive). The Exporter still removes its own temp files.
     *
     * @param resource $lock the caller's held RunLock
     * @param list<int> $protect archives retention must keep this run (the archive being restored)
     */
    public function createWithHeldLock(bool $includeFiles, #[\SensitiveParameter] ?string $passphrase, string $kind, ?int $userId, $lock, array $protect = []): int
    {
        if (!is_resource($lock)) {
            throw new \LogicException('A held run lock is required');
        }

        return $this->run($includeFiles, $passphrase, $kind, $userId, $lock, $protect);
    }

    /**
     * The backup of a run RunStarter started: assertNotServed() and the lock came first, inside the request.
     *
     * @param resource $lock the caller's held RunLock; the caller releases it
     * @param string $runId recorded in this run's log row
     */
    public function createStarted(bool $includeFiles, string $kind, ?int $userId, $lock, string $runId): int
    {
        if (!is_resource($lock)) {
            throw new \LogicException('A held run lock is required');
        }

        return $this->run($includeFiles, null, $kind, $userId, $lock, [], null, $runId);
    }

    /**
     * Codex gate 2026-12-09: the instance key sits in data/lifeboat/ next to the archives, so a web server that
     * hands out data/lifeboat/ (a confirmed LBX1 answer, never "could not check") gets no new archive.
     */
    public function assertNotServed(): void
    {
        if ($this->container['lifeboatExposure']->status(true)['state'] === ExposureCheck::SERVED) {
            throw new LifeboatException('destination_refused', ['reason' => 'served']);
        }
    }

    /**
     * Whether a backup asked to include attachments can. Kanboard creates FILES_DIR on the first upload: until then
     * the answer is false (database only). A missing directory the database names files in (task and project files,
     * avatars) is archive_invalid {reason: files_dir}, never silently skipped.
     */
    public function withAttachments(bool $wanted): bool
    {
        if (!$wanted || is_dir($this->env()->filesDir())) {
            return $wanted;
        }
        if ($this->db->table('task_has_files')->exists()
            || $this->db->table('project_has_files')->exists()
            || $this->db->table('users')->neq('avatar_path', '')->notNull('avatar_path')->exists()) {
            throw new LifeboatException('archive_invalid', ['reason' => 'files_dir']);
        }

        return false;
    }

    /**
     * @param ?resource $heldLock null: take (and release) the run lock here
     * @param list<int> $protect archives retention keeps besides the new one
     * @param ?string $runId set for a started run: its checks are done and, though the lock is the caller's, tmp/ is its own
     */
    private function run(bool $includeFiles, #[\SensitiveParameter] ?string $passphrase, string $kind, ?int $userId, $heldLock, array $protect, ?callable $onLocked = null, ?string $runId = null, ?callable $onStep = null): int
    {
        $step = static function (string $name) use ($onStep): void {
            if ($onStep === null) {
                return;
            }
            try {
                $onStep($name);
            } catch (\Throwable) {
            }
        };
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown backup kind');
        }
        // A restore's safety backup still runs; the restore pre-flight warns about the same answer (ruling R4).
        if ($kind !== 'safety' && $runId === null) {
            $this->assertNotServed();
        }
        $logged = $runId === null ? [] : ['run' => $runId];
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $lock = null;
        $run = null;
        try {
            $lock = $heldLock ?? RunLock::acquire($this->paths()->runLock(), 'backup');
            if ($onLocked !== null) {
                try {
                    $onLocked();
                } catch (\Throwable) {
                }
            }
            $tmp = $this->tempFiles();
            $own = $heldLock === null || $runId !== null;
            if ($own) {
                $tmp->sweep();
            }
            $archives = $this->paths()->archives();
            self::removeStaleParts($archives);

            $final = $archives.'/lifeboat-'.gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(8)).'.zip.lbx';
            $part = $final.'.part';
            $run = bin2hex(random_bytes(8));
            self::$inFlight[$run] = ['tmp' => $tmp, 'part' => $part, 'final' => $final, 'lock' => $lock, 'sweep' => $own];
            self::registerShutdown();

            [$key, $keyKind] = $this->key($passphrase);
            $result = $this->export($tmp, new ExportRequest(
                kanboardVersion: $this->env()->kanboardVersion(),
                plugins: $this->env()->plugins(),
                filesDir: $includeFiles ? $this->filesDir() : null,
                outPath: $part,
                key: $key,
                excludeDirs: [$this->paths()->root()],
                onStep: $step,
            ));
            unset($key);
            $step('store');

            if (!@rename($part, $final)) {
                throw new LifeboatException('archive_invalid', ['reason' => 'io']);
            }
            $published = new ExportResult($result->archiveId, $final, $result->size, $result->sha256, $result->manifest, $result->skipped);
            $id = $this->archives()->register($published, $kind, $keyKind, $userId);
            unset(self::$inFlight[$run]);

            // Still under the run lock: no other run's new archive, and no archive a restore is opening, is
            // deleted. Neither step can fail the backup now that it is registered.
            $deleted = $this->retention([$id, ...$protect], $userId);
            $this->safeLog('backup', 'ok', [
                'archive' => $id,
                'kind' => $kind,
                'key_kind' => $keyKind,
                'includes_files' => $includeFiles,
                'size' => $result->size,
                'skipped' => array_slice($result->skipped, 0, self::SKIPPED_LOGGED),
                'skipped_count' => count($result->skipped),
                'retention_deleted' => $deleted,
            ] + $logged, $userId);
        } catch (\Throwable $e) {
            if ($run !== null && isset(self::$inFlight[$run])) {
                self::discard(self::$inFlight[$run]);
                unset(self::$inFlight[$run]);
            }
            $this->safeLog('backup', 'fail', ['code' => LogModel::errorCode($e)] + $logged, $userId);
            throw $e;
        } finally {
            if ($lock !== null && $heldLock === null) {
                RunLock::release($lock);
            }
        }

        return $id;
    }

    /** Writes a log row; a failing log write never replaces the run's own outcome or exception. */
    private function safeLog(string $action, string $outcome, array $detail, ?int $userId): void
    {
        $this->log()->addSafely($action, $outcome, $detail, $userId);
    }

    /** Under the run lock any part file in archives/ belongs to a run that died without its shutdown function. */
    private static function removeStaleParts(string $archives): void
    {
        foreach (scandir($archives) ?: [] as $name) {
            $path = $archives.'/'.$name;
            if (preg_match(self::STALE_PART, $name) && (is_link($path) || is_file($path))) {
                @unlink($path);
            }
        }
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

    /** @param array{tmp: TempFiles, part: string, final?: string, lock: resource, sweep: bool} $state */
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
        if ($state['sweep']) {
            $state['tmp']->sweep();
        }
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
        } catch (\RuntimeException $e) {
            // An I/O failure: disk_space when tmp/ or archives/ is (nearly) full, else archive_invalid {reason: io}.
            $need = max(self::DISK_FLOOR, 2 * self::partBytes($request->outPath));
            foreach (['tmp' => $tmp->dir(), 'archives' => dirname($request->outPath)] as $where => $dir) {
                $free = ($this->freeBytes)($dir);
                if ($free !== false && $free < $need) {
                    throw new LifeboatException('disk_space', ['where' => $where], $e);
                }
            }
            throw new LifeboatException('archive_invalid', ['reason' => 'io'], $e);
        }
    }

    /** The bytes written so far to the part file or the cipher's own part file, whichever is larger. */
    private static function partBytes(string $part): int
    {
        $bytes = 0;
        $dir = dirname($part);
        $prefix = basename($part);
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === $prefix || (str_starts_with($name, $prefix.'.') && str_ends_with($name, '.part'))) {
                clearstatcache(true, $dir.'/'.$name);
                $bytes = max($bytes, (int) @filesize($dir.'/'.$name));
            }
        }

        return $bytes;
    }

    /**
     * A retention failure is logged, never fails the backup.
     *
     * @param list<int> $keep the new archive plus any the caller protects
     * @return int[] archives retention deleted (also on a partial pass)
     */
    private function retention(array $keep, ?int $userId): array
    {
        try {
            return $this->archives()->applyRetention($this->settings()->retentionLocal(), $keep);
        } catch (RetentionIncomplete $e) {
            $this->safeLog('retention', 'fail', ['code' => LogModel::errorCode($e->getPrevious() ?? $e), 'failed' => $e->failed], $userId);

            return $e->deleted;
        } catch (\Throwable $e) {
            $this->safeLog('retention', 'fail', ['code' => LogModel::errorCode($e)], $userId);

            return [];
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
