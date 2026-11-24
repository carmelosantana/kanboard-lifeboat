<?php
namespace Kanboard\Plugin\Lifeboat\Core\Crypto;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * Key material and what it is for. Immutable.
 *
 * An archive key holds the IKM (the raw instance key, or the PBKDF2 output of a passphrase) and the Header it
 * belongs to; each archive's subkey is HKDF(ikm, 32, 'lifeboat/archive/v1', salt = that archive's 16-byte id),
 * so no two archives share a GCM key. ArchiveCipher::encrypt renews the header (fresh archive id and nonce
 * prefix) for every archive. A destination key holds the subkey HKDF(instance key, 32, 'lifeboat/destination/v1').
 *
 * The bytes never print through the hooks PHP offers: no __toString, __debugInfo redacts (var_dump, print_r),
 * json_encode sees no public properties, serialize refuses, and secret parameters are #[\SensitiveParameter]
 * so stack traces show a placeholder. PHP has no hook for var_export(), (array) casts or
 * get_mangled_object_vars(); never call them on a Key.
 */
final class Key
{
    public const PURPOSE_ARCHIVE = 'archive';
    public const PURPOSE_DESTINATION = 'destination';

    private const LABEL_ARCHIVE = 'lifeboat/archive/v1';
    private const LABEL_DESTINATION = 'lifeboat/destination/v1';

    private function __construct(
        private readonly string $material,
        private readonly string $purpose,
        private readonly ?Header $header,
    ) {
    }

    /** An archive key from the 32-byte instance key. */
    public static function instance(#[\SensitiveParameter] string $raw32): self
    {
        return new self(self::checkedRaw($raw32), self::PURPOSE_ARCHIVE, Header::forInstance());
    }

    /** An archive key from a passphrase: PBKDF2-SHA256 with the header's salt and iterations. */
    public static function passphrase(#[\SensitiveParameter] string $pass, Header $h): self
    {
        if ($pass === '') {
            throw new LifeboatException('key_missing');
        }
        if ($h->kind !== Header::KIND_PASSPHRASE) {
            throw new LifeboatException('decrypt_failed');
        }
        return new self(hash_pbkdf2('sha256', $pass, $h->salt, $h->iterations, 32, true), self::PURPOSE_ARCHIVE, $h);
    }

    /** The subkey that seals destination secrets, separate from archive subkeys by its HKDF label. */
    public static function destinationSecrets(#[\SensitiveParameter] string $instanceRaw): self
    {
        $subkey = hash_hkdf('sha256', self::checkedRaw($instanceRaw), 32, self::LABEL_DESTINATION);
        return new self($subkey, self::PURPOSE_DESTINATION, null);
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

    /** The 32-byte subkey for the archive $h describes. Cipher code only: never log, print or store it. */
    public function archiveSubkey(Header $h): string
    {
        if ($this->purpose !== self::PURPOSE_ARCHIVE) {
            throw new \LogicException('Not an archive key');
        }
        return hash_hkdf('sha256', $this->material, 32, self::LABEL_ARCHIVE, $h->archiveId);
    }

    /** The 32-byte destination-secrets subkey. Never log, print or store it. */
    public function secret(): string
    {
        if ($this->purpose !== self::PURPOSE_DESTINATION) {
            throw new \LogicException('Archive keys derive a subkey per archive: use archiveSubkey()');
        }
        return $this->material;
    }

    public function __debugInfo(): array
    {
        return ['purpose' => $this->purpose, 'kind' => $this->kind(), 'material' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('A Lifeboat key cannot be serialized');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('A Lifeboat key cannot be unserialized');
    }

    private static function checkedRaw(#[\SensitiveParameter] string $raw): string
    {
        if (strlen($raw) !== 32) {
            throw new LifeboatException('key_missing');
        }
        return $raw;
    }
}
