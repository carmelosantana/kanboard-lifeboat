<?php
use Kanboard\Plugin\Lifeboat\Core\Fs\InFlight;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PHPUnit\Framework\TestCase;

/**
 * Ruling R38: every request and command holds a shared lock on DATA_DIR/lifeboat/inflight.lock from app.bootstrap
 * to its end; a restore, once it holds the lease, takes it exclusively (the drain), so nothing that started before
 * the lease can still write after the safety snapshot. A request that outlasts the drain makes the restore refuse.
 *
 * flock() locks belong to the open file description, so a second fopen() in this process stands in for another
 * process; the drain-that-waits case forks a real one.
 */
class InFlightTest extends TestCase
{
    private string $root;
    private string $path;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/lifeboat-inflight-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->path = $this->root.'/inflight.lock';
    }

    protected function tearDown(): void
    {
        InFlight::leave();
        foreach (glob($this->root.'/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->root);
    }

    /** @return resource another request's shared lock */
    private function otherRequest()
    {
        $h = fopen($this->path, 'c');
        $this->assertTrue(flock($h, LOCK_SH | LOCK_NB));

        return $h;
    }

    public function testEnterHoldsASharedLockUntilLeave(): void
    {
        $this->assertTrue(InFlight::enter($this->path));
        $this->assertSame(0600, fileperms($this->path) & 0777);
        $probe = fopen($this->path, 'c');
        $this->assertFalse(flock($probe, LOCK_EX | LOCK_NB), 'the request holds it');
        $this->assertTrue(InFlight::enter($this->path), 'entering twice is one lock');

        InFlight::leave();

        $this->assertTrue(flock($probe, LOCK_EX | LOCK_NB), 'released at leave()');
        fclose($probe);
    }

    public function testNoLifeboatDirectoryMeansNothingToDrain(): void
    {
        $this->assertTrue(InFlight::enter($this->root.'/missing/inflight.lock'));
        $this->assertDirectoryDoesNotExist($this->root.'/missing');
    }

    public function testDrainRefusesWhileAnotherRequestRuns(): void
    {
        $other = $this->otherRequest();
        $start = hrtime(true);

        try {
            InFlight::drain($this->path, 0.2);
            $this->fail('expected requests_running');
        } catch (LifeboatException $e) {
            $this->assertSame('requests_running', $e->code());
        }

        $waited = (hrtime(true) - $start) / 1e9;
        $this->assertGreaterThanOrEqual(0.2, $waited, 'it waited the whole drain');
        $this->assertLessThan(2.0, $waited);
        fclose($other);
    }

    public function testWhileDrainedNewRequestsAreTurnedAway(): void
    {
        $drain = InFlight::drain($this->path, 0.2);

        $this->assertFalse(InFlight::enter($this->path), 'a new request sees the drain and never blocks');

        InFlight::end($drain);
        $this->assertTrue(InFlight::enter($this->path));
    }

    public function testDrainLetsGoOfThisProcessOwnRequest(): void
    {
        // The restoring request took the shared lock at its own bootstrap; it must not wait for itself.
        $this->assertTrue(InFlight::enter($this->path));

        InFlight::end(InFlight::drain($this->path, 0.2));
        $this->addToAssertionCount(1);
    }

    public function testDrainWaitsForARunningRequestToFinish(): void
    {
        foreach (['pcntl_fork', 'posix_kill'] as $fn) {
            if (!function_exists($fn)) {
                $this->markTestSkipped("needs ext-pcntl and ext-posix ($fn is missing)");
            }
        }
        $ready = $this->root.'/ready';
        $done = $this->root.'/done';
        $pid = pcntl_fork();
        if ($pid === 0) {
            InFlight::enter($this->path);
            touch($ready);
            usleep(300000);
            touch($done); // the request's last write
            posix_kill(getmypid(), SIGKILL); // its end releases the lock
        }
        $this->assertGreaterThan(0, $pid, 'fork');
        for ($i = 0; $i < 200 && !file_exists($ready); $i++) {
            usleep(10000);
        }
        $this->assertFileExists($ready);

        $drain = InFlight::drain($this->path, 5.0);

        $this->assertFileExists($done, 'the drain returned only after the request ended');
        InFlight::end($drain);
        pcntl_waitpid($pid, $status);
    }
}
