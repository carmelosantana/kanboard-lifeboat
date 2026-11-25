<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\RunLock;

/**
 * run.lock (rulings R21, R25, R29): acquire() retries a held lock for about 100 ms before lease_held, because the
 * status endpoint's liveness probe holds it for a moment and a run starting then must not be refused.
 */
class RunLockTest extends LifeboatTestCase
{
    private function path(): string
    {
        return $this->container['lifeboatPaths']->runLock();
    }

    /** @return resource another open file description holding the lock, as the liveness probe does */
    private function holdElsewhere()
    {
        $fh = fopen($this->path(), 'c');
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));

        return $fh;
    }

    /** Ruling R36: a run lock that cannot be opened (data/lifeboat/ not writable) is a worded setup error. */
    public function testUnopenableLockIsASetupError(): void
    {
        try {
            RunLock::acquire($this->base.'/no-such-dir/run.lock', 'backup');
            $this->fail('expected archive_invalid');
        } catch (LifeboatException $e) {
            $this->assertSame(['archive_invalid', ['reason' => 'io', 'where' => 'lifeboat']], [$e->code(), $e->context()]);
        }
    }

    public function testBriefContentionIsWaitedOut(): void
    {
        $probe = $this->holdElsewhere();
        $sleeps = [];
        $lock = RunLock::acquire($this->path(), 'backup', function (int $us) use (&$sleeps, $probe): void {
            $sleeps[] = $us;
            // The probe lets go while the run waits.
            flock($probe, LOCK_UN);
        });
        try {
            $this->assertCount(1, $sleeps, 'one short wait, then the lock');
            $this->assertTrue(RunLock::heldByARun($this->path()));
        } finally {
            RunLock::release($lock);
            fclose($probe);
        }
    }

    public function testAHeldLockIsLeaseHeldAfterAboutATenthOfASecond(): void
    {
        $other = $this->holdElsewhere();
        $sleeps = [];
        try {
            RunLock::acquire($this->path(), 'restore', function (int $us) use (&$sleeps): void {
                $sleeps[] = $us;
            });
            $this->fail('expected lease_held');
        } catch (LifeboatException $e) {
            $this->assertSame('lease_held', $e->code());
            $this->assertSame(['operation' => 'restore'], $e->context());
        } finally {
            fclose($other);
        }
        $this->assertGreaterThanOrEqual(3, count($sleeps), 'a few short sleeps');
        $this->assertLessThanOrEqual(10, count($sleeps));
        $this->assertGreaterThanOrEqual(80_000, array_sum($sleeps));
        $this->assertLessThanOrEqual(150_000, array_sum($sleeps));
    }

    public function testRealSleepsStayShort(): void
    {
        $other = $this->holdElsewhere();
        $start = hrtime(true);
        try {
            RunLock::acquire($this->path(), 'backup');
            $this->fail('expected lease_held');
        } catch (LifeboatException $e) {
            $this->assertSame('lease_held', $e->code());
        } finally {
            fclose($other);
        }
        $ms = (hrtime(true) - $start) / 1e6;
        $this->assertGreaterThanOrEqual(80, $ms);
        $this->assertLessThan(1000, $ms);
    }
}
