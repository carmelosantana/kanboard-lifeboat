<?php
use Kanboard\Plugin\Lifeboat\Core\Crypto\ArchiveCipher;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Header;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PHPUnit\Framework\TestCase;

/**
 * The .lbx wrapper: a 50-byte authenticated header, then 1 MiB AES-256-GCM chunks whose AD binds the header,
 * the chunk index and a final flag. Every test names the mutation it kills.
 */
class ArchiveCipherTest extends TestCase
{
    private const CHUNK = 1048576;
    private const PASS = 'correct horse battery staple';

    private string $dir;
    private static ?string $plain = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lifeboat-cipher-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        // 2.5 MiB of incompressible bytes: chunks 0 and 1 full, chunk 2 the half-size final.
        self::$plain ??= random_bytes((int) (2.5 * self::CHUNK));
        file_put_contents($this->dir.'/plain', self::$plain);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        rmdir($this->dir);
    }

    private static function raw(): string
    {
        return str_repeat("\x42", 32);
    }

    private function encryptInstance(): string
    {
        ArchiveCipher::encrypt($this->dir.'/plain', $this->dir.'/a.lbx', Key::instance(self::raw()));
        return $this->dir.'/a.lbx';
    }

    private function instanceKeyFor(string $raw): callable
    {
        return fn (Header $h): Key => Key::instance($raw);
    }

    /** Offsets of each chunk's length prefix in an archive's bytes. */
    private static function chunkOffsets(string $bytes): array
    {
        $offsets = [];
        for ($at = Header::SIZE; $at < strlen($bytes);) {
            $offsets[] = $at;
            $at += 4 + unpack('N', substr($bytes, $at, 4))[1] + 16;
        }
        return $offsets;
    }

    private function assertDecryptFails(string $in, callable $keyFor, string $code): void
    {
        try {
            ArchiveCipher::decrypt($in, $this->dir.'/out', $keyFor);
            $this->fail("decrypt accepted the archive, expected $code");
        } catch (LifeboatException $e) {
            $this->assertSame($code, $e->code());
        }
        $this->assertFileDoesNotExist($this->dir.'/out');
        $this->assertFileDoesNotExist($this->dir.'/out.part');
    }

    public function testRoundTripInstance(): void
    {
        $in = $this->encryptInstance();
        $bytes = file_get_contents($in);

        $this->assertSame('LBX1', substr($bytes, 0, 4));
        $this->assertCount(3, self::chunkOffsets($bytes));
        $this->assertSame(Header::SIZE + 3 * (4 + 16) + strlen(self::$plain), strlen($bytes));
        $this->assertStringNotContainsString(substr(self::$plain, 0, 64), $bytes);
        $this->assertSame(0600, fileperms($in) & 0777);
        $this->assertFileDoesNotExist($in.'.part');

        ArchiveCipher::decrypt($in, $this->dir.'/out', $this->instanceKeyFor(self::raw()));

        $this->assertSame(self::$plain, file_get_contents($this->dir.'/out'));
        $this->assertSame(0600, fileperms($this->dir.'/out') & 0777);
    }

    public function testRoundTripPassphrase(): void
    {
        // Kills: salt or iterations not taken from the header; header reused across archives (nonce reuse).
        $key = Key::passphrase(self::PASS, Header::forPassphrase());
        ArchiveCipher::encrypt($this->dir.'/plain', $this->dir.'/a.lbx', $key);
        ArchiveCipher::encrypt($this->dir.'/plain', $this->dir.'/b.lbx', $key);

        $a = Header::parse(file_get_contents($this->dir.'/a.lbx', false, null, 0, Header::SIZE));
        $b = Header::parse(file_get_contents($this->dir.'/b.lbx', false, null, 0, Header::SIZE));
        $this->assertSame(Header::KIND_PASSPHRASE, $a->kind);
        $this->assertSame(600000, $a->iterations);
        $this->assertSame($a->salt, $b->salt);
        $this->assertNotSame($a->noncePrefix, $b->noncePrefix);
        $this->assertNotSame($a->archiveId, $b->archiveId);

        $seen = null;
        ArchiveCipher::decrypt($this->dir.'/a.lbx', $this->dir.'/out', function (Header $h) use (&$seen): Key {
            $seen = $h;
            return Key::passphrase(self::PASS, $h);
        });

        $this->assertSame(self::$plain, file_get_contents($this->dir.'/out'));
        $this->assertSame($a->bytes(), $seen->bytes());
    }

    public function testEmptyFileRoundTrips(): void
    {
        // Kills: an empty plaintext producing no final chunk (it must still carry one, empty).
        file_put_contents($this->dir.'/plain', '');
        $in = $this->encryptInstance();
        $this->assertSame(Header::SIZE + 4 + 16, filesize($in));

        ArchiveCipher::decrypt($in, $this->dir.'/out', $this->instanceKeyFor(self::raw()));
        $this->assertSame('', file_get_contents($this->dir.'/out'));
    }

    public function testExactChunkMultipleEndsWithEmptyFinal(): void
    {
        // Kills: treating a full chunk at EOF as final (then a truncation to a chunk boundary would pass).
        file_put_contents($this->dir.'/plain', substr(self::$plain, 0, self::CHUNK));
        $in = $this->encryptInstance();
        $this->assertCount(2, self::chunkOffsets(file_get_contents($in)));

        ArchiveCipher::decrypt($in, $this->dir.'/out', $this->instanceKeyFor(self::raw()));
        $this->assertSame(substr(self::$plain, 0, self::CHUNK), file_get_contents($this->dir.'/out'));
    }

    public function testEveryChunkHasItsOwnNonce(): void
    {
        // Kills: a constant counter (GCM keystream reuse across chunks). Two identical plaintext chunks must
        // encrypt differently, and the same plaintext twice under one key must too (fresh nonce prefix).
        file_put_contents($this->dir.'/plain', str_repeat("\0", 2 * self::CHUNK));
        $key = Key::instance(self::raw());
        ArchiveCipher::encrypt($this->dir.'/plain', $this->dir.'/a.lbx', $key);
        ArchiveCipher::encrypt($this->dir.'/plain', $this->dir.'/b.lbx', $key);
        $a = file_get_contents($this->dir.'/a.lbx');
        $b = file_get_contents($this->dir.'/b.lbx');
        [$c0, $c1] = self::chunkOffsets($a);

        $this->assertNotSame(substr($a, $c0 + 4, 64), substr($a, $c1 + 4, 64));
        $this->assertNotSame(substr($a, $c0 + 4, 64), substr($b, $c0 + 4, 64));
    }

    public function testWrongKeyFails(): void
    {
        // Kills: skipping the tag check. The first chunk fails, so not one byte reaches the output.
        $in = $this->encryptInstance();
        $this->assertDecryptFails($in, $this->instanceKeyFor(str_repeat("\x43", 32)), 'decrypt_failed');
    }

    public function testWrongPassphraseFails(): void
    {
        ArchiveCipher::encrypt($this->dir.'/plain', $this->dir.'/a.lbx', Key::passphrase(self::PASS, Header::forPassphrase()));
        $this->assertDecryptFails($this->dir.'/a.lbx', fn (Header $h): Key => Key::passphrase('wrong', $h), 'decrypt_failed');
    }

    public function testEmptyKeyRejected(): void
    {
        // Kills: '' (or a short key) being accepted and run through HKDF.
        foreach (['', str_repeat("\x00", 31), str_repeat("\x00", 33)] as $raw) {
            try {
                Key::instance($raw);
                $this->fail('accepted a key of '.strlen($raw).' bytes');
            } catch (LifeboatException $e) {
                $this->assertSame('key_missing', $e->code());
            }
        }
        try {
            Key::passphrase('', Header::forPassphrase());
            $this->fail('accepted an empty passphrase');
        } catch (LifeboatException $e) {
            $this->assertSame('key_missing', $e->code());
        }
        try {
            Key::destinationSecrets('');
            $this->fail('accepted an empty instance key for destination secrets');
        } catch (LifeboatException $e) {
            $this->assertSame('key_missing', $e->code());
        }
    }

    public function testTruncatedFails(): void
    {
        // Kills: accepting EOF without a final flag. Drop the last (final) chunk: chunk 1 is not final.
        $in = $this->encryptInstance();
        $bytes = file_get_contents($in);
        file_put_contents($in, substr($bytes, 0, self::chunkOffsets($bytes)[2]));
        $this->assertDecryptFails($in, $this->instanceKeyFor(self::raw()), 'decrypt_failed');

        // And mid-chunk: a short read is truncation too.
        file_put_contents($in, substr($bytes, 0, strlen($bytes) - 5));
        $this->assertDecryptFails($in, $this->instanceKeyFor(self::raw()), 'decrypt_failed');

        // And header only.
        file_put_contents($in, substr($bytes, 0, Header::SIZE));
        $this->assertDecryptFails($in, $this->instanceKeyFor(self::raw()), 'decrypt_failed');
    }

    public function testReorderedFails(): void
    {
        // Kills: a missing index in the AD (and nonce). Chunks 0 and 1 are the same length, so the swap is clean.
        $in = $this->encryptInstance();
        $bytes = file_get_contents($in);
        [$c0, $c1, $c2] = self::chunkOffsets($bytes);
        $swapped = substr($bytes, 0, $c0).substr($bytes, $c1, $c2 - $c1).substr($bytes, $c0, $c1 - $c0).substr($bytes, $c2);
        $this->assertSame(strlen($bytes), strlen($swapped));
        file_put_contents($in, $swapped);

        $this->assertDecryptFails($in, $this->instanceKeyFor(self::raw()), 'decrypt_failed');
    }

    public function testAppendedFails(): void
    {
        // Kills: stopping at the final chunk without requiring EOF.
        $in = $this->encryptInstance();
        $bytes = file_get_contents($in);
        foreach (["\x00", 'junk', substr($bytes, self::chunkOffsets($bytes)[2])] as $tail) {
            file_put_contents($in, $bytes.$tail);
            $this->assertDecryptFails($in, $this->instanceKeyFor(self::raw()), 'decrypt_failed');
        }
    }

    public function testHeaderTamperFails(): void
    {
        // Kills: a header left out of the AD. Flip one salt bit of a passphrase archive.
        ArchiveCipher::encrypt($this->dir.'/plain', $this->dir.'/a.lbx', Key::passphrase(self::PASS, Header::forPassphrase()));
        $bytes = file_get_contents($this->dir.'/a.lbx');
        $saltAt = 4 + 1 + 1 + 16 + 4;
        $bytes[$saltAt] = chr(ord($bytes[$saltAt]) ^ 0x01);
        file_put_contents($this->dir.'/a.lbx', $bytes);
        $this->assertDecryptFails($this->dir.'/a.lbx', fn (Header $h): Key => Key::passphrase(self::PASS, $h), 'decrypt_failed');

        // The archive id feeds no key derivation, so only the AD catches this one.
        $in = $this->encryptInstance();
        $bytes = file_get_contents($in);
        $bytes[6] = chr(ord($bytes[6]) ^ 0x80);
        file_put_contents($in, $bytes);
        $this->assertDecryptFails($in, $this->instanceKeyFor(self::raw()), 'decrypt_failed');
    }

    /** A passphrase header with the given iterations, then junk where chunks would be. */
    private function craftedPassphraseArchive(int $iterations): string
    {
        $path = $this->dir.'/crafted.lbx';
        file_put_contents($path, pack('a4CCa16Na16a8', 'LBX1', 1, 2, random_bytes(16), $iterations, random_bytes(16), random_bytes(8)).random_bytes(64));
        return $path;
    }

    private function neverAsked(): callable
    {
        return function (Header $h): Key {
            $this->fail('the key was asked for a header outside the bounds');
        };
    }

    public function testIterationsBelowFloorRejected(): void
    {
        // Kills: a crafted header weakening the KDF.
        $this->assertDecryptFails($this->craftedPassphraseArchive(1000), $this->neverAsked(), 'archive_invalid');
        $this->assertDecryptFails($this->craftedPassphraseArchive(599999), $this->neverAsked(), 'archive_invalid');

        $this->expectExceptionObject(new LifeboatException('archive_invalid'));
        Header::forPassphrase(1000);
    }

    public function testIterationsAboveCeilingRejected(): void
    {
        // Kills: a crafted header stalling the KDF (4 billion iterations).
        $this->assertDecryptFails($this->craftedPassphraseArchive(5000001), $this->neverAsked(), 'archive_invalid');
        $this->assertDecryptFails($this->craftedPassphraseArchive(0xFFFFFFFF), $this->neverAsked(), 'archive_invalid');
    }

    public function testMalformedHeaderRejected(): void
    {
        // Kills: accepting another magic, format, kind, or an instance header carrying KDF parameters.
        $good = pack('a4CCa16Na16a8', 'LBX1', 1, 1, random_bytes(16), 0, str_repeat("\0", 16), random_bytes(8));
        $this->assertSame(Header::SIZE, strlen($good));
        Header::parse($good);

        $bad = [
            'magic' => substr_replace($good, 'LBX2', 0, 4),
            'format' => substr_replace($good, "\x02", 4, 1),
            'kind 0' => substr_replace($good, "\x00", 5, 1),
            'kind 3' => substr_replace($good, "\x03", 5, 1),
            'instance iterations' => substr_replace($good, pack('N', 600000), 22, 4),
            'instance salt' => substr_replace($good, "\x01", 26, 1),
            'short' => substr($good, 0, Header::SIZE - 1),
        ];
        foreach ($bad as $name => $bytes) {
            $path = $this->dir.'/bad.lbx';
            file_put_contents($path, $name === 'short' ? $bytes : $bytes.random_bytes(40));
            try {
                Header::parse(substr($bytes, 0, Header::SIZE));
                $this->fail("Header::parse accepted $name");
            } catch (LifeboatException $e) {
                $this->assertSame('archive_invalid', $e->code(), $name);
            }
            $this->assertDecryptFails($path, $this->neverAsked(), 'archive_invalid');
        }
    }

    public function testNoPartFileLeftOnFailure(): void
    {
        // Kills: a failure after chunk 0 verified leaving its plaintext behind. Corrupt chunk 1's tag, so
        // chunk 0 decrypts and is written to the part file before the failure.
        $in = $this->encryptInstance();
        $bytes = file_get_contents($in);
        $tagEnd = self::chunkOffsets($bytes)[2] - 1;
        $bytes[$tagEnd] = chr(ord($bytes[$tagEnd]) ^ 0x01);
        file_put_contents($in, $bytes);

        file_put_contents($this->dir.'/out.part', 'stale');
        $this->assertDecryptFails($in, $this->instanceKeyFor(self::raw()), 'decrypt_failed');
        $this->assertSame(['a.lbx', 'plain'], array_values(array_diff(scandir($this->dir), ['.', '..'])));
    }

    public function testExistingOutputKeptOnFailure(): void
    {
        // Kills: truncating or replacing the destination before the final tag verifies.
        $in = $this->encryptInstance();
        file_put_contents($in, substr(file_get_contents($in), 0, -1));
        file_put_contents($this->dir.'/out', 'previous');

        try {
            ArchiveCipher::decrypt($in, $this->dir.'/out', $this->instanceKeyFor(self::raw()));
            $this->fail('decrypt accepted a truncated archive');
        } catch (LifeboatException $e) {
            $this->assertSame('decrypt_failed', $e->code());
        }
        $this->assertSame('previous', file_get_contents($this->dir.'/out'));
        $this->assertFileDoesNotExist($this->dir.'/out.part');
    }

    public function testDestinationKeyCannotEncryptArchives(): void
    {
        // Kills: key separation by label only on paper: the destination subkey differs and is refused here.
        $dest = Key::destinationSecrets(self::raw());
        $this->assertNotSame(Key::instance(self::raw())->secret(), $dest->secret());
        $this->assertSame(hash_hkdf('sha256', self::raw(), 32, 'lifeboat/destination/v1'), $dest->secret());
        $this->assertSame(hash_hkdf('sha256', self::raw(), 32, 'lifeboat/archive/v1'), Key::instance(self::raw())->secret());

        $this->expectException(\InvalidArgumentException::class);
        ArchiveCipher::encrypt($this->dir.'/plain', $this->dir.'/a.lbx', $dest);
    }

    public function testKeyNeverPrintsItsBytes(): void
    {
        // Kills: a stray var_dump / print_r / log line leaking the subkey.
        $key = Key::instance(self::raw());
        $dumped = print_r($key, true).var_export($key->__debugInfo(), true);
        ob_start();
        var_dump($key);
        $dumped .= ob_get_clean();

        $this->assertStringNotContainsString($key->secret(), $dumped);
        $this->assertStringNotContainsString(bin2hex($key->secret()), $dumped);
        $this->assertStringContainsString('redacted', $dumped);
        $this->assertFalse(method_exists($key, '__toString'));

        $this->expectException(\LogicException::class);
        serialize($key);
    }
}
