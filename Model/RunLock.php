<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * DATA_DIR/lifeboat/run.lock (rulings R21, R25): an exclusive, non-blocking flock held for a whole backup or
 * restore. Every run that uses tmp/ holds it, so whatever tmp/ holds while it is held belongs to that run or to a
 * crashed one. A process that dies (the host's time limit included) drops it with the process.
 */
final class RunLock
{
    /** A held lock is tried again RETRIES times, RETRY_US apart (about 100 ms in all), before lease_held. */
    public const RETRIES = 5;
    public const RETRY_US = 20_000;

    /**
     * Takes the lock. A lock held by someone else is tried again for about 100 ms first: the status endpoint's
     * liveness probe (heldByARun, ruling R29) holds it for a moment, and a run starting then must not be refused.
     *
     * @param ?callable(int): void $sleep waits that many microseconds; usleep() unless a test says otherwise
     * @return resource the held lock
     * @throws LifeboatException lease_held {operation} when another run still holds it after the retries;
     *     archive_invalid {reason: io, where: lifeboat} when the lock file cannot be opened or is a symlink
     */
    public static function acquire(string $path, string $operation, ?callable $sleep = null)
    {
        if (is_link($path)) {
            throw new LifeboatException('archive_invalid', ['reason' => 'io', 'where' => 'lifeboat']);
        }
        $old = umask(0077);
        try {
            $fh = @fopen($path, 'c');
        } finally {
            umask($old);
        }
        if ($fh === false) {
            // Ruling R36: data/lifeboat/ is not writable; worded as a setup problem, not an internal error.
            throw new LifeboatException('archive_invalid', ['reason' => 'io', 'where' => 'lifeboat']);
        }
        @chmod($path, 0600);
        for ($try = 0; !flock($fh, LOCK_EX | LOCK_NB); $try++) {
            if ($try >= self::RETRIES) {
                fclose($fh);
                throw new LifeboatException('lease_held', ['operation' => $operation]);
            }
            $sleep === null ? usleep(self::RETRY_US) : $sleep(self::RETRY_US);
        }

        return $fh;
    }

    /** @param resource $fh */
    public static function release($fh): void
    {
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    /**
     * True while some run (this process included, through another handle) holds the lock. Creates nothing: no
     * lock file means no run. A lock file that cannot be opened counts as held (fail closed).
     */
    public static function heldByARun(string $path): bool
    {
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            return false;
        }
        $fh = is_link($path) ? false : @fopen($path, 'r');
        if ($fh === false) {
            return true;
        }
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) {
                return true;
            }
            flock($fh, LOCK_UN);

            return false;
        } finally {
            fclose($fh);
        }
    }
}
