<?php
namespace Kanboard\Plugin\Lifeboat\Core\Crypto;

use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * Chunked AES-256-GCM over a whole file (spec: Encryption layer).
 *
 *   header (Header::SIZE bytes) then chunks: u32be ciphertext length | ciphertext | 16-byte tag
 *
 * Plaintext chunks are 1 MiB; the last chunk is shorter, empty when the plaintext is a multiple of 1 MiB, so
 * "length < 1 MiB" is the final flag and every archive has exactly one final chunk. Nonce = the header's
 * 8-byte prefix || u32be index. AD = header || u32be index || u8 final. Decrypt demands contiguous indices,
 * one final chunk and then EOF: reordering, truncation and appended bytes all fail the tag or the EOF check.
 *
 * Output goes to "<out>.<12 hex>.part" (0600) and is renamed over <out> only after the final tag verifies; on
 * any failure that part file is removed and <out> is untouched. Each archive's subkey is HKDF-salted with its
 * archive id (Key::archiveSubkey).
 */
final class ArchiveCipher
{
    public const CHUNK = 1048576;

    private const CIPHER = 'aes-256-gcm';
    private const TAG = 16;
    private const MAX_INDEX = 0xFFFFFFFE; // 2^32 - 1 chunks: indices 0 .. 2^32 - 2

    /**
     * @param ?string $archiveId 16 raw bytes to use as the header's archive id (the manifest's archive_id, so
     *     the two agree); null for a fresh random one. The nonce prefix is fresh random either way.
     */
    public static function encrypt(string $plainPath, string $outPath, Key $key, ?string $archiveId = null): void
    {
        if ($key->purpose() !== Key::PURPOSE_ARCHIVE) {
            throw new \InvalidArgumentException('Only an archive key encrypts archives');
        }
        $header = $key->header()->renewed($archiveId);
        $hb = $header->bytes();
        $subkey = $key->archiveSubkey($header);

        $in = @fopen($plainPath, 'rb');
        if ($in === false) {
            throw new \RuntimeException('Cannot read the plaintext');
        }
        try {
            self::writeVia($outPath, function ($out) use ($in, $hb, $header, $subkey): void {
                PrivateFile::writeAll($out, $hb);
                for ($index = 0; ; $index++) {
                    if ($index > self::MAX_INDEX) {
                        throw new \RuntimeException('Plaintext exceeds the chunk ceiling');
                    }
                    $plain = PrivateFile::readFull($in, self::CHUNK);
                    $final = strlen($plain) < self::CHUNK;
                    $tag = '';
                    $ct = openssl_encrypt(
                        $plain, self::CIPHER, $subkey, OPENSSL_RAW_DATA,
                        self::nonce($header, $index), $tag, self::ad($hb, $index, $final), self::TAG
                    );
                    if ($ct === false || strlen($tag) !== self::TAG) {
                        throw new \RuntimeException('openssl_encrypt failed');
                    }
                    PrivateFile::writeAll($out, pack('N', strlen($ct)).$ct.$tag);
                    if ($final) {
                        return;
                    }
                }
            });
        } finally {
            fclose($in);
        }
    }

    /**
     * @param callable(Header): Key $keyFor supplies the key once the header has been read and bounds-checked.
     */
    public static function decrypt(string $inPath, string $outPath, callable $keyFor): void
    {
        $in = @fopen($inPath, 'rb');
        if ($in === false) {
            throw new LifeboatException('archive_invalid', ['part' => 'file']);
        }
        try {
            $hb = PrivateFile::readFull($in, Header::SIZE);
            $header = Header::parse($hb);
            $key = $keyFor($header);
            if (!$key instanceof Key || $key->purpose() !== Key::PURPOSE_ARCHIVE || $key->kind() !== $header->kind) {
                throw new LifeboatException('decrypt_failed');
            }
            $subkey = $key->archiveSubkey($header);

            try {
                self::writeVia($outPath, function ($out) use ($in, $hb, $header, $subkey): void {
                    for ($index = 0; ; $index++) {
                        if ($index > self::MAX_INDEX) {
                            throw new LifeboatException('archive_invalid', ['part' => 'chunks']);
                        }
                        $len = PrivateFile::readFull($in, 4);
                        if (strlen($len) !== 4) {
                            throw new LifeboatException('decrypt_failed'); // EOF before the final chunk
                        }
                        $len = unpack('N', $len)[1];
                        if ($len > self::CHUNK) {
                            // Before any read: fread() allocates the requested length up front, so an
                            // unchecked length is a memory-exhaustion fatal that skips every finally.
                            throw new LifeboatException('decrypt_failed');
                        }
                        $body = PrivateFile::readFull($in, $len + self::TAG);
                        if (strlen($body) !== $len + self::TAG) {
                            throw new LifeboatException('decrypt_failed');
                        }
                        $final = $len < self::CHUNK;
                        $plain = openssl_decrypt(
                            substr($body, 0, $len), self::CIPHER, $subkey, OPENSSL_RAW_DATA,
                            self::nonce($header, $index), substr($body, $len), self::ad($hb, $index, $final)
                        );
                        if ($plain === false) {
                            throw new LifeboatException('decrypt_failed');
                        }
                        PrivateFile::writeAll($out, $plain);
                        if ($final) {
                            if (PrivateFile::readFull($in, 1) !== '') {
                                throw new LifeboatException('decrypt_failed'); // bytes after the final chunk
                            }
                            return;
                        }
                    }
                });
            } catch (LifeboatException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new LifeboatException('decrypt_failed', [], $e);
            }
        } finally {
            fclose($in);
        }
    }

    /**
     * Runs $write against a fresh 0600 "<path>.<12 hex>.part", unique per run so concurrent runs never publish
     * each other's unverified bytes, then fsyncs and renames it to $path only when $write returns. Any throw
     * removes this run's part file and leaves $path as it was.
     */
    private static function writeVia(string $path, callable $write): void
    {
        $part = $path.'.'.bin2hex(random_bytes(6)).'.part';
        $out = PrivateFile::create($part);
        try {
            $write($out);
            if (!fflush($out) || !fsync($out)) {
                throw new \RuntimeException('Flush failed');
            }
            fclose($out);
            $out = null;
            if (!rename($part, $path)) {
                throw new \RuntimeException('Rename failed');
            }
        } catch (\Throwable $e) {
            if ($out !== null) {
                fclose($out);
            }
            @unlink($part);
            throw $e;
        }
    }

    private static function nonce(Header $header, int $index): string
    {
        return $header->noncePrefix.pack('N', $index);
    }

    private static function ad(string $headerBytes, int $index, bool $final): string
    {
        return $headerBytes.pack('N', $index).($final ? "\x01" : "\x00");
    }
}
