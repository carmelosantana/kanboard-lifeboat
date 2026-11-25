<?php
use Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PHPUnit\Framework\TestCase;

/**
 * DATA_DIR/lifeboat/tmp/: plaintext zips and staging files live here only for one run, 0600, and whatever a
 * crash leaves is swept at the start of the next run.
 */
class TempFilesTest extends TestCase
{
    private string $root;
    private string $tmp;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/lifeboat-tmpfiles-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->tmp = $this->root.'/tmp';
    }

    protected function tearDown(): void
    {
        self::rmTree($this->root);
    }

    private static function rmTree(string $dir): void
    {
        if (!file_exists($dir) && !is_link($dir)) {
            return;
        }
        if (is_link($dir) || !is_dir($dir)) {
            unlink($dir);
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $e) {
            self::rmTree($dir.'/'.$e);
        }
        rmdir($dir);
    }

    /** Ruling R36: a tmp/ that cannot be made or written is a worded setup error, not a bare RuntimeException. */
    public function testUnusableTmpIsASetupError(): void
    {
        file_put_contents($this->tmp, 'a file where tmp/ should be');
        try {
            new TempFiles($this->tmp);
            $this->fail('expected archive_invalid');
        } catch (\Kanboard\Plugin\Lifeboat\Core\LifeboatException $e) {
            $this->assertSame(['archive_invalid', ['reason' => 'io', 'where' => 'tmp']], [$e->code(), $e->context()]);
        }
        unlink($this->tmp);
        $tmp = new TempFiles($this->tmp);
        chmod($this->tmp, 0500);
        try {
            $tmp->create('.zip');
            $this->fail('expected archive_invalid');
        } catch (\Kanboard\Plugin\Lifeboat\Core\LifeboatException $e) {
            $this->assertSame(['archive_invalid', ['reason' => 'io', 'where' => 'tmp']], [$e->code(), $e->context()]);
        } finally {
            chmod($this->tmp, 0700);
        }
    }

    public function testCreateIsPrivateAndUnique(): void
    {
        $t = new TempFiles($this->tmp);
        $a = $t->create('.zip');
        $b = $t->create('.zip');

        $this->assertSame(0700, fileperms($this->tmp) & 0777);
        $this->assertNotSame($a, $b);
        $this->assertSame($this->tmp, dirname($a));
        $this->assertStringEndsWith('.zip', $a);
        $this->assertSame(0600, fileperms($a) & 0777);
        $this->assertSame(0, filesize($a));
    }

    public function testCreateRefusesASuffixThatIsAPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TempFiles($this->tmp))->create('/../x');
    }

    public function testReleaseDeletesOneFileAndToleratesItBeingGone(): void
    {
        $t = new TempFiles($this->tmp);
        $a = $t->create('.zip');
        $b = $t->create('.zip');
        $t->release($a);
        $t->release($a);

        $this->assertFileDoesNotExist($a);
        $this->assertFileExists($b);
    }

    public function testReleaseRefusesAPathOutsideTmp(): void
    {
        $outside = $this->root.'/keep';
        touch($outside);
        $this->expectException(InvalidArgumentException::class);
        try {
            (new TempFiles($this->tmp))->release($outside);
        } finally {
            $this->assertFileExists($outside);
        }
    }

    public function testSweepRemovesLeftovers(): void
    {
        $t = new TempFiles($this->tmp);
        $t->create('.zip');
        $t->create('.gz');
        mkdir($this->tmp.'/stage/tasks/12', 0700, true);
        file_put_contents($this->tmp.'/stage/tasks/12/abc', 'x');
        file_put_contents($this->tmp.'/.hidden', 'x');
        // A symlink out of tmp/ is removed itself; what it points at is untouched.
        mkdir($this->root.'/outside');
        file_put_contents($this->root.'/outside/precious', 'x');
        symlink($this->root.'/outside', $this->tmp.'/link');

        // 2 created + .hidden + link + stage, stage/tasks, stage/tasks/12, abc = 8
        $this->assertSame(8, $t->sweep());
        $this->assertSame(['.', '..'], scandir($this->tmp));
        $this->assertFileExists($this->root.'/outside/precious');
        $this->assertSame(0, $t->sweep());
    }

    public function testSymlinkedTmpRefusedAndItsTargetKept(): void
    {
        // Codex security review: tmp -> archives resolves inside the Lifeboat root, so a sweep would delete the
        // backups. A symlinked tmp/ is refused before anything is swept.
        mkdir($this->root.'/archives', 0700);
        file_put_contents($this->root.'/archives/keep.lbx', 'backup');
        symlink($this->root.'/archives', $this->tmp);

        $refused = false;
        try {
            (new TempFiles($this->tmp))->sweep();
        } catch (LifeboatException) {
            $refused = true; // PHPUnit's own failures are RuntimeExceptions too, so the flag decides
        }
        $this->assertTrue($refused, 'a symlinked tmp/ is refused');
        $this->assertFileExists($this->root.'/archives/keep.lbx');
    }

    public function testExistingTmpTightened(): void
    {
        mkdir($this->tmp, 0755);
        chmod($this->tmp, 0755);

        new TempFiles($this->tmp);

        $this->assertSame(0700, fileperms($this->tmp) & 0777);
    }
}
