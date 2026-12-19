<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveReader;
use Kanboard\Plugin\Lifeboat\Core\Archive\EntryPolicy;
use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles;
use Kanboard\Plugin\Lifeboat\Core\Copy\CopyPlan;
use Kanboard\Plugin\Lifeboat\Core\Copy\RowCopier;
use Kanboard\Plugin\Lifeboat\Core\Copy\Verifier;
use Kanboard\Plugin\Lifeboat\Core\Crypto\ArchiveCipher;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Header;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Fs\InFlight;
use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PDO;
use Pimple\Container;

/**
 * Container key `lifeboatRestore`: restore an archive into the current database (spec: Flows → Restore, steps 1–8;
 * Decisions 6, 13, 14, 17; ruling R25). The archive may come from another engine (Task 17): the pre-flight then
 * also runs the value scan (ValueChecks), so a value the target would refuse or cut stops the restore before the
 * lease, and the copy keeps the shared columns at the target's float precision.
 *
 * An archive is a lifeboat_archives id, or the bare file name of an archive dropped into DATA_DIR/lifeboat/import/
 * (the archive-name pattern, a regular file directly in that directory, never a symlink or a path).
 *
 * Decision 17: a file that is not an encrypted archive (no LBX1 header: a zip built or repaired by hand) is
 * unencrypted_untrusted, before anything is decrypted or written, unless the caller passes $trustUnencrypted
 * (only `./cli lifeboat:restore --trust-unencrypted` does). A trusted plain zip is copied into tmp/ and opened
 * like a decrypted one; its restore log rows carry `trust_unencrypted: true`.
 *
 * restore() holds run.lock from start to end, so no backup sweeps its tmp/ files and the unlock code cannot open
 * the lease while it runs. In order:
 *  1. pre-flight: free disk for twice the archive, decrypt into tmp/ (0600), open with the EntryPolicy, check
 *     that the manifest's archive_id is the header's, run Preflight, check every attachment destination. Refuses
 *     unless the unowned tables equal $ackSkippedTables (as a set) and nothing else blocks. Nothing is written
 *     before this succeeds: a wrong key is decrypt_failed, no key at all key_missing (a restore never creates an
 *     instance key), with no safety backup and no lease (Review Focus 3).
 *  2. the maintenance lease (ruling R37: before the safety backup, so no write lands between the snapshot and
 *     the copy; another operation's lease is lease_held before anything is written); this process marks itself
 *     the owner (the gate never 503s it) and hands the one-time unlock code to $onLeaseCode (shown to the admin;
 *     never stored or logged);
 *  2b. the drain (ruling R38): the in-flight lock taken exclusively, waiting up to DRAIN_SECONDS for requests and
 *     commands that passed the gate before the lease; one still running is requests_running (lease released);
 *  3. safety backup (BackupService under the held run lock, attachments included when FILES_DIR exists); its
 *     retention never retires the archive being restored; a failure here releases the lease (nothing copied);
 *  4. attachments staged under tmp/files-<id>/ and checked against the manifest;
 *  5. RowCopier::replace in one transaction with the Verifier inside it (a verify failure rolls back, so there
 *     is no verified-then-failed commit); application_url is put back to the target's value after verifying;
 *  6. staged files renamed into FILES_DIR. If that fails after the commit, the swapped files are put back
 *     (AttachmentSwap::rollback) and the safety archive's database is restored through RowCopier too (only
 *     with free disk for twice that archive; its error code is logged as database_code);
 *  7. SessionPurge;
 *  8. lease released, `restore ok` logged (ids and codes only), the report returned.
 *
 * Lifeboat's own tables (archives, log, settings, lease) are never touched; schema_version and
 * plugin_schema_versions never either. Lease, log and settings writes happen outside the copy transaction.
 *
 * On a failure the lease is released when the live database is known to be as it was (nothing copied, a clean
 * rollback, or the safety backup restored); otherwise it stays held for an explicit unlock. Every failure is
 * logged `restore fail {code, phase, …}`. A fatal (the host's time limit) leaves the lease set; a shutdown
 * function empties tmp/ (the plaintext and the staging).
 */
