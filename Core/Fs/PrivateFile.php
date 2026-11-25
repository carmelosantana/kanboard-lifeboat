<?php
namespace Kanboard\Plugin\Lifeboat\Core\Fs;

/**
 * Files and directories only the owner can read. The umask is narrowed around the create itself, so there is
 * no moment when the path exists with wider permissions; the explicit chmod then covers a filesystem that
 * ignores the umask.
 */
final class PrivateFile
{
    /**
     * Creates $path exclusively (it must not exist; a symlink at $path counts as existing) with mode 0600 and
     * returns a write handle. Throws \RuntimeException when it cannot.
     *
     * @return resource
     */
    public static function create(string $path)
    {
        $old = umask(0077);
        try {
            $fh = @fopen($path, 'xb');
        } finally {
            umask($old);
        }
        if ($fh === false || !chmod($path, 0600)) {
            if ($fh !== false) {
                fclose($fh);
            }
            throw new \RuntimeException('Cannot create a private file');
        }
        return $fh;
    }

    /**
     * Creates $dir (and parents) with mode 0700 when it does not exist yet; an existing one is tightened to 0700.
     * A symlink at $dir is refused unless $linkAllowed (only the Lifeboat root may live elsewhere): a sibling
     * reached through one (tmp -> archives) would pass a containment check and be swept. Throws
     * \RuntimeException when it cannot.
     */
    public static function directory(string $dir, bool $linkAllowed = false): void
    {
        if (!$linkAllowed && is_link($dir)) {
            throw new \RuntimeException('A private directory must not be a symlink');
        }
        if (is_dir($dir)) {
            self::tighten($dir, 0700);

            return;
        }
        $old = umask(0077);
        try {
            $made = @mkdir($dir, 0700, true);
        } finally {
            umask($old);
        }
        if (!$made && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create a private directory');
        }
        chmod($dir, 0700);
    }

    /** Takes group and other permissions off an existing $path (only its owner can); throws when it cannot. */
    public static function tighten(string $path, int $mode): void
    {
        clearstatcache(true, $path);
        $perms = @fileperms($path);
        if ($perms === false) {
            throw new \RuntimeException('Cannot read permissions');
        }
        if (($perms & 0077) !== 0 && !@chmod($path, $mode)) {
            throw new \RuntimeException('Cannot make a file private');
        }
    }

    /** Reads up to $length bytes, looping over short reads; fewer only at EOF. */
    public static function readFull($fh, int $length): string
    {
        $buf = '';
        while (strlen($buf) < $length && !feof($fh)) {
            $part = fread($fh, $length - strlen($buf));
            if ($part === false) {
                throw new \RuntimeException('Read failed');
            }
            $buf .= $part;
        }
        return $buf;
    }

    /** Writes all of $data or throws. */
    public static function writeAll($fh, #[\SensitiveParameter] string $data): void
    {
        for ($done = 0, $len = strlen($data); $done < $len; $done += $n) {
            $n = fwrite($fh, $done === 0 ? $data : substr($data, $done));
            if ($n === false || $n === 0) {
                throw new \RuntimeException('Write failed');
            }
        }
    }
}
