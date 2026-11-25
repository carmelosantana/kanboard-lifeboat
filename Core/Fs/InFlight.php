<?php
namespace Kanboard\Plugin\Lifeboat\Core\Fs;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * Ruling R38, the drain: every request and command holds a shared flock() on the Lifeboat directory's
 * inflight.lock from its bootstrap (the maintenance gate) to its end. A restore, once it holds the maintenance
 * lease, takes that lock exclusively and keeps it to the end of the run: nothing that started before the lease
 * is still running
 * (and could write) when the safety snapshot is taken, and every request after it is turned away without
 * waiting. A request that outlasts the drain makes the restore refuse with requests_running.
 *
 * The lock is held through an open file description, so the process's end releases it, a fatal included.
 * A request never blocks on it: LOCK_NB, and a request that cannot take it while a drain holds it is turned
 * away. A long-lived request (a server-sent-event stream that no longer writes) calls leave() before it settles
 * into its loop, so it does not hold a restore off. Where the lock file cannot be opened (no Lifeboat directory
 * yet, or another user's CLI that cannot enter it) the request runs undrained: fail open, as the lease row still
 * stops it at its bootstrap.
 */
final class InFlight
{
    /** @var resource|null this process's shared lock */
    private static $held = null;

    /** Takes this process's shared lock. False when a drain holds the lock exclusively (turn the request away). */
    public static function enter(string $path): bool
    {
        if (self::$held !== null) {
            return true;
        }
        if (!is_dir(dirname($path))) {
            return true;
        }
        $fh = self::open($path);
        if ($fh === null) {
            return true;
        }
        if (!flock($fh, LOCK_SH | LOCK_NB)) {
            fclose($fh);

            return false;
        }
        self::$held = $fh;

        return true;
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

    /** @return resource|null */
    private static function open(string $path)
    {
        if (is_link($path)) {
            return null;
        }
        $old = umask(0077);
        try {
            $fh = @fopen($path, 'c');
        } finally {
            umask($old);
        }

        return $fh === false ? null : $fh;
    }
}
