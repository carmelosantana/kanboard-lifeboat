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
 * Unlock attempts are throttled per lease: at most THROTTLE_MAX in THROTTLE_WINDOW seconds, counted from
 * lifeboat_log `unlock attempt` rows. The attempt row is written before the code is checked; when that write
 * (or the count) fails, the code is not checked at all, so a database that refuses writes mid-restore never
 * grants unlimited guesses. The CLI (`./cli lifeboat:unlock`) needs no code.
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

    /**
     * Takes the lease for $operation and answers the one-time unlock code (20 Crockford base32 characters from
     * 12 random bytes). Throws lease_held when a lease file or row already exists, or another process wins.
     */
    public function acquire(string $operation, ?int $userId): string
    {
        if (!preg_match('/^[a-z_]{1,16}$/D', $operation)) {
            throw new \InvalidArgumentException('Malformed lease operation');
        }
        if ($this->held()) {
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
        $path = $this->path();
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            return true;
        }

        return $this->row() !== [];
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
        $path = $this->path();
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            @unlink($path);
            clearstatcache(true, $path);
            if (file_exists($path) || is_link($path)) {
                throw new \RuntimeException('Cannot remove the lease file');
            }
        }
    }

    /**
     * Opens the lease with its one-time code (spaces, hyphens, case and the Crockford look-alikes I, L, O are
     * forgiven). Logs `unlock attempt`, then `unlock ok` or `unlock fail` (or `unlock throttled`); never the
     * code. False when no lease is held, the code is wrong, the throttle is full or the attempt cannot be
     * recorded.
     */
    public function unlockWithCode(#[\SensitiveParameter] string $code, ?int $userId): bool
    {
        $record = $this->record();
        if ($record === null) {
            return false;
        }
        try {
            $since = max(time() - self::THROTTLE_WINDOW, $record['started_at']);
            $attempts = $this->db->table(LogModel::TABLE)
                ->eq('action', 'unlock')->eq('outcome', 'attempt')->gte('created_at', $since)->count();
        } catch (\Throwable) {
            return false;
        }
        if ($attempts >= self::THROTTLE_MAX) {
            $this->safeLog('throttled', [], $userId);

            return false;
        }
        try {
            $this->log()->add('unlock', 'attempt', [], $userId);
        } catch (\Throwable) {
            return false;
        }

        $normal = strtr(strtoupper((string) preg_replace('/[\s-]+/', '', $code)), 'ILO', '110');
        if (!preg_match('/^['.self::ALPHABET.']{'.self::CODE_LENGTH.'}$/D', $normal) || !password_verify($normal, $record['unlock_hash'])) {
            $this->safeLog('fail', [], $userId);

            return false;
        }
        try {
            $this->release();
        } catch (\Throwable) {
            $this->safeLog('fail', ['reason' => 'release'], $userId);

            return false;
        }
        $this->safeLog('ok', [], $userId);

        return true;
    }

    /** The CLI path (`./cli lifeboat:unlock`): releases without a code and logs `unlock ok|fail`. */
    public function forceUnlock(?int $userId): void
    {
        try {
            $this->release();
        } catch (\Throwable $e) {
            $this->safeLog('fail', ['via' => 'cli'], $userId);
            throw $e;
        }
        $this->safeLog('ok', ['via' => 'cli'], $userId);
    }

    private function path(): string
    {
        return $this->paths()->leaseFile();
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

        return self::wellFormed($this->row());
    }

    /** The lease row, [] when there is none; a row that cannot be read is reported as a malformed one. */
    private function row(): array
    {
        try {
            return $this->db->table(self::TABLE)->eq('id', 1)->findOne() ?: [];
        } catch (\Throwable) {
            return ['unreadable' => true];
        }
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
