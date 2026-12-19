<?php
require_once __DIR__.'/support/LifeboatMcpCase.php';

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\BackupService;
use Kanboard\Plugin\Lifeboat\Model\ExposureCheck;
use Kanboard\Plugin\Lifeboat\Model\Paths;
use Kanboard\Plugin\Lifeboat\Model\Progress;
use Kanboard\Plugin\Lifeboat\Model\RunLock;

/** create_backup and check_restore: what happens inside the request, what after it, and how a run lets go. */
class RunStarterTest extends LifeboatMcpCase
{
    private function busy(): bool
    {
        return RunLock::heldByARun($this->root.'/run.lock');
    }

    // Kills: the backup running inside the request, the lock taken only afterwards, or the lock never let go.
    public function testTheAnswerComesBeforeTheWork(): void
    {
        $answer = $this->mcp('createBackup');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $answer['run_id']);
        $this->assertCount(1, $this->queue);
        $this->assertSame([], $this->archiveRows());
        $this->assertTrue($this->busy());
        $this->assertSame('running', $this->mcp('runStatus', ['run_id' => $answer['run_id']])['state']);

        $this->assertSame(0, $this->container['lifeboatEnv']->finished);
        $this->finishRequest();

        $this->assertSame(1, $this->container['lifeboatEnv']->finished, 'LiteSpeed clients must not wait for the run');
        $this->assertFalse($this->busy());
        $done = $this->mcp('runStatus', ['run_id' => $answer['run_id']]);
        $row = $this->archiveRows()[0];
        $this->assertSame(['done', (int) $row['id']], [$done['state'], $done['backup_id']]);
        $this->assertSame(['agent', $this->adminId], [$row['kind'], (int) $row['created_by']]);
        $this->assertSame([], self::names($this->root.'/tmp'));
    }

    // Kills: a refusal that overwrites the running run's progress, queues work, or says only "failed".
    public function testRefusalsLeaveTheOtherRunAlone(): void
    {
        $id = $this->backup();
        $this->container['lifeboatProgress']->start('backup', ['backup'], 'aaaaaaaaaaaaaaaa');
        $this->container['lifeboatProgress']->start('check', ['check'], 'bbbbbbbbbbbbbbbb');
        $files = fn (): array => [file_get_contents($this->root.'/progress/backup.json'), file_get_contents($this->root.'/progress/check.json')];
        $before = $files();

        $lock = RunLock::acquire($this->root.'/run.lock', 'backup');
        $this->assertStringStartsWith('lease_held', $this->refusal('createBackup'));
        $this->assertStringStartsWith('lease_held', $this->refusal('checkRestore', ['backup_id' => $id]));
        RunLock::release($lock);

        $this->container['configModel']->save(['application_url' => 'https://kb.example.test/']);
        $this->container['memoryCache']->flush();
        $this->exposure->state = ExposureCheck::SERVED;
        $this->assertStringStartsWith('destination_refused', $this->refusal('createBackup'));
        $this->exposure->state = ExposureCheck::NOT_SERVED;

        $this->container['lifeboatEnv']->finishesEarly = false;
        $this->assertStringContainsString('./cli lifeboat:backup', $this->refusal('createBackup'));
        $this->assertStringContainsString('restore_link', $this->refusal('checkRestore', ['backup_id' => $id]));
        $this->container['lifeboatEnv']->finishesEarly = true;

        unset($this->container['mcpServerAfterResponse']);
        $this->assertStringContainsString('./cli lifeboat:backup', $this->refusal('createBackup'));

        $this->assertSame($before, $files());
        $this->assertSame([], $this->queue);
        $this->assertFalse($this->busy());
        $this->assertCount(1, $this->archiveRows());
    }

    // Kills: the attachments rule skipped for agents (a backup that silently loses every attachment).
    public function testMissingAttachmentsDirectory(): void
    {
        $this->assertFalse((bool) $this->archiveOf($this->runNow('createBackup'))['includes_files'], 'nothing uploaded yet');
        $this->assertTrue($this->container['db']->table('task_has_files')->insert(['name' => 'a.txt', 'path' => 'tasks/1/x', 'task_id' => 1]));
        $this->assertStringContainsString('include_files', $this->refusal('createBackup'));
        $this->assertFalse($this->busy());
        $this->assertSame('done', $this->runNow('createBackup', ['include_files' => false])['state']);
        mkdir($this->base.'/files');
        $this->assertTrue((bool) $this->archiveOf($this->runNow('createBackup'))['includes_files']);
    }

    private function archiveOf(array $run): array
    {
        return $this->container['lifeboatArchives']->get($run['backup_id']);
    }

    private function failingBackup(\Throwable $e): void
    {
        unset($this->container['lifeboatBackup']);
        $this->container['lifeboatBackup'] = new BackupService($this->container, fn (): \Closure => static fn () => throw $e);
    }

    // Kills: an exception in the work that keeps the lock, leaves the run at "running", or shows its message.
    public function testAFailedRunLetsGoAndSaysItsCode(): void
    {
        foreach ([[new LifeboatException('fk_cycle'), 'fk_cycle'], [new \PDOException('row value secret'), 'database'], [new \LogicException('/srv/kb/x'), 'error']] as [$e, $code]) {
            $this->failingBackup($e);
            $run = $this->runNow('createBackup');
            $this->assertSame(['failed', $code], [$run['state'], $run['code']]);
            $this->assertStringNotContainsString('secret', json_encode($run));
            $this->assertStringNotContainsString('/srv', json_encode($run));
            $this->assertFalse($this->busy());
        }
    }

    private function brokenProgress(int $writes): void
    {
        unset($this->container['lifeboatProgress']);
        $this->container['lifeboatProgress'] = new class ($this->container['lifeboatPaths'], $writes, $this->root) {
            private Progress $real;

            public function __construct(Paths $paths, private int $writes, private string $root)
            {
                $this->real = new Progress($paths);
            }

            public function __call(string $name, array $args): mixed
            {
                if (in_array($name, ['start', 'finish'], true) && $this->writes-- <= 0) {
                    throw new \RuntimeException('Cannot write '.$this->root);
                }

                return $this->real->{$name}(...$args);
            }
        };
    }

    // Kills: a progress file that cannot be written keeping the lock, or hiding an outcome the log has.
    public function testAProgressWriteThatFailsStillLetsGo(): void
    {
        $this->brokenProgress(1);
        $run = $this->runNow('createBackup');
        $this->assertSame('done', $run['state'], 'from the log');
        $this->assertSame((int) $this->archiveRows()[0]['id'], $run['backup_id']);
        $this->assertFalse($this->busy());

        $this->brokenProgress(0);
        $this->assertStringNotContainsString($this->root, $this->refusal('createBackup'));
        $this->assertSame([], $this->queue);
        $this->assertFalse($this->busy());
    }

    // Kills: a queue that refuses the work leaving the lock held and the run "running" for ever.
    public function testAQueueThatThrowsLetsGo(): void
    {
        unset($this->container['mcpServerAfterResponse']);
        $this->container['mcpServerAfterResponse'] = $this->container->protect(static fn () => throw new \LogicException('closed'));
        try {
            $this->mcp('createBackup');
            $this->fail('expected the queue failure');
        } catch (\LogicException) {
        }
        $this->assertFalse($this->busy());
        $this->assertSame('failed', $this->container['lifeboatProgress']->read('backup')['state']);
    }

    // Kills: agent runs retiring a person's backups.
    public function testAgentBackupsNeverRetireAPersonsBackups(): void
    {
        $mine = [$this->backup(), $this->backup()];
        $safety = $this->container['lifeboatBackup']->create(false, null, 'safety', 1);
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame('done', $this->runNow('createBackup')['state']);
        }
        $kinds = array_count_values(array_column($this->archiveRows(), 'kind'));
        $this->assertSame(['manual' => 2, 'safety' => 1, 'agent' => 3], $kinds);
        foreach ([...$mine, $safety] as $id) {
            $this->assertNotNull($this->container['lifeboatArchives']->get($id));
        }
    }

    private function title(): string
    {
        return (string) $this->container['db']->table('tasks')->eq('id', 1)->findOneColumn('title');
    }

    // Kills: a check that restores, leaves plaintext, takes the maintenance lease, or names accounts.
    public function testCheckChangesNothing(): void
    {
        mkdir($this->base.'/files');
        file_put_contents($this->base.'/files/a', 'attachment');
        $id = $this->backup(true);
        $this->container['db']->table('tasks')->eq('id', 1)->update(['title' => 'changed title']);
        $run = $this->runNow('checkRestore', ['backup_id' => $id]);
        $this->assertSame(['done', 'check', $id], [$run['state'], $run['operation'], $run['backup_id']]);
        $report = $run['report'];
        $this->assertTrue($report['restorable']);
        $this->assertNull($report['code']);
        $this->assertContains(['id' => 'version', 'result' => 'ok'], $report['checks']);
        $this->assertSame(2, $report['admins'], 'lb-admin and the stock admin, counted');
        $this->assertSame('changed title', $this->title());
        $this->assertSame(['a'], self::names($this->base.'/files'));
        $this->assertSame([], self::names($this->root.'/tmp'));
        $this->assertFalse($this->container['lifeboatLease']->held());
        $this->assertFalse($this->busy());
    }

    // Kills: a mismatch or a key that does not open the archive reported as a run that failed (the agent would retry).
    public function testABackupThatWouldNotRestoreIsAFinishedCheck(): void
    {
        $id = $this->backup();
        $env = $this->container['lifeboatEnv'];
        $env->version = '9.9.9';
        $run = $this->runNow('checkRestore', ['backup_id' => $id]);
        $this->assertSame(['done', false, 'version_mismatch'], [$run['state'], $run['report']['restorable'], $run['report']['code']]);
        $env->version = null;

        file_put_contents($this->root.'/key', random_bytes(32));
        $run = $this->runNow('checkRestore', ['backup_id' => $id]);
        $this->assertSame(['done', false, 'decrypt_failed'], [$run['state'], $run['report']['restorable'], $run['report']['code']]);
    }

    // Kills: an environment problem reported as a verdict on the backup.
    public function testAFullDiskIsAFailedCheck(): void
    {
        $id = $this->backup();
        unset($this->container['lifeboatRestore']);
        $this->container['lifeboatRestore'] = new Kanboard\Plugin\Lifeboat\Model\RestoreService($this->container, null, fn () => 1);
        $run = $this->runNow('checkRestore', ['backup_id' => $id]);
        $this->assertSame(['failed', 'disk_space'], [$run['state'], $run['code']]);
        $this->assertArrayNotHasKey('report', $run);
    }

    // Kills: an unbounded table list, or unowned tables reported as restorable.
    public function testUnownedTablesAreListedUpToFifty(): void
    {
        $db = $this->container['db']->getConnection();
        for ($i = 1; $i <= 51; $i++) {
            $db->exec(sprintf('CREATE TABLE gone_%02d (id INTEGER PRIMARY KEY)', $i));
        }
        try {
            $id = $this->backup();
        } finally {
            for ($i = 1; $i <= 51; $i++) {
                $db->exec(sprintf('DROP TABLE gone_%02d', $i));
            }
        }
        $report = $this->runNow('checkRestore', ['backup_id' => $id])['report'];
        $this->assertSame([false, 'table_unowned', true], [$report['restorable'], $report['code'], $report['unowned_tables_truncated']]);
        $this->assertCount(50, $report['unowned_tables']);
        $this->assertSame('gone_01', $report['unowned_tables'][0]);
    }
}
