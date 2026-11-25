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
    /**
     * @return resource the held lock
     * @throws LifeboatException lease_held {operation} when another run holds it
     */
    public static function acquire(string $path, string $operation)
    {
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
            throw new LifeboatException('lease_held', ['operation' => $operation]);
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
