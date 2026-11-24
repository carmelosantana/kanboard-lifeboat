<?php
namespace Kanboard\Plugin\Lifeboat\Core\Crypto;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * The 50-byte .lbx header. Every byte is authenticated: it is part of each chunk's AD.
 *
 *   magic "LBX1" | u8 format 1 | u8 kind (1 instance, 2 passphrase) | 16-byte archive id
 *   | u32be PBKDF2 iterations (0 for instance) | 16-byte salt (zeros for instance) | 8-byte nonce prefix
 *
 * The constructor enforces the bounds, so a Header that exists is one decrypt may act on: a crafted header can
 * neither weaken the KDF (floor) nor stall it (ceiling). Out of bounds is archive_invalid.
 */
final class Header
{
    public const MAGIC = 'LBX1';
    public const FORMAT = 1;
    public const SIZE = 50;
    public const KIND_INSTANCE = 1;
    public const KIND_PASSPHRASE = 2;
    public const ITERATIONS_DEFAULT = 600000;
    public const ITERATIONS_FLOOR = 600000;
    public const ITERATIONS_CEILING = 5000000;

    private const LAYOUT_PACK = 'a4CCa16Na16a8';
    private const LAYOUT_UNPACK = 'a4magic/Cformat/Ckind/a16archiveId/Niterations/a16salt/a8noncePrefix';

    private function __construct(
        public readonly int $kind,
        public readonly string $archiveId,
        public readonly int $iterations,
        public readonly string $salt,
        public readonly string $noncePrefix,
    ) {
        $valid = strlen($archiveId) === 16 && strlen($salt) === 16 && strlen($noncePrefix) === 8 && match ($kind) {
            self::KIND_INSTANCE => $iterations === 0 && $salt === str_repeat("\0", 16),
            self::KIND_PASSPHRASE => $iterations >= self::ITERATIONS_FLOOR && $iterations <= self::ITERATIONS_CEILING,
            default => false,
        };
        if (!$valid) {
            throw new LifeboatException('archive_invalid', ['part' => 'header']);
        }
    }

    /** A header for an archive under the instance key: fresh archive id and nonce prefix. */
    public static function forInstance(): self
    {
        return new self(self::KIND_INSTANCE, random_bytes(16), 0, str_repeat("\0", 16), random_bytes(8));
    }

    /** A header for a passphrase archive: fresh salt, archive id and nonce prefix. */
    public static function forPassphrase(int $iterations = self::ITERATIONS_DEFAULT): self
    {
        return new self(self::KIND_PASSPHRASE, random_bytes(16), $iterations, random_bytes(16), random_bytes(8));
    }

    /**
     * The same kind and KDF parameters (so the same derived key) with a fresh archive id and nonce prefix.
     * Every archive gets one, so one Key can encrypt many archives without ever repeating a (key, nonce) pair.
     *
     * $archiveId lets the caller fix the id (the Exporter writes it into the manifest before encrypting). The
     * nonce prefix is always fresh random and never caller-chosen, so even a reused id (same subkey) gets a new
     * prefix: no (subkey, nonce) pair repeats beyond the 2^-64 chance of a random prefix collision.
     */
    public function renewed(?string $archiveId = null): self
    {
        if ($archiveId !== null && strlen($archiveId) !== 16) {
            throw new \InvalidArgumentException('An archive id is 16 raw bytes');
        }
        return new self($this->kind, $archiveId ?? random_bytes(16), $this->iterations, $this->salt, random_bytes(8));
    }

    public static function parse(string $bytes): self
    {
        if (strlen($bytes) !== self::SIZE) {
            throw new LifeboatException('archive_invalid', ['part' => 'header']);
        }
        $f = unpack(self::LAYOUT_UNPACK, $bytes);
        if ($f['magic'] !== self::MAGIC || $f['format'] !== self::FORMAT) {
            throw new LifeboatException('archive_invalid', ['part' => 'header']);
        }
        return new self($f['kind'], $f['archiveId'], $f['iterations'], $f['salt'], $f['noncePrefix']);
    }

    public function bytes(): string
    {
        return pack(self::LAYOUT_PACK, self::MAGIC, self::FORMAT, $this->kind, $this->archiveId, $this->iterations, $this->salt, $this->noncePrefix);
    }
}