class RestoreService extends Base
{
    /**
     * Ruling R32: in import/ an archive may also carry the spec's inner name (`.zip`, as a hand-built or repaired
     * plain zip would). The name is never trust: the content decides (encrypted()). The web lists and stores .lbx only.
     */
    public const PLAIN_NAME_REGEX = '/^lifeboat-\d{8}T\d{6}Z-[0-9a-f]{16}\.zip$/D';

    /** @var array<string, TempFiles> runs in flight: their tmp/ is emptied by the shutdown function */
    private static array $inFlight = [];
    private static bool $shutdownRegistered = false;

    /** @var ?\Closure(): ?bool */
    private readonly ?\Closure $exposed;
    /** @var ?\Closure(string): (int|float|false) */
    private readonly ?\Closure $freeBytes;

    /**
     * @param ?callable(): ?bool $exposed the exposure probe for the files_in_webroot warning (ruling R4, Task 13);
     *     null: could not check
     * @param ?\Closure(string): (int|float|false) $freeBytes free bytes under a directory; disk_free_space()
     */
    /** Ruling R38: how long a restore waits for requests already running when it takes the lease. */
    public const DRAIN_SECONDS = 30.0;

    private float $drainSeconds;

    public function __construct(Container $container, ?callable $exposed = null, ?\Closure $freeBytes = null, ?float $drainSeconds = null)
    {
        parent::__construct($container);
        $this->exposed = $exposed === null ? null : \Closure::fromCallable($exposed);
        $this->freeBytes = $freeBytes;
        $this->drainSeconds = $drainSeconds ?? self::DRAIN_SECONDS;
    }

    /**
     * Pre-flight only: decrypts and checks the archive, writes nothing outside tmp/ (emptied again), takes no lease.
     * The whole archive decrypts (attachments too), so it runs without a time limit and past a closed tab, and its
     * tmp/ is registered for the shutdown function: a fatal part-way leaves no plaintext behind.
     *
     * @param ?resource $heldLock the run lock RunStarter took for this pre-flight (its caller releases it); null: taken here
     */
    public function preflight(int|string $archiveRef, ?Key $key, bool $trustUnencrypted = false, $heldLock = null): PreflightReport
    {
        self::longRunning();
        $lock = $heldLock ?? RunLock::acquire($this->paths()->runLock(), 'restore');
        $tmp = null;
        $open = null;
        $run = null;
        try {
            $tmp = $this->tempFiles();
            $tmp->sweep();
            $run = self::track($tmp);
            $encrypted = null;
            $open = $this->open($archiveRef, $key, $tmp, $trustUnencrypted, $encrypted);

            return $open['report'];
        } finally {
            if ($open !== null) {
                $open['reader']->close();
            }
            $tmp?->sweep();
            if ($run !== null) {
                unset(self::$inFlight[$run]);
            }
            if ($heldLock === null) {
                RunLock::release($lock);
            }
        }
    }

    /** No time limit, and a closed browser tab does not stop the run (a restore between commit and purge above all). */
    private static function longRunning(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        ignore_user_abort(true);
    }

    /** True when the archive starts with the LBX1 header (Decision 17); a plain zip or anything else is false. */
    public function encrypted(int|string $archiveRef): bool
    {
        $fh = @fopen($this->resolve($archiveRef), 'rb');
        if ($fh === false) {
            throw new LifeboatException('archive_invalid', ['archive' => self::label($archiveRef)]);
        }
        try {
            return fread($fh, strlen(Header::MAGIC)) === Header::MAGIC;
        } finally {
            fclose($fh);
        }
    }

