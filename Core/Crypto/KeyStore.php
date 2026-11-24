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

    public function __construct(private readonly string $dir, private readonly ?string $envKey)
    {
    }

    public function exists(): bool
    {
        return $this->envKey !== null || file_exists($this->path()) || is_link($this->path());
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

    private static function decodeEnv(string $value): string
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
        $raw = @file_get_contents($path);
        if ($raw === false || strlen($raw) !== self::SIZE) {
            throw new LifeboatException('key_missing', ['source' => 'key file']);
        }
        return $raw;
    }

    /**
     * Writes the new key to a private temp file, then link()s it into place: link never replaces, so two
     * processes racing on a fresh install agree on one key, and no reader ever sees a half-written file.
     */
    private function create(string $path): void
    {
        PrivateFile::directory($this->dir);
        $tmp = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        $fh = PrivateFile::create($tmp);
        try {
            PrivateFile::writeAll($fh, random_bytes(self::SIZE));
            fflush($fh);
            fclose($fh);
            $fh = null;
            // link() fails when another process won the race; read() then takes its key.
            if (!@link($tmp, $path) && !file_exists($path)) {
                throw new \RuntimeException('Cannot create the instance key file');
            }
        } finally {
            if ($fh !== null) {
                fclose($fh);
            }
            unlink($tmp);
        }
    }
}
