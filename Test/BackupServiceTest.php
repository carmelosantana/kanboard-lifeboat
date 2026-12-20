<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles;
use Kanboard\Plugin\Lifeboat\Core\Crypto\ArchiveCipher;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Core\Export\ExportRequest;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\ArchiveModel;
use Kanboard\Plugin\Lifeboat\Model\BackupService;
use Kanboard\Plugin\Lifeboat\Model\ErrorText;
use Kanboard\Plugin\Lifeboat\Model\ExposureCheck;
use Kanboard\Plugin\Lifeboat\Model\LogModel;
use Kanboard\Plugin\Lifeboat\Model\RetentionIncomplete;
use Kanboard\Plugin\Lifeboat\Model\RunLock;

/**
 * BackupService on Kanboard's in-memory test database: lock, sweep, export to archives/<name>.part, rename,
 * register, retention and the log. A failure, or a fatal caught by the shutdown handler, leaves nothing behind.
 */
class BackupServiceTest extends LifeboatTestCase
{
    private function service(?\Closure $exporter = null, ?\Closure $freeBytes = null): BackupService
    {
        return new BackupService($this->container, $exporter, $freeBytes);
    }

    /** An exporter stand-in that writes $bytes to the part file, then throws $e. */
    private static function failingExporter(\Throwable $e, int $bytes = 10): \Closure
    {
        return fn (PDO $pdo, TempFiles $tmp): \Closure => function (ExportRequest $r) use ($e, $bytes): never {
            file_put_contents($r->outPath, str_repeat('x', $bytes));
            throw $e;
        };
    }

    /** 0.3.4: the steps a backup reports, in order; the list it starts with names every one of them. */
    public function testReportsItsSteps(): void
    {
        $this->assertSame(['prepare', 'database', 'files', 'encrypt', 'store'], BackupService::steps(true));
        $this->assertSame(['prepare', 'database', 'encrypt', 'store'], BackupService::steps(false));

        $steps = [];
        $this->service()->create(false, null, 'manual', 1, null, function (string $step) use (&$steps): void {
            $steps[] = [$step, count($this->container['lifeboatArchives']->all())];
        });
        $this->assertSame([['database', 0], ['encrypt', 0], ['store', 0]], $steps, 'store is named before the row is registered');
    }

    /** A step callback that throws (a progress file that cannot be written) never fails the backup. */
    public function testAFailingStepCallbackNeverFailsTheBackup(): void
    {
        $id = $this->service()->create(false, null, 'manual', 1, null, static fn () => throw new \RuntimeException('no progress'));
        $this->assertNotNull($this->container['lifeboatArchives']->get($id));
    }

    public function testRetentionRunsUnderTheRunLock(): void
    {
        $probe = new class ($this->container, $this->root.'/run.lock') extends ArchiveModel {
            public ?bool $lockFree = null;

            public function __construct($c, private string $lockPath)
            {
                parent::__construct($c);
            }

            public function applyRetention(int $keep, int|array|null $except = null): array
            {
                $fh = fopen($this->lockPath, 'c');
                $this->lockFree = flock($fh, LOCK_EX | LOCK_NB);
                fclose($fh);

                return parent::applyRetention($keep, $except);
            }
        };
        unset($this->container['lifeboatArchives']);
        $this->container['lifeboatArchives'] = $probe;

        $this->service()->create(false, null, 'manual', 1);

        $this->assertFalse($probe->lockFree, 'retention ran while the run lock was free');
    }

    public function testRetentionFailureIsLoggedNotFatal(): void
    {
        // As ArchiveModel::delete does when a file cannot be removed (ArchiveModelTest covers that branch).
        unset($this->container['lifeboatArchives']);
        $this->container['lifeboatArchives'] = new class ($this->container) extends ArchiveModel {
            public function applyRetention(int $keep, int|array|null $except = null): array
            {
                throw new \RuntimeException('Cannot remove the archive file');
            }
        };

        $id = $this->service()->create(false, null, 'manual', 1);

        $this->assertNotNull($this->container['lifeboatArchives']->get($id));
        $actions = array_map(fn ($r) => $r['action'].' '.$r['outcome'], $this->logRows());
        $this->assertSame(['retention fail', 'backup ok'], $actions);
        $this->assertSame('{"code":"error"}', $this->logRows()[0]['detail']);
    }

