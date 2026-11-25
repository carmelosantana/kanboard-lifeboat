<?php
namespace Kanboard\Plugin\Lifeboat\Core\Fs;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * Ruling R38, the drain: every request and command holds a shared flock() on the data directory's lifeboat-inflight.lock
 * from its bootstrap (the maintenance gate) to its end. A restore, once it holds the maintenance lease, takes that
 * lock exclusively and keeps it to the end of the run: nothing that started before the lease is still running
 * (and could write) when the safety snapshot is taken, and every request after it is turned away without
 * waiting. A request that outlasts the drain makes the restore refuse with requests_running.
 *
 * The file is empty and 0644, outside the 0700 Lifeboat directory, and is locked through a read-only handle, so
 * every user who can run Kanboard can take it, whoever created it. A process that still cannot (the file
 * missing and not creatable, unreadable, a symlink) is UNAVAILABLE and is turned away: it would otherwise run
 * invisible to the drain. The lock belongs to the open file description, so the process's end releases it (a
 * fatal included; PHP-FPM closes request resources between requests). A request never blocks on it (LOCK_NB).
 * A long-lived request (a server-sent-event stream that no longer writes) calls leave() before it settles into
 * its loop, so it does not hold a restore off. The queue worker holds it for its whole life (Kanboard has no
 * job-end hook), so a restore refuses while one runs.
 */
final class InFlight
{
    public const HELD = 'held';
    public const DRAINING = 'draining';
    public const UNAVAILABLE = 'unavailable';

    /** @var resource|null this process's shared lock */
    private static $held = null;

    /** Takes this process's shared lock: HELD, DRAINING (a restore holds it: turn away) or UNAVAILABLE (turn away). */
    public static function enter(string $path): string
    {
        if (self::$held !== null) {
            return self::HELD;
        }
        $fh = self::open($path);
        if ($fh === null) {
            return self::UNAVAILABLE;
        }
        if (!flock($fh, LOCK_SH | LOCK_NB)) {
            fclose($fh);

            return self::DRAINING;
        }
        self::$held = $fh;

        return self::HELD;
    }
    /** Lets go of this process's shared lock (the end of a request, or a long-lived stream settling in). */
    public static function leave(): void
    {
        if (self::$held !== null) {
            flock(self::$held, LOCK_UN);
            fclose(self::$held);
            self::$held = null;
        }
    }

    /**
     * Lets go of this process's own shared lock, then waits up to $seconds for every other holder to end and
     * answers the exclusive lock (pass it to end()). Throws requests_running when one is still running.
     *
     * @return resource
     */
    public static function drain(string $path, float $seconds)
    {
        self::leave();
        $fh = self::open($path);
        if ($fh === null) {
            throw new LifeboatException('archive_invalid', ['reason' => 'io', 'where' => 'lifeboat']);
        }
        $deadline = hrtime(true) + (int) ($seconds * 1e9);
        while (!flock($fh, LOCK_EX | LOCK_NB)) {
            if (hrtime(true) >= $deadline) {
                fclose($fh);
                throw new LifeboatException('requests_running');
            }
            usleep(20000);
        }

        return $fh;
    }

    /** @param resource $fh the exclusive lock drain() answered */
    public static function end($fh): void
    {
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    /** A read-only handle on the lock file, created empty and 0644 when missing; null when that cannot be. */
    private static function open(string $path)
    {
        if (is_link($path)) {
            return null;
        }
        $fh = @fopen($path, 'r');
        if ($fh === false && !file_exists($path)) {
            $old = umask(0022);
            try {
                $made = @fopen($path, 'x');
            } finally {
                umask($old);
            }
            if ($made !== false) {
                fclose($made);
                @chmod($path, 0644);
            }
            $fh = is_link($path) ? false : @fopen($path, 'r');
        }

        return $fh === false ? null : $fh;
    }
}
