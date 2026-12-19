<?php
require_once __DIR__.'/support/LifeboatMcpCase.php';

use Kanboard\Plugin\Lifeboat\Model\Progress;
use Kanboard\Plugin\Lifeboat\Model\RunLock;

/** lifeboat_backups status: running, done, failed, stopped and unknown, from the progress files, the lock and the log. */
class RunStatusTest extends LifeboatMcpCase
{
    private const RUN = '0123456789abcdef';

    private function state(string $id = self::RUN): string
    {
        return $this->mcp('runStatus', ['run_id' => $id])['state'];
    }

    // Kills: an unknown or malformed id answered with another run, or with an error that says what exists.
    public function testUnknownIds(): void
    {
        $this->assertSame(['run_id' => self::RUN, 'state' => 'unknown'], $this->mcp('runStatus', ['run_id' => self::RUN]));
        $this->mcp('createBackup');
        foreach ([self::RUN, '', '../key', strtoupper('abcdefabcdefabcd'), '%'] as $bad) {
            $this->assertSame('unknown', $this->state($bad), $bad);
        }
        $this->finishRequest();
    }

    // Kills: a dead run (its worker killed) reported as running for ever.
    public function testARunWhoseProcessDiedIsStopped(): void
    {
        $this->container['lifeboatProgress']->start('backup', ['backup'], self::RUN);
        $lock = RunLock::acquire($this->root.'/run.lock', 'backup');
        $this->assertSame('running', $this->state());
        RunLock::release($lock);
        $this->assertSame('stopped', $this->state());
        $this->assertSame(['backup', 'stopped'], [$this->mcp('runStatus')['runs'][0]['operation'], $this->mcp('runStatus')['runs'][0]['state']]);
    }

    // A run writes its outcome, then lets go of the lock. Kills: one read of the progress, then the lock, which calls a
    // run that finished in between stopped.
    public function testARunThatFinishesBetweenTheTwoLooksIsNotStopped(): void
    {
        $this->container['lifeboatProgress']->start('backup', ['backup'], self::RUN);
        RunLock::release(RunLock::acquire($this->root.'/run.lock', 'backup'));
        $real = new Progress($this->container['lifeboatPaths']);
        unset($this->container['lifeboatProgress']);
        $this->container['lifeboatProgress'] = new class ($real) {
            private int $reads = 0;

            public function __construct(private Progress $real)
            {
            }

            public function read(string $op): ?array
            {
                $data = $this->real->read($op);
                if ($op === 'backup' && ++$this->reads === 1) {
                    $this->real->finish('backup', 'done', result: ['backup_id' => 7]);
                }

                return $data;
            }
        };
        $this->assertSame('done', $this->state());
    }

    // Kills: a run lost as soon as the next one of its kind starts.
    public function testAnOverwrittenRunIsFoundInTheLog(): void
    {
        $first = $this->runNow('createBackup');
        $check = $this->runNow('checkRestore', ['backup_id' => $first['backup_id']]);
        $this->runNow('createBackup');
        $this->runNow('checkRestore', ['backup_id' => $first['backup_id']]);
        $again = $this->mcp('runStatus', ['run_id' => $first['run_id']]);
        $this->assertSame(['backup', 'done', $first['backup_id']], [$again['operation'], $again['state'], $again['backup_id']]);
        $again = $this->mcp('runStatus', ['run_id' => $check['run_id']]);
        $this->assertSame(['check', 'done', $check['report']], [$again['operation'], $again['state'], $again['report']]);
    }

    // Kills: the page's worded message, which names data/lifeboat/, passed through for a run made from the web.
    public function testTheLatestRunsCarryNoWording(): void
    {
        $this->assertSame(['busy' => false, 'runs' => []], $this->mcp('runStatus'));
        $progress = $this->container['lifeboatProgress'];
        $progress->start('restore', ['preflight', 'copy']);
        $progress->finish('restore', 'failed', 'Check data/lifeboat/', ['lease' => 'held']);
        $runs = $this->mcp('runStatus')['runs'];
        $this->assertCount(1, $runs);
        $this->assertSame(['operation', 'state', 'step', 'started_at', 'updated_at'], array_keys($runs[0]));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $runs[0]['started_at']);
    }
}