    public function testPartialRetentionLogsWhatWasDeletedAndWhatFailed(): void
    {
        unset($this->container['lifeboatArchives']);
        $this->container['lifeboatArchives'] = new class ($this->container) extends ArchiveModel {
            public function applyRetention(int $keep, int|array|null $except = null): array
            {
                throw new RetentionIncomplete([4, 2], [3], new LifeboatException('disk_space'));
            }
        };

        $this->service()->create(false, null, 'manual', 1);

        $rows = $this->logRows();
        $this->assertSame(['retention fail', 'backup ok'], array_map(fn ($r) => $r['action'].' '.$r['outcome'], $rows));
        $this->assertSame('{"code":"disk_space","failed":[3]}', $rows[0]['detail'], 'the first failure\'s code');
        $this->assertSame([4, 2], json_decode($rows[1]['detail'], true)['retention_deleted']);
    }

    public function testStalePartsFromAKilledRunAreRemoved(): void
    {
        $archives = $this->container['lifeboatPaths']->archives();
        $stale = [
            'lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx.part',
            'lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx.part.0123456789ab.part',
        ];
        $kept = [
            'lifeboat-20261124T120001Z-0123456789abcdef.zip.lbx',
            'notes.part',
            'lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx.part.xyz',
        ];
        foreach (array_merge($stale, $kept) as $name) {
            file_put_contents($archives.'/'.$name, 'x');
        }

        $id = $this->service()->create(false, null, 'manual', 1);

        $names = self::names($archives);
        foreach ($stale as $name) {
            $this->assertNotContains($name, $names);
        }
        foreach ($kept as $name) {
            $this->assertContains($name, $names);
        }
        $this->assertContains($this->container['lifeboatArchives']->get($id)['filename'], $names);
    }

    public function testFailureWithLowDiskIsDiskSpace(): void
    {
        $free = fn (string $dir): float => str_ends_with($dir, '/archives') ? 1000.0 : 1e12;
        try {
            $this->service(self::failingExporter(new \RuntimeException('write failed')), $free)->create(false, null, 'manual', 1);
            $this->fail('expected disk_space');
        } catch (LifeboatException $e) {
            $this->assertSame('disk_space', $e->code());
            $this->assertSame(['where' => 'archives'], $e->context());
        }
        $this->assertSame('{"code":"disk_space"}', $this->logRows()[0]['detail']);
        $this->assertSame([], self::names($this->root.'/archives'));
    }

    public function testFailureWithPlentyOfDiskIsArchiveInvalidIo(): void
    {
        try {
            $this->service(self::failingExporter(new \RuntimeException('write failed')), fn () => 1e12)->create(false, null, 'manual', 1);
            $this->fail('expected archive_invalid');
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
            $this->assertSame(['reason' => 'io'], $e->context());
        }
    }

    public function testLogicErrorsSurfaceUnchanged(): void
    {
        $thrown = new \InvalidArgumentException('a bug');
        try {
            $this->service(self::failingExporter($thrown), fn () => 1e12)->create(false, null, 'manual', 1);
            $this->fail('expected the InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($thrown, $e);
        }
        $this->assertSame('{"code":"error"}', $this->logRows()[0]['detail']);
        $this->assertSame([], self::names($this->root.'/archives'));
    }

    private function brokenLog(): void
    {
        unset($this->container['lifeboatLog']);
        $this->container['lifeboatLog'] = new class ($this->container) extends LogModel {
            public function add(string $action, string $outcome, array $detail = [], ?int $userId = null): void
            {
                throw new \PDOException('log table gone');
            }
        };
    }

    public function testBrokenLogNeverReplacesTheOriginalFailure(): void
    {
        $this->brokenLog();
        try {
            $this->service(self::failingExporter(new \RuntimeException('write failed')), fn () => 1e12)->create(false, null, 'manual', 1);
            $this->fail('expected the backup failure');
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
        }
    }

    public function testBrokenLogNeverFailsASuccessfulBackup(): void
    {
        $this->brokenLog();
        $id = $this->service()->create(false, null, 'manual', 1);
        $this->assertFileExists($this->container['lifeboatArchives']->pathOf($id));
    }

    public function testCreateRegistersAndEncrypts(): void
    {
        $id = $this->service()->create(false, null, 'manual', 1);

        $all = $this->container['lifeboatArchives']->all();
        $this->assertCount(1, $all);
        $this->assertSame($id, (int) $all[0]['id']);
        $this->assertSame('manual', $all[0]['kind']);
        $this->assertSame('instance', $all[0]['key_kind']);
        $this->assertSame(0, (int) $all[0]['includes_files']);
        $this->assertSame('sqlite', $all[0]['engine']);
        $this->assertSame(1, (int) $all[0]['created_by']);
        $this->assertMatchesRegularExpression(ArchiveModel::NAME_REGEX, $all[0]['filename']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $all[0]['archive_id']);

        $path = $this->container['lifeboatArchives']->pathOf($id);
        $this->assertSame('LBX1', file_get_contents($path, false, null, 0, 4));
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->assertSame(0700, fileperms($this->root.'/archives') & 0777);
        $this->assertSame(hash_file('sha256', $path), $all[0]['sha256']);
        $this->assertSame(filesize($path), (int) $all[0]['size']);
        $this->assertSame([$all[0]['filename']], self::names($this->root.'/archives'), 'no part file left');
        $this->assertSame([], self::names($this->root.'/tmp'), 'no plaintext left');

        // It decrypts with the instance key the store holds.
        $raw = (new KeyStore($this->root, null))->instanceKey();
        $plain = $this->base.'/plain.zip';
        ArchiveCipher::decrypt($path, $plain, fn () => Key::instance($raw));
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($plain));
        $this->assertNotFalse($zip->locateName('manifest.json'));
        $zip->close();

        $log = $this->logRows();
        $this->assertCount(1, $log);
        $this->assertSame(['backup', 'ok'], [$log[0]['action'], $log[0]['outcome']]);
        $detail = json_decode($log[0]['detail'], true);
        $this->assertSame($id, $detail['archive']);
    }

