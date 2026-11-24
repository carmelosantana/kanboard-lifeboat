<?php
namespace Kanboard\Plugin\Lifeboat\Core\Crypto;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * A derived 32-byte subkey and what it is for. Immutable; the bytes never print (no __toString, __debugInfo
 * redacts, serialize refuses).
 *
 * Archive keys carry the Header they were derived for: an instance key a template instance header, a
 * passphrase key the header whose salt and iterations it came from. ArchiveCipher::encrypt renews that header
 * (fresh archive id and nonce prefix) for every archive.
 */
final class Key
{
    public const PURPOSE_ARCHIVE = 'archive';
    public const PURPOSE_DESTINATION = 'destination';

    private const LABEL_ARCHIVE = 'lifeboat/archive/v1';
    private const LABEL_DESTINATION = 'lifeboat/destination/v1';

    private function __construct(
        private readonly string $subkey,
        private readonly string $purpose,
        private readonly ?Header $header,
    ) {
    }

    /** The archive subkey from the 32-byte instance key. */
    public static function instance(string $raw32): self
    {
        return new self(self::hkdf(self::checkedRaw($raw32), self::LABEL_ARCHIVE), self::PURPOSE_ARCHIVE, Header::forInstance());
    }

    /** The archive subkey from a passphrase: PBKDF2-SHA256 with the header's salt and iterations, then HKDF. */
    public static function passphrase(string $pass, Header $h): self
    {
        if ($pass === '') {
            throw new LifeboatException('key_missing');
        }
        if ($h->kind !== Header::KIND_PASSPHRASE) {
            throw new LifeboatException('decrypt_failed');
        }
        $ikm = hash_pbkdf2('sha256', $pass, $h->salt, $h->iterations, 32, true);
        return new self(self::hkdf($ikm, self::LABEL_ARCHIVE), self::PURPOSE_ARCHIVE, $h);
    }

    /** The subkey that seals destination secrets, separate from the archive subkey by its HKDF label. */
    public static function destinationSecrets(string $instanceRaw): self
    {
        return new self(self::hkdf(self::checkedRaw($instanceRaw), self::LABEL_DESTINATION), self::PURPOSE_DESTINATION, null);
    }

    public function purpose(): string
    {
        return $this->purpose;
    }

    /** The key kind (Header::KIND_*) for an archive key, null for any other purpose. */
    public function kind(): ?int
    {
        return $this->header?->kind;
    }

    /** The header this archive key was derived for; null for a destination key. */
    public function header(): ?Header
    {
        return $this->header;
    }

    /** The raw 32-byte subkey. For the cipher code only: never log, print or store it. */
    public function secret(): string
    {
        return $this->subkey;
    }

    public function __debugInfo(): array
    {
        return ['purpose' => $this->purpose, 'kind' => $this->kind(), 'subkey' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('A Lifeboat key cannot be serialized');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('A Lifeboat key cannot be unserialized');
    }

    private static function checkedRaw(string $raw): string
    {
        if (strlen($raw) !== 32) {
            throw new LifeboatException('key_missing');
        }
        return $raw;
    }

    private static function hkdf(string $ikm, string $label): string
    {
        return hash_hkdf('sha256', $ikm, 32, $label);
    }
}