    /**
     * The key someone typed for an archive (web form or CLI stdin): a passphrase, or an instance key as 64 hex
     * (whitespace ignored); null for neither. Malformed hex is key_missing.
     */
    public function keyFrom(int|string $archiveRef, #[\SensitiveParameter] ?string $passphrase, #[\SensitiveParameter] ?string $hex): ?Key
    {
        if ($passphrase !== null && $passphrase !== '') {
            return $this->passphraseKey($archiveRef, $passphrase);
        }
        $hex = preg_replace('/\s+/', '', (string) $hex);
        if ($hex === '') {
            return null;
        }
        if (!preg_match('/^[0-9a-fA-F]{64}$/D', $hex)) {
            throw new LifeboatException('key_missing');
        }

        return Key::instance((string) hex2bin($hex));
    }

    /** The key for a passphrase archive: PBKDF2 over the salt and iterations in that archive's header. */
    public function passphraseKey(int|string $archiveRef, #[\SensitiveParameter] string $passphrase): Key
    {
        $fh = @fopen($this->resolve($archiveRef), 'rb');
        if ($fh === false) {
            throw new LifeboatException('archive_invalid', ['archive' => self::label($archiveRef)]);
        }
        try {
            $header = Header::parse(PrivateFile::readFull($fh, Header::SIZE));
        } finally {
            fclose($fh);
        }

        return Key::passphrase($passphrase, $header);
    }

    /**
     * @param list<string> $ackSkippedTables the unowned tables the admin agreed to skip; must equal the pre-flight's
     * @param ?callable(string): void $onLeaseCode receives the one-time unlock code right after the lease is taken
     * @param ?callable(string): void $onPhase told each phase as it starts (preflight, lease, drain, safety, stage, copy,
     *     files, sessions), for the progress display; first called once the run lock is held, never when it is
     *     not (ruling R29); whatever it throws is ignored
     * @param bool $trustUnencrypted accept a plain zip (Decision 17: CLI --trust-unencrypted only); logged
     * @param ?callable(array): void $onFailure receives this run's `restore fail` detail (codes, phase, database,
     *     lease) right before the throw, whether or not its log row could be written; whatever it throws is ignored
     */
    public function restore(int|string $archiveRef, ?Key $key, array $ackSkippedTables, ?int $userId, ?callable $onLeaseCode = null, ?callable $onPhase = null, bool $trustUnencrypted = false, ?callable $onFailure = null): RestoreReport
    {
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
        // The phase is preflight from the start; $onPhase hears it only once the run lock is held (ruling R29).
        $phase = 'preflight';
        $lock = null;
        $tmp = null;
        $open = null;
        $run = null;
        $safety = null;
        $leased = false;
        $drain = null;
        $committing = false;
        $undo = [];
        $encrypted = null;
        try {
            $lock = RunLock::acquire($this->paths()->runLock(), 'restore');
            $enter('preflight');
            $tmp = $this->tempFiles();
            $tmp->sweep();
            $run = self::track($tmp);
            $open = $this->open($archiveRef, $key, $tmp, $trustUnencrypted, $encrypted);
            /** @var Manifest $m */
            $m = $open['manifest'];
            /** @var PreflightReport $preflight */
            $preflight = $open['report'];
            $blocking = $preflight->firstBlocking($ackSkippedTables);
            if ($blocking !== null) {
                throw new LifeboatException($blocking['id'], $blocking['detail']);
            }

            // Ruling R37: the lease first, so nothing writes between the safety snapshot and the copy (the gate
            // 503s every other process; this one owns the lease). acquire() throws lease_held on another's lease,
            // before a safety backup rotates the safety pool for nothing.
            $enter('lease');
            $code = $this->lease()->acquire('restore', $userId);
            $leased = true;
            Lease::own();
            if ($onLeaseCode !== null) {
                $onLeaseCode($code);
            }
            unset($code);

            // Ruling R38: wait for requests that passed the gate before the lease; held exclusively to the end.
            $enter('drain');
            $drain = InFlight::drain($this->paths()->inFlight(), $this->drainSeconds);

            $enter('safety');
            $filesDir = $this->env()->filesDir();
            // The archive being restored is never retired by this safety backup's retention.
            $protect = is_int($archiveRef) ? [$archiveRef] : [];
            $safety = $this->backup()->createWithHeldLock(is_dir($filesDir), null, 'safety', $userId, $lock, $protect);

            $enter('stage');
            $swap = new AttachmentSwap($open['reader'], $tmp->dir().'/files-'.substr($m->archiveId, 0, 16), $filesDir);
            $swap->stage(array_column($m->files, 'path'));

            $enter('copy');
            $pdo = $this->env()->pdo();
            $plan = CopyPlan::forTarget(new Introspector($pdo), $m, $ackSkippedTables);
            $warnings = $this->copy($pdo, $plan, $m, $open['reader'], $committing);

            $enter('files');
            try {
                $restored = $swap->swap();
            } catch (\Throwable $e) {
                $undo = ['files' => $swap->rollback()];
                $code = $this->restoreSafety($safety, $tmp);
                $undo['database'] = $code === null ? 'restored' : 'not_restored';
                if ($code !== null) {
                    $undo['database_code'] = $code;
                }
                throw $e instanceof LifeboatException ? $e : new LifeboatException('archive_invalid', ['reason' => 'io'], $e);
            }

            $enter('sessions');
            (new SessionPurge($pdo))->run();

            try {
                $this->lease()->release();
                $leased = false;
            } catch (\Throwable) {
                $warnings[] = 'lease_not_released';
            }
            $report = new RestoreReport(self::label($archiveRef), $safety, $plan->tables, array_values($ackSkippedTables), $restored, $warnings, $preflight);
            $this->safeLog('ok', [
                'archive' => self::label($archiveRef),
                'archive_id' => $m->archiveId,
                'safety' => $safety,
                'tables' => count($plan->tables),
                'skipped_tables' => $report->skippedTables,
                'files' => $restored,
                'warnings' => $warnings,
            ] + self::trusted($trustUnencrypted, $encrypted), $userId);

            return $report;
        } catch (\Throwable $e) {
            $detail = ['code' => LogModel::errorCode($e), 'phase' => $phase];
            if ($safety !== null) {
                $detail['safety'] = $safety;
            }
            if ($leased) {
                $detail['lease'] = $this->settleLease($phase, $committing, $undo) ? 'released' : 'held';
            }
            $detail += $undo + self::trusted($trustUnencrypted, $encrypted);
            $this->safeLog('fail', $detail, $userId);
            if ($onFailure !== null) {
                try {
                    $onFailure($detail);
                } catch (\Throwable) {
                }
            }
            throw $e;
        } finally {
            Lease::disown();
            if ($open !== null) {
                try {
                    $open['reader']->close();
                } catch (\Throwable) {
                }
            }
            $tmp?->sweep();
            if ($run !== null) {
                unset(self::$inFlight[$run]);
            }
            if ($drain !== null) {
                InFlight::end($drain);
            }
            if ($lock !== null) {
                RunLock::release($lock);
            }
        }
    }

    /**
     * After a failure while the lease is held: releases it when the live database is known to be as it was, and
     * answers whether it did. A commit that may have happened, an incomplete undo, or a session purge that
     * failed (pre-restore sessions could still be valid) keep it held for an explicit unlock.
     */
    private function settleLease(string $phase, bool $committing, array $undo): bool
    {
        $clean = match ($phase) {
            'lease', 'drain', 'safety', 'stage' => true,
            'copy' => !$committing,
            'files' => ($undo['database'] ?? null) === 'restored' && ($undo['files']['failed'] ?? 1) === 0,
            default => false,
        };
        if (!$clean) {
            return false;
        }
        try {
            $this->lease()->release();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * RowCopier + Verifier in one transaction, then application_url put back to the target's value (still inside
     * the transaction, after verifying). $committing turns true once verify passed: from then on a failure may
     * come from the COMMIT itself, so the outcome is no longer known to be a rollback.
     *
     * @return list<string> warnings
     */
    private function copy(PDO $pdo, CopyPlan $plan, Manifest $m, ArchiveReader $reader, bool &$committing): array
    {
        $rowsFor = fn (string $t) => $reader->rows($t);
        $url = in_array('settings', $plan->tables, true) ? $this->applicationUrl($pdo) : null;

        return (new RowCopier($pdo))->replace($plan, $rowsFor, function () use ($pdo, $plan, $m, $rowsFor, $url, &$committing): void {
            (new Verifier())->verify($pdo, $plan, $m, $rowsFor);
            if ($url !== null) {
                $this->keepApplicationUrl($pdo, $url);
            }
            $committing = true;
        });
    }

    /**
     * Restores the safety archive's database (after the attachment swap failed past the commit), through the same
     * RowCopier and Verifier. Free disk for twice the safety archive is checked before decrypting it; without
     * it nothing is started. Answers null when the database is back, else the error code (it never throws).
     */
    private function restoreSafety(int $safety, TempFiles $tmp): ?string
    {
        $reader = null;
        $plain = null;
        try {
            $path = $this->archives()->pathOf($safety);
            clearstatcache(true, $path);
            Preflight::diskSpace((int) filesize($path), $tmp->dir(), $this->freeBytes);
            $store = new KeyStore($this->paths()->root(), $this->env()->envKey());
            $plain = $tmp->create('.zip');
            ArchiveCipher::decrypt($path, $plain, fn () => Key::instance($store->instanceKey()));
            $reader = ArchiveReader::open($plain, new EntryPolicy(freeBytes: $this->freeBytes));
            $pdo = $this->env()->pdo();
            $committing = false;
            $this->copy($pdo, CopyPlan::forTarget(new Introspector($pdo), $reader->manifest(), []), $reader->manifest(), $reader, $committing);

            return null;
        } catch (\Throwable $e) {
            return LogModel::errorCode($e);
        } finally {
            $reader?->close();
            if ($plain !== null) {
                $tmp->release($plain);
            }
        }
    }

    /**
     * Decrypts and opens the archive in tmp/ and runs the pre-flight. The caller closes the reader and empties
     * tmp/; on a throw the reader is already closed.
     *
     * @return array{reader: ArchiveReader, manifest: Manifest, report: PreflightReport}
     */
    private function open(int|string $archiveRef, ?Key $key, TempFiles $tmp, bool $trustUnencrypted, ?bool &$encrypted): array
    {
        // The one look at the header this run acts on; the caller logs trust_unencrypted from the same answer.
        $encrypted = $this->encrypted($archiveRef);
        if (!$encrypted && !$trustUnencrypted) {
            throw new LifeboatException('unencrypted_untrusted');
        }
        $path = $this->resolve($archiveRef);
        clearstatcache(true, $path);
        $disk = Preflight::diskSpace((int) filesize($path), $tmp->dir(), $this->freeBytes);
        $plain = $tmp->create('.zip');
        $header = null;
        if ($encrypted) {
            ArchiveCipher::decrypt($path, $plain, function (Header $h) use ($key, &$header): Key {
                $header = $h;

                return $key ?? $this->instanceKey($h);
            });
        } else {
            self::copyPlain($path, $plain);
        }
        $reader = ArchiveReader::open($plain, new EntryPolicy(freeBytes: $this->freeBytes));
        try {
            $m = $reader->manifest();
            if ($encrypted && (!$header instanceof Header || !hash_equals(bin2hex($header->archiveId), $m->archiveId))) {
                throw new LifeboatException('archive_invalid', ['rule' => 'archive_id']);
            }
            $env = $this->env();
            $preflight = new Preflight(fn (string $t) => $reader->rows($t), $this->exposed, $disk);
            $report = $preflight->run($m, new Introspector($env->pdo()), $env, $m->sourceEngine !== $env->driver());
            (new AttachmentSwap($reader, $tmp->dir().'/unused', $env->filesDir()))->check(array_column($m->files, 'path'));
        } catch (\Throwable $e) {
            $reader->close();
            throw $e;
        }

        return ['reader' => $reader, 'manifest' => $m, 'report' => $report];
    }

    /** @return array{trust_unencrypted?: true} for the log: set when open() accepted a plain zip */
    private static function trusted(bool $trust, ?bool $encrypted): array
    {
        return $trust && $encrypted === false ? ['trust_unencrypted' => true] : [];
    }

    /** Copies a trusted plain zip into its tmp/ file (0600), so the restore never reads a file others can change. */
    private static function copyPlain(string $from, string $to): void
    {
        $in = @fopen($from, 'rb');
        $out = @fopen($to, 'wb');
        try {
            if ($in === false || $out === false || stream_copy_to_stream($in, $out) === false || !fflush($out)) {
                throw new LifeboatException('archive_invalid', ['reason' => 'io']);
            }
        } finally {
            if ($in !== false) {
                fclose($in);
            }
            if ($out !== false) {
                fclose($out);
            }
        }
    }

    /** The instance key for an archive with no key given: key_missing for a passphrase archive or a fresh install. */
    private function instanceKey(Header $h): Key
    {
        if ($h->kind !== Header::KIND_INSTANCE) {
            throw new LifeboatException('key_missing');
        }
        $store = new KeyStore($this->paths()->root(), $this->env()->envKey());
        if (!$store->exists()) {
            // Never instanceKey() here: on a fresh install it would create a new key, which opens nothing.
            throw new LifeboatException('key_missing');
        }

        return Key::instance($store->instanceKey());
    }

    /**
     * An archive id goes through ArchiveModel::pathOf. A string is the bare name of a file in import/: it must
     * match the archive-name pattern (or PLAIN_NAME_REGEX) and be a regular file directly in realpath(import/), not a symlink.
     */
    private function resolve(int|string $archiveRef): string
    {
        if (is_int($archiveRef)) {
            return $this->archives()->pathOf($archiveRef);
        }
        $dir = realpath($this->paths()->import());
        if ($dir === false || (!preg_match(ArchiveModel::NAME_REGEX, $archiveRef) && !preg_match(self::PLAIN_NAME_REGEX, $archiveRef))) {
            throw new LifeboatException('archive_invalid', ['archive' => 'import']);
        }
        $path = $dir.'/'.$archiveRef;
        clearstatcache(true, $path);
        $real = realpath($path);
        if (is_link($path) || $real !== $path || dirname($real) !== $dir || !is_file($real)) {
            throw new LifeboatException('archive_invalid', ['archive' => 'import']);
        }

        return $real;
    }

    private function applicationUrl(PDO $pdo): ?string
    {
        $q = fn (string $id) => Connection::quoteIdentifier(Connection::driver($pdo), $id);
        $stmt = $pdo->prepare('SELECT '.$q('value').' FROM '.$q('settings').' WHERE '.$q('option').' = ?');
        $stmt->execute(['application_url']);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    private function keepApplicationUrl(PDO $pdo, string $url): void
    {
        $q = fn (string $id) => Connection::quoteIdentifier(Connection::driver($pdo), $id);
        $count = $pdo->prepare('SELECT COUNT(*) FROM '.$q('settings').' WHERE '.$q('option').' = ?');
        $count->execute(['application_url']);
        if ((int) $count->fetchColumn() > 0) {
            $pdo->prepare('UPDATE '.$q('settings').' SET '.$q('value').' = ? WHERE '.$q('option').' = ?')->execute([$url, 'application_url']);
        } else {
            $pdo->prepare('INSERT INTO '.$q('settings').' ('.$q('option').', '.$q('value').') VALUES (?, ?)')->execute(['application_url', $url]);
        }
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

    /** Empties tmp/ of every restore still in flight (this process still holds their run lock). */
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

    private static function label(int|string $archiveRef): int|string
    {
        return is_int($archiveRef) ? $archiveRef : 'import';
    }

    private function safeLog(string $outcome, array $detail, ?int $userId): void
    {
        $this->log()->addSafely('restore', $outcome, $detail, $userId);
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

    private function backup(): BackupService
    {
        return $this->container['lifeboatBackup'];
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