    public function testPassphraseBackupIsPassphraseKind(): void
    {
        $id = $this->service()->create(false, 'correct horse battery staple', 'manual', null);
        $row = $this->container['lifeboatArchives']->get($id);
        $this->assertSame('passphrase', $row['key_kind']);
        $this->assertFalse(file_exists($this->root.'/key'), 'a passphrase backup never creates the instance key');
    }

    public function testFilesIncludedAndSkippedRecordedWithRelativePaths(): void
    {
        $files = $this->base.'/files';
        mkdir($files.'/tasks/1', 0700, true);
        file_put_contents($files.'/tasks/1/abc', 'attachment');
        file_put_contents($files.'/.htaccess', 'Deny from all');
        $this->container['lifeboatEnv']->files = $files;

        $id = $this->service()->create(true, null, 'manual', 1);

        $this->assertSame(1, (int) $this->container['lifeboatArchives']->get($id)['includes_files']);
        $detail = json_decode($this->logRows()[0]['detail'], true);
        $this->assertSame([['path' => '.htaccess', 'rule' => 'executable']], $detail['skipped']);
    }

    public function testMissingFilesDirIsArchiveInvalid(): void
    {
        $this->container['lifeboatEnv']->files = $this->base.'/nope';
        try {
            $this->service()->create(true, null, 'manual', 1);
            $this->fail('expected archive_invalid');
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
            $this->assertSame(['reason' => 'files_dir'], $e->context());
        }
        $this->assertSame([], $this->archiveRows());
        $this->assertSame('{"code":"archive_invalid"}', $this->logRows()[0]['detail']);
    }

    public function testPartialArchiveDiscarded(): void
    {
        $exporter = function (PDO $pdo, TempFiles $tmp): \Closure {
            return function (ExportRequest $r) use ($tmp): never {
                // Midway: a plaintext zip in tmp/, the encrypted part and the cipher's own part file in archives/.
                file_put_contents($tmp->create('.zip'), 'plaintext');
                file_put_contents($r->outPath, 'LBX1 half written');
                file_put_contents($r->outPath.'.0123456789ab.part', 'LBX1 half written');
                throw new \RuntimeException('Time limit stand-in');
            };
        };

        try {
            $this->service($exporter)->create(false, null, 'manual', 1);
            $this->fail('expected the exporter failure');
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
        }

        $this->assertSame([], $this->archiveRows());
        $this->assertSame([], $this->container['lifeboatArchives']->all());
        $this->assertSame([], self::names($this->root.'/archives'), 'no .part (or any) file in archives/');
        $this->assertSame([], self::names($this->root.'/tmp'), 'no plaintext in tmp/');
        $log = $this->logRows();
        $this->assertSame(['backup', 'fail'], [$log[0]['action'], $log[0]['outcome']]);
        $this->assertSame('{"code":"archive_invalid"}', $log[0]['detail']);
    }

