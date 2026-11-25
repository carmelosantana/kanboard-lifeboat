<?php
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PHPUnit\Framework\TestCase;

/**
 * The instance key: LIFEBOAT_KEY (64 hex or 44 base64 chars) wins; otherwise $dir/key, created once as 32 random
 * bytes, mode 0600, in a 0700 directory.
 */
class KeyStoreTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/lifeboat-keystore-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->root);
    }

    public function testEnvWins(): void
    {
        // Kills: the key file shadowing LIFEBOAT_KEY, or the env value used as text instead of decoded.
        $raw = random_bytes(32);
        mkdir($this->root.'/lb', 0700);
        file_put_contents($this->root.'/lb/key', random_bytes(32));

        foreach ([bin2hex($raw), strtoupper(bin2hex($raw)), base64_encode($raw)] as $env) {
            $store = new KeyStore($this->root.'/lb', $env);
            $this->assertTrue($store->exists());
            $this->assertSame($raw, $store->instanceKey());
            $this->assertSame(bin2hex($raw), $store->display());
        }

        // With the env set, nothing is created on disk.
        $store = new KeyStore($this->root.'/fresh', bin2hex($raw));
        $this->assertSame($raw, $store->instanceKey());
        $this->assertDirectoryDoesNotExist($this->root.'/fresh');
    }

    public function testCreated0600(): void
    {
        // Kills: a key created world-readable, a fresh key on every call, or a directory left 0755.
        $store = new KeyStore($this->root.'/data/lifeboat', null);
        $this->assertFalse($store->exists());

        $key = $store->instanceKey();

        $this->assertSame(32, strlen($key));
        $this->assertSame(0600, fileperms($this->root.'/data/lifeboat/key') & 0777);
        $this->assertSame(0700, fileperms($this->root.'/data/lifeboat') & 0777);
        $this->assertSame($key, file_get_contents($this->root.'/data/lifeboat/key'));
        $this->assertTrue($store->exists());
        $this->assertSame($key, $store->instanceKey());
        $this->assertSame($key, (new KeyStore($this->root.'/data/lifeboat', null))->instanceKey());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $store->display());
        $this->assertSame(['key'], array_values(array_diff(scandir($this->root.'/data/lifeboat'), ['.', '..'])));
    }

    public function testExistingKeyAndDirectoryTightened(): void
    {
        // Codex security review: a key left 0644 (restored from a copy, an old umask) is readable by every local
        // user, which opens every instance-key archive. Reading it tightens the key to 0600 and its directory to 0700.
        $dir = $this->root.'/data/lifeboat';
        mkdir($dir, 0755, true);
        chmod($dir, 0755);
        file_put_contents($dir.'/key', random_bytes(32));
        chmod($dir.'/key', 0644);

        $key = (new KeyStore($dir, null))->instanceKey();

        $this->assertSame(file_get_contents($dir.'/key'), $key);
        $this->assertSame(0600, fileperms($dir.'/key') & 0777);
        $this->assertSame(0700, fileperms($dir) & 0777);
    }

    public function testMalformedEnvRejected(): void
    {
        // Kills: a short, padded, non-hex or non-32-byte LIFEBOAT_KEY silently used (or silently ignored).
        $raw = random_bytes(32);
        $bad = [
            '',
            'secret',
            substr(bin2hex($raw), 0, 63),
            bin2hex($raw).'0',
            ' '.bin2hex($raw),
            str_repeat('g', 64),
            base64_encode(random_bytes(31)),
            base64_encode(random_bytes(33)),
            rtrim(base64_encode($raw), '=').'!',
            strtr(base64_encode(random_bytes(30)."\xfb\xff"), '+/', '-_'),
        ];
        foreach ($bad as $env) {
            $this->assertFalse((new KeyStore($this->root, $env))->exists(), "exists() for LIFEBOAT_KEY '$env'");
            try {
                (new KeyStore($this->root, $env))->instanceKey();
                $this->fail("accepted LIFEBOAT_KEY '$env'");
            } catch (LifeboatException $e) {
                $this->assertSame('key_missing', $e->code());
            }
        }
        $this->assertFileDoesNotExist($this->root.'/key');
    }

    public function testEnvKeyNeverPrints(): void
    {
        // Kills: LIFEBOAT_KEY text showing in a var_dump / print_r of the store.
        $hex = bin2hex(random_bytes(32));
        $store = new KeyStore($this->root, $hex);
        ob_start();
        var_dump($store);
        $dumped = ob_get_clean().print_r($store, true);

        $this->assertStringNotContainsString($hex, $dumped);
        $this->assertStringContainsString('[redacted]', $dumped);
    }

    public function testCorruptKeyFileRejected(): void
    {
        // Kills: a truncated key file used as a short key, or replaced with a new one (old archives lost).
        file_put_contents($this->root.'/key', random_bytes(16));
        try {
            (new KeyStore($this->root, null))->instanceKey();
            $this->fail('accepted a 16-byte key file');
        } catch (LifeboatException $e) {
            $this->assertSame('key_missing', $e->code());
        }
        $this->assertSame(16, filesize($this->root.'/key'));
    }

    public function testSymlinkedKeyRefused(): void
    {
        // Kills: following a planted link to a file of the attacker's choosing.
        file_put_contents($this->root.'/elsewhere', random_bytes(32));
        symlink($this->root.'/elsewhere', $this->root.'/key');

        $this->expectExceptionObject(new LifeboatException('key_missing'));
        (new KeyStore($this->root, null))->instanceKey();
    }
}
