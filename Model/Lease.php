<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * Container key `lifeboatLease`: the maintenance lease (spec: Flows → Restore, steps 3 and 7).
 *
 * The lease is two records: DATA_DIR/lifeboat/lease.lock (created with fopen 'x', 0600) and the lifeboat_lease
 * row with id 1. Either one alone holds the lease, because mid-restore the database may not be trusted and the
 * file may be gone. Both store the operation, the start time and a password_hash of the one-time unlock code;
 * the code itself is returned by acquire() once and never written anywhere.
 *
 * Nothing about the lease lives in memory: a request that dies after acquire() (the host's time limit) leaves
 * the lease set, and the code still opens it from any later request (Review Focus 2).
 *
 * Unlock attempts are throttled per client and per lease (ruling R24): at most THROTTLE_MAX in THROTTLE_WINDOW
 * seconds from one client, counted from lifeboat_log `unlock attempt` rows. There is no global cap, so one client
 * cannot lock everyone else out. The client is the connection's REMOTE_ADDR only (never X-Forwarded-For, which
 * anyone can send); IPv6 addresses are collapsed to their /64 and IPv4-mapped IPv6 to the IPv4 address. Rows
 * store only the first 16 hex of an HMAC-SHA256 of that client keyed with the lease's unlock hash (a per-lease
 * secret that never leaves the lease file and row), never the address. Behind a reverse proxy every client has
 * the proxy's address, so the throttle degrades to one shared bucket; `./cli lifeboat:unlock` remains.
 * `unlock throttled` is logged at most once per client per window.
 *
 * The attempt row is written before the code is checked; when that write (or the count) fails, the code is not
 * checked at all, so a database that refuses writes mid-restore never grants uncounted guesses. Count-then-insert
 * is not atomic: concurrent requests from one client can each pass the count, a few attempts over the limit at
 * most (the code has 96 bits).
 *
 * Ruling R25: neither unlock path opens the lease while a live run holds run.lock (a restore still copying);
 * both throw lease_held {reason: running} before counting or checking anything. The process that holds the lease
 * for a restore marks itself with own(), so MaintenanceGate never answers 503 to that process's own app.bootstrap
 * (a synchronous queue job); the flag is in-process only and never touches the lease records.
 */
class Lease extends Base
{
    public const TABLE = 'lifeboat_lease';
    public const THROTTLE_MAX = 5;
    public const THROTTLE_WINDOW = 900;
    /** Crockford base32: no I, L, O or U. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const CODE_BYTES = 12;
    private const CODE_LENGTH = 20;
    /** A lease file larger than this is not ours; it still holds the lease, it is just not read. */
    private const MAX_FILE = 4096;

    private static bool $owned = false;

    /** Marks this process as the one holding the lease (RestoreService, right after acquire()). */
    public static function own(): void
    {
        self::$owned = true;
    }

    /** Clears the in-process owner mark (RestoreService's finally, whatever became of the lease). */
    public static function disown(): void
    {
        self::$owned = false;
    }

    /** True in the process that holds the lease for a running restore. */
    public static function ownedHere(): bool
    {
        return self::$owned;
    }