    /**
     * PHPUnit cannot survive a real fatal, so the exporter stand-in calls the shutdown handler itself while the
     * run is in flight (exactly what PHP does after a max_execution_time fatal: shutdown functions run with the
     * run's state untouched) and checks what it left; then it throws only to unwind the test.
     */
    public function testShutdownAfterFatalDiscardsPartial(): void
    {
        $seen = null;
        $exporter = function (PDO $pdo, TempFiles $tmp) use (&$seen): \Closure {
            return function (ExportRequest $r) use ($tmp, &$seen): never {
                file_put_contents($tmp->create('.zip'), 'plaintext');
                file_put_contents($tmp->create('.sqlite'), 'snapshot');
                file_put_contents($r->outPath, 'LBX1 half written');
                file_put_contents($r->outPath.'.0123456789ab.part', 'LBX1 half written');

                BackupService::onShutdown();

                $seen = [self::names($this->root.'/archives'), self::names($this->root.'/tmp'), $this->archiveRows()];
                throw new \Error('unwind');
            };
        };

        try {
            $this->service($exporter)->create(false, null, 'manual', 1);
        } catch (\Error $e) {
            $this->assertSame('unwind', $e->getMessage());
        }

        $this->assertSame([[], [], []], $seen);
    }

    public function testShutdownWithNoRunInFlightIsHarmless(): void
    {
        $id = $this->service()->create(false, null, 'manual', 1);
        BackupService::onShutdown();
        $this->assertFileExists($this->container['lifeboatArchives']->pathOf($id));
    }

