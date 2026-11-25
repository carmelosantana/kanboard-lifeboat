<?php
namespace Kanboard\Plugin\Lifeboat\Core\Crypto;

use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * The 32-byte instance key. LIFEBOAT_KEY wins (64 hex or 44 base64 characters, decoding to exactly 32 bytes;
 * anything else is key_missing, never silently ignored). Otherwise "$dir/key": read when present, created as 32
 * random bytes (0600, in a 0700 directory) when not. A key file that is the wrong size or a symlink is
 * key_missing: it is never replaced, because archives made with the old key would be lost.
 */
final class KeyStore
{
    private const SIZE = 32;

    public function __construct(private readonly string $dir, #[\SensitiveParameter] private readonly ?string $envKey)
    {
    }

    /** True when instanceKey() can answer without creating anything; a malformed LIFEBOAT_KEY is false. */
    public function exists(): bool
    {
        if ($this->envKey !== null) {
            try {
                self::decodeEnv($this->envKey);
                return true;
            } catch (LifeboatException) {
                return false;
            }
        }
        return file_exists($this->path()) || is_link($this->path());
    }

    public function __debugInfo(): array
    {
        return ['dir' => '[set]', 'envKey' => $this->envKey === null ? null : '[redacted]'];
    }

    public function instanceKey(): string
    {
        if ($this->envKey !== null) {
            return self::decodeEnv($this->envKey);
        }
        $path = $this->path();
        if (!file_exists($path) && !is_link($path)) {
            $this->create($path);
        }
        return $this->read($path);
    }

    /** The key as 64 lowercase hex characters, for the one-time "save this" display. */
    public function display(): string
    {
        return bin2hex($this->instanceKey());
    }

    private function path(): string
    {
        return rtrim($this->dir, '/').'/key';
    }

    private static function decodeEnv(#[\SensitiveParameter] string $value): string
    {
        if (preg_match('/\A[0-9a-fA-F]{64}\z/', $value)) {
            return hex2bin($value);
        }
        if (preg_match('/\A[A-Za-z0-9+\/]{43}=\z/', $value)) {
            $raw = base64_decode($value, true);
            if ($raw !== false && strlen($raw) === self::SIZE) {
                return $raw;
            }
        }
        throw new LifeboatException('key_missing', ['source' => 'LIFEBOAT_KEY']);
    }

    private function read(string $path): string
    {
        if (is_link($path) || !is_file($path)) {
            throw new LifeboatException('key_missing', ['source' => 'key file']);
        }
        try {
            // A key left readable by others (a copy, an old umask) is tightened before use, its directory too.
            PrivateFile::tighten($path, 0600);
            PrivateFile::directory($this->dir, true);
        } catch (\RuntimeException $e) {
            throw new LifeboatException('key_missing', ['source' => 'key file'], $e);
        }
        $raw = @file_get_contents($path);
        if ($raw === false || strlen($raw) !== self::SIZE) {
            throw new LifeboatException('key_missing', ['source' => 'key file']);
        }
        return $raw;
    }

    /**
     * Writes the new key to a private temp file, fsyncs it, then link()s it into place: link never replaces,
     * so two processes racing on a fresh install agree on one key, and no reader sees a half-written file.
     * Where link() is unsupported it falls back to an exclusive (O_EXCL) create of the key itself: one creator
     * wins, and a reader catching it mid-write sees a short file, which read() refuses (fail closed). Any
     * failure here is key_missing.
     */
    private function create(string $path): void
    {
        try {
            PrivateFile::directory($this->dir, true);
            $raw = random_bytes(self::SIZE);
            $tmp = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
            try {
                self::writeSynced($tmp, $raw);
                // link() fails when another process won the race; read() then takes its key.
                $linked = @link($tmp, $path);
            } finally {
                @unlink($tmp);
            }
            if (!$linked && !file_exists($path) && !is_link($path)) {
                try {
                    self::writeSynced($path, $raw);
                } catch (\RuntimeException $e) {
                    if (!file_exists($path)) {
                        throw $e;
                    }
                }
            }
        } catch (\RuntimeException $e) {
            throw new LifeboatException('key_missing', ['source' => 'key file'], $e);
        }
    }

    /** Exclusive 0600 create, write, fsync. */
    private static function writeSynced(string $path, #[\SensitiveParameter] string $raw): void
    {
        $fh = PrivateFile::create($path);
        try {
            PrivateFile::writeAll($fh, $raw);
            if (!fflush($fh) || !fsync($fh)) {
                throw new \RuntimeException('Cannot sync the key file');
            }
        } catch (\RuntimeException $e) {
            fclose($fh);
            $fh = null;
            @unlink($path); // ours (exclusive create): never leave a short key behind
            throw $e;
        } finally {
            if ($fh !== null) {
                fclose($fh);
            }
        }
    }
}