    /**
     * Takes the lease for $operation and answers the one-time unlock code (20 Crockford base32 characters from
     * 12 random bytes). Throws lease_held when a lease file or row already exists, or another process wins.
     */
    public function acquire(string $operation, ?int $userId): string
    {
        if (!preg_match('/^[a-z_]{1,16}$/D', $operation)) {
            throw new \InvalidArgumentException('Malformed lease operation');
        }
        // Not held(): a row that cannot be read is the database's error here, not a lease.
        if ($this->fileExists() || $this->readRow() !== []) {
            throw new LifeboatException('lease_held', ['operation' => $operation]);
        }

        $code = self::newCode();
        $record = [
            'operation' => $operation,
            'holder_user_id' => $userId,
            'started_at' => time(),
            'unlock_hash' => password_hash($code, PASSWORD_DEFAULT),
        ];
        $path = $this->path();
        PrivateFile::directory(dirname($path));
        try {
            $fh = PrivateFile::create($path);
        } catch (\RuntimeException $e) {
            clearstatcache(true, $path);
            if (file_exists($path) || is_link($path)) {
                throw new LifeboatException('lease_held', ['operation' => $operation], $e);
            }
            throw $e;
        }
        try {
            PrivateFile::writeAll($fh, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            fflush($fh);
            if (function_exists('fsync')) {
                fsync($fh);
            }
        } catch (\Throwable $e) {
            fclose($fh);
            @unlink($path);
            throw $e;
        }
        fclose($fh);

        try {
            $inserted = $this->db->table(self::TABLE)->insert(['id' => 1] + $record);
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        if (!$inserted) {
            // PicoDb answers false on a duplicate key: another process holds the row.
            @unlink($path);
            throw new LifeboatException('lease_held', ['operation' => $operation]);
        }

        return $code;
    }

    /**
     * True while the lease file or the lease row exists. A row that cannot be read counts as held: a lease
     * nobody can disprove keeps the gate shut. Creates nothing (it runs on every request).
     */
    public function held(): bool
    {
        if ($this->fileExists()) {
            return true;
        }
        try {
            return $this->readRow() !== [];
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * The operation and start time of the lease, from the lease file (else the row): never the hash. Null when
     * no lease is held, or when neither record can be read.
     *
     * @return ?array{operation: string, started_at: int}
     */
    public function state(): ?array
    {
        $record = $this->record();

        return $record === null ? null : ['operation' => $record['operation'], 'started_at' => $record['started_at']];
    }

    /**
     * Removes the row, then the file. In that order a failure leaves the file, so the lease stays held and the
     * code (its hash is in the file) still works. Throws when either record survives.
     */
    public function release(): void
    {
        $this->db->table(self::TABLE)->eq('id', 1)->remove();
        if (!$this->removeFile()) {
            throw new \RuntimeException('Cannot remove the lease file');
        }
    }

    /**
     * Opens the lease with its one-time code (spaces, hyphens, case and the Crockford look-alikes I, L, O are
     * forgiven). Logs `unlock attempt`, then `unlock ok` or `unlock fail` (or `unlock throttled`); never the
     * code. False when no lease is held, the code is wrong, this client's throttle is full or the attempt cannot
     * be recorded. $client is the connection's REMOTE_ADDR (null: one shared bucket).
     */
    public function unlockWithCode(#[\SensitiveParameter] string $code, ?int $userId, ?string $client = null): bool
    {
        $record = $this->record();
        if ($record === null) {
            return false;
        }
        $this->refuseWhileRunning($record['operation']);
        $tag = ['client' => self::clientTag($client, $record['unlock_hash'])];
        $since = max(time() - self::THROTTLE_WINDOW, $record['started_at']);
        try {
            $attempts = $this->countLog('attempt', $tag, $since);
        } catch (\Throwable) {
            return false;
        }
        if ($attempts >= self::THROTTLE_MAX) {
            try {
                if ($this->countLog('throttled', $tag, $since) === 0) {
                    $this->safeLog('throttled', $tag, $userId);
                }
            } catch (\Throwable) {
            }

            return false;
        }
        try {
            $this->log()->add('unlock', 'attempt', $tag, $userId);
        } catch (\Throwable) {
            return false;
        }

        $normal = strtr(strtoupper((string) preg_replace('/[\s-]+/', '', $code)), 'ILO', '110');
        if (!preg_match('/^['.self::ALPHABET.']{'.self::CODE_LENGTH.'}$/D', $normal) || !password_verify($normal, $record['unlock_hash'])) {
            $this->safeLog('fail', $tag, $userId);

            return false;
        }
        try {
            $this->release();
        } catch (\Throwable) {
            $this->safeLog('fail', $tag + ['reason' => 'release'], $userId);

            return false;
        }
        $this->safeLog('ok', $tag, $userId);

        return true;
    }

    /**
     * The CLI path (`./cli lifeboat:unlock`): no code. Tries both records independently — the file goes even when
     * the row cannot be deleted (database down, table missing) — and answers which are now gone. Logs `unlock ok`
     * when both are, else `unlock fail`, with the same two flags.
     *
     * @return array{row: bool, file: bool}
     */
    public function forceUnlock(?int $userId): array
    {
        $this->refuseWhileRunning($this->record()['operation'] ?? 'unknown');
        try {
            $this->db->table(self::TABLE)->eq('id', 1)->remove();
            $row = $this->readRow() === [];
        } catch (\Throwable) {
            $row = false;
        }
        $result = ['row' => $row, 'file' => $this->removeFile()];
        $this->safeLog($row && $result['file'] ? 'ok' : 'fail', ['via' => 'cli'] + $result, $userId);

        return $result;
    }

    /** @throws LifeboatException lease_held {operation, reason: running} while a live run holds run.lock */
    private function refuseWhileRunning(string $operation): void
    {
        // No data/lifeboat means no run.lock and no run: probe without creating the directory (lifeboat:unlock).
        $root = $this->paths()->root();
        if (is_dir($root) && RunLock::heldByARun($root.'/run.lock')) {
            throw new LifeboatException('lease_held', ['operation' => $operation, 'reason' => 'running']);
        }
    }

    private function path(): string
    {
        return $this->paths()->leaseFile();
    }

    private function fileExists(): bool
    {
        $path = $this->path();
        clearstatcache(true, $path);

        return file_exists($path) || is_link($path);
    }

    /** Unlinks the lease file (a symlink itself); true when it is gone afterwards. */
    private function removeFile(): bool
    {
        if ($this->fileExists()) {
            @unlink($this->path());
        }

        return !$this->fileExists();
    }

    /** @param array{client: string} $tag */
    private function countLog(string $outcome, array $tag, int $since): int
    {
        return (int) $this->db->table(LogModel::TABLE)->eq('action', 'unlock')->eq('outcome', $outcome)
            ->eq('detail', json_encode($tag, JSON_UNESCAPED_SLASHES))->gte('created_at', $since)->count();
    }

    /**
     * The throttle key for a client: IPv4 as is, IPv4-mapped IPv6 as its IPv4, other IPv6 as its /64; anything
     * unparsable (or null) shares one key. Stored as 16 hex of HMAC-SHA256 keyed with the lease's unlock hash.
     */
    private static function clientTag(?string $addr, string $key): string
    {
        $bin = $addr === null ? false : @inet_pton($addr);
        if ($bin !== false && strlen($bin) === 16) {
            $bin = str_starts_with($bin, str_repeat("\0", 10)."\xff\xff") ? substr($bin, 12) : substr($bin, 0, 8);
        }

        return substr(hash_hmac('sha256', $bin === false ? 'unknown' : $bin, $key), 0, 16);
    }

    /**
     * The lease record (operation, started_at, unlock_hash) from the file, else from the row; null when neither
     * holds a well-formed one.
     *
     * @return ?array{operation: string, started_at: int, unlock_hash: string}
     */
    private function record(): ?array
    {
        $path = $this->path();
        clearstatcache(true, $path);
        if (!is_link($path) && is_file($path) && filesize($path) <= self::MAX_FILE) {
            $record = self::wellFormed(json_decode((string) @file_get_contents($path), true));
            if ($record !== null) {
                return $record;
            }
        }

        try {
            return self::wellFormed($this->readRow());
        } catch (\Throwable) {
            return null;
        }
    }

    /** The lease row, [] when there is none. Throws when the table cannot be read. */
    private function readRow(): array
    {
        return $this->db->table(self::TABLE)->eq('id', 1)->findOne() ?: [];
    }

    private static function wellFormed(mixed $r): ?array
    {
        if (!is_array($r) || !is_string($r['operation'] ?? null) || !is_numeric($r['started_at'] ?? null) || !is_string($r['unlock_hash'] ?? null)) {
            return null;
        }

        return ['operation' => $r['operation'], 'started_at' => (int) $r['started_at'], 'unlock_hash' => $r['unlock_hash']];
    }

    private static function newCode(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(self::CODE_BYTES)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $code = '';
        foreach (str_split(str_pad($bits, self::CODE_LENGTH * 5, '0'), 5) as $chunk) {
            $code .= self::ALPHABET[bindec($chunk)];
        }

        return $code;
    }

    /** A log write after the attempt is counted never changes the outcome. */
    private function safeLog(string $outcome, array $detail, ?int $userId): void
    {
        try {
            $this->log()->add('unlock', $outcome, $detail, $userId);
        } catch (\Throwable) {
            try {
                $this->logger->error('Lifeboat: cannot write the log row for unlock '.$outcome);
            } catch (\Throwable) {
            }
        }
    }

    private function log(): LogModel
    {
        return $this->container['lifeboatLog'];
    }

    private function paths(): Paths
    {
        return $this->container['lifeboatPaths'];
    }
}