    public function testSecondConcurrentRunIsLeaseHeld(): void
    {
        $this->container['lifeboatPaths']->tmp();
        $fh = fopen($this->root.'/run.lock', 'c');
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));
        // Another run's plaintext: never swept by a run that does not hold the lock.
        file_put_contents($this->root.'/tmp/other-run.zip', 'theirs');
        try {
            $this->service()->create(false, null, 'manual', 1);
            $this->fail('expected lease_held');
        } catch (LifeboatException $e) {
            $this->assertSame('lease_held', $e->code());
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        $this->assertFileExists($this->root.'/tmp/other-run.zip');
        $this->assertSame([], $this->archiveRows());
        $this->assertSame('{"code":"lease_held"}', $this->logRows()[0]['detail']);
    }

    public function testSweepsLeftoversFromACrashedRun(): void
    {
        $this->container['lifeboatPaths']->tmp();
        file_put_contents($this->root.'/tmp/lifeboat-crashed.zip', 'old plaintext');
        $this->service()->create(false, null, 'manual', 1);
        $this->assertSame([], self::names($this->root.'/tmp'));
    }

    public function testRetentionKeepsLastFive(): void
    {
        $ids = [];
        for ($i = 0; $i < 7; $i++) {
            $ids[] = $this->service()->create(false, null, 'manual', 1);
        }

        $kept = array_map(fn (array $r) => (int) $r['id'], $this->container['lifeboatArchives']->all());
        $this->assertSame(array_reverse(array_slice($ids, 2)), $kept);
        $this->assertCount(5, self::names($this->root.'/archives'));
    }

    public function testRetentionSettingIsHonoured(): void
    {
        $this->container['lifeboatSettings']->set('retention_local', '2');
        for ($i = 0; $i < 3; $i++) {
            $this->service()->create(false, null, 'manual', 1);
        }
        $this->assertCount(2, $this->container['lifeboatArchives']->all());
    }

    /** Replaces the exposure check with one that answers $state and counts forced checks. */
    private function exposure(string $state): ExposureCheck
    {
        $stub = new class ($this->container) extends ExposureCheck {
            public string $answer = ExposureCheck::NOT_SERVED;
            public int $forced = 0;

            public function status(bool $force = false): array
            {
                $this->forced += $force ? 1 : 0;

                return ['state' => $this->answer, 'checked_at' => time()];
            }
        };
        $stub->answer = $state;
        unset($this->container['lifeboatExposure']);
        $this->container['lifeboatExposure'] = $stub;

        return $stub;
    }

    public function testServedDataDirRefusesManualAndScheduledBackups(): void
    {
        // Codex gate 2026-12-09 (finding 1): when the web server hands out data/lifeboat/, the key sits next to the
        // archives it opens. A confirmed "served" answer stops new manual and scheduled backups; it was a warning.
        $check = $this->exposure(ExposureCheck::SERVED);
        foreach (['manual', 'scheduled'] as $kind) {
            try {
                $this->service()->create(false, null, $kind, 1);
                $this->fail("a $kind backup was made while data/ is served");
            } catch (LifeboatException $e) {
                $this->assertSame('destination_refused', $e->code(), $kind);
                $this->assertSame(['reason' => 'served'], $e->context(), $kind);
            }
        }
        $this->assertSame(2, $check->forced, 'each backup asks the web server again, not the hour-old cache');
        $this->assertSame([], $this->archiveRows());
        $this->assertSame([], glob($this->root.'/archives/*') ?: []);
        $this->assertStringContainsString('web server', ErrorText::of(new LifeboatException('destination_refused', ['reason' => 'served'])));

        // Nothing was locked: the next backup, once data/ is no longer served, goes through.
        $check->answer = ExposureCheck::NOT_SERVED;
        $this->assertGreaterThan(0, $this->service()->create(false, null, 'manual', 1));
    }

    public function testSafetyBackupAndUncheckedStatesAreNotRefused(): void
    {
        // A restore's safety backup still runs (the restore pre-flight already warns, ruling R4), and only a
        // confirmed answer refuses: "could not check" and "nothing to check" do not stop a backup.
        $this->exposure(ExposureCheck::SERVED);
        $this->assertGreaterThan(0, $this->service()->create(false, null, 'safety', 1));
        foreach ([ExposureCheck::UNKNOWN, ExposureCheck::NONE, ExposureCheck::NOT_SERVED] as $state) {
            $this->exposure($state);
            $this->assertGreaterThan(0, $this->service()->create(false, null, 'manual', 1), $state);
        }
    }

    public function testImportKindIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->create(false, null, 'import', 1);
    }

    // Kills: an agent run that skips the sweep because its lock came from outside (a crashed run's plaintext would
    // stay), a run that releases a lock its caller owns, or a log row without the run id.
    public function testStartedBackupSweepsUnderTheCallersLock(): void
    {
        $this->container['lifeboatPaths']->tmp();
        file_put_contents($this->root.'/tmp/lifeboat-crashed.zip', 'old plaintext');
        $lock = RunLock::acquire($this->root.'/run.lock', 'backup');
        $id = $this->service()->createStarted(false, 'agent', 1, $lock, '0123456789abcdef');
        $this->assertTrue(is_resource($lock));
        $this->assertTrue(RunLock::heldByARun($this->root.'/run.lock'));
        RunLock::release($lock);
        $this->assertSame([], self::names($this->root.'/tmp'));
        $this->assertSame('agent', $this->container['lifeboatArchives']->get($id)['kind']);
        $detail = json_decode($this->logRows()[0]['detail'], true);
        $this->assertSame('0123456789abcdef', $detail['run']);
        $this->assertSame($id, $detail['archive']);
    }

    // Kills: a failed started run that leaves its plaintext, or a failure logged without its run id.
    public function testFailedStartedBackupIsCleanAndLoggedWithItsRun(): void
    {
        $exporter = fn (PDO $pdo, TempFiles $tmp): \Closure => function (ExportRequest $r) use ($tmp): never {
            file_put_contents($tmp->create('.zip'), 'plaintext');
            throw new LifeboatException('fk_cycle');
        };
        $lock = RunLock::acquire($this->container['lifeboatPaths']->runLock(), 'backup');
        try {
            $this->service($exporter)->createStarted(false, 'agent', 1, $lock, '0123456789abcdef');
            $this->fail('expected fk_cycle');
        } catch (LifeboatException $e) {
            $this->assertSame('fk_cycle', $e->code());
        } finally {
            RunLock::release($lock);
        }
        $this->assertSame([], self::names($this->root.'/tmp'));
        $this->assertSame(['code' => 'fk_cycle', 'run' => '0123456789abcdef'], json_decode($this->logRows()[0]['detail'], true));
    }

    // Kills: a missing attachments directory silently dropped while the database still names files in it.
    public function testWithAttachmentsRefusesAMissingDirectoryTheDatabaseNeeds(): void
    {
        $env = $this->container['lifeboatEnv'];
        $env->files = $this->base.'/files';
        $this->assertFalse($this->service()->withAttachments(true), 'nothing uploaded yet: database only');
        $this->container['projectModel']->create(['name' => 'P']);
        $this->container['taskCreationModel']->create(['title' => 'T', 'project_id' => 1]);
        $this->assertTrue($this->container['db']->table('task_has_files')->insert(['name' => 'a.txt', 'path' => 'tasks/1/x', 'task_id' => 1]));
        $this->assertFalse($this->service()->withAttachments(false), 'not asked for');
        try {
            $this->service()->withAttachments(true);
            $this->fail('expected a refusal');
        } catch (LifeboatException $e) {
            $this->assertSame(['archive_invalid', ['reason' => 'files_dir']], [$e->code(), $e->context()]);
            $this->assertStringContainsString('attachments directory', ErrorText::of($e, 'backup'));
        }
        mkdir($env->files);
        $this->assertTrue($this->service()->withAttachments(true));
    }
}
