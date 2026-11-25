<?php
namespace Kanboard\Plugin\Lifeboat\Core\Archive;

use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * lifeboat/tmp/ under the data directory (the glue passes the path): the plaintext zip, table temp files and staging live here
 * for one run only. Callers release() what they create in a `finally`; sweep() at the start of every run
 * removes whatever a crash left behind. A tmp/ that cannot be made or written is archive_invalid
 * {reason: io, where: tmp}, so callers word it as a setup problem.
 */
final class TempFiles
{
    private string $dir;

    public function __construct(string $tmpDir)
    {
        try {
            PrivateFile::directory($tmpDir);
        } catch (\RuntimeException $e) {
            throw new LifeboatException('archive_invalid', ['reason' => 'io', 'where' => 'tmp'], $e);
        }
        $real = realpath($tmpDir);
        if ($real === false) {
            throw new LifeboatException('archive_invalid', ['reason' => 'io', 'where' => 'tmp']);
        }
        $this->dir = $real;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** A new, empty 0600 file under tmp/ with a random name ending in $suffix (e.g. ".zip"). */
    public function create(string $suffix): string
    {
        if (!preg_match('/^[A-Za-z0-9._-]{0,32}$/D', $suffix)) {
            throw new InvalidArgumentException('Suffix is a short plain extension');
        }
        $path = $this->dir.'/lifeboat-'.bin2hex(random_bytes(12)).$suffix;
        try {
            fclose(PrivateFile::create($path));
        } catch (\RuntimeException $e) {
            throw new LifeboatException('archive_invalid', ['reason' => 'io', 'where' => 'tmp'], $e);
        }

        return $path;
    }

    /** Deletes one file directly under tmp/ (no error when it is already gone). Meant for a `finally`. */
    public function release(string $path): void
    {
        if (dirname($path) !== $this->dir || in_array(basename($path), ['.', '..'], true)) {
            throw new InvalidArgumentException('Not a temp file');
        }
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Deletes everything under tmp/ (files, directories, symlinks themselves, never what a symlink points at)
     * and returns how many entries it removed.
     */
    public function sweep(): int
    {
        return self::empty($this->dir);
    }

    private static function empty(string $dir): int
    {
        $count = 0;
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir.'/'.$name;
            if (!is_link($path) && is_dir($path)) {
                $count += self::empty($path);
                $count += @rmdir($path) ? 1 : 0;
            } else {
                $count += @unlink($path) ? 1 : 0;
            }
        }

        return $count;
    }
}
