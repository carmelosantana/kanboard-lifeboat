<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Core\Session\SessionHandler;
use Kanboard\Plugin\Lifeboat\Core\Crypto\ArchiveCipher;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Core\Fs\InFlight;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Console\BaseCommand;
use Kanboard\Plugin\Lifeboat\Model\BackupService;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Model\RestoreService;
use Kanboard\Plugin\Lifeboat\Model\RunLock;
use Kanboard\Plugin\Lifeboat\Subscriber\MaintenanceGate;

/**
 * Same-engine restore on Kanboard's in-memory test database (spec: Flows → Restore, steps 1–8): back up, change
 * the instance, restore, and check what came back, what was kept and what was never touched.
 */
class RestoreServiceTest extends LifeboatTestCase
{
    private string $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->files = $this->base.'/files';
        mkdir($this->files, 0755);
        $this->container['lifeboatEnv']->files = $this->files;

        $this->assertSame(1, $this->container['projectModel']->create(['name' => 'Lifeboat test']));
        $this->assertSame(1, $this->container['taskCreationModel']->create(['title' => 'archived title', 'project_id' => 1]));
    }

    protected function tearDown(): void
    {
        Lease::disown();
        parent::tearDown();
    }

    private function service(): RestoreService
    {
        return new RestoreService($this->container);
    }

    private function backup(?string $passphrase = null): int
    {
        return $this->container['lifeboatBackup']->create(true, $passphrase, 'manual', 1);
    }

    private function db(): \PicoDb\Database
    {
        return $this->container['db'];
    }

    private function title(): string
    {
        return (string) $this->db()->table('tasks')->eq('id', 1)->findOneColumn('title');
    }

    private function setTitle(string $title): void
    {
        $this->db()->table('tasks')->eq('id', 1)->update(['title' => $title]);
    }

    private function write(string $relative, string $bytes): void
    {
        $path = $this->files.'/'.$relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $bytes);
    }

    private function lastLog(): array
    {
        $rows = $this->logRows();

        return end($rows);
    }

    private function leaseHeld(): bool
    {
        return $this->container['lifeboatLease']->held();
    }

    /** @return list<string> "action outcome" for every log row */
    private function actions(): array
    {
        return array_map(fn ($r) => $r['action'].' '.$r['outcome'], $this->logRows());
    }

    private static function assertCode(string $code, callable $fn): LifeboatException
    {
        try {
            $fn();
        } catch (LifeboatException $e) {
            self::assertSame($code, $e->code(), 'context: '.json_encode($e->context()));

            return $e;
        }
        self::fail("expected $code");
    }

    /** Nothing a refused restore may leave: no lease, no safety archive, no plaintext, the live data as it was. */
    private function assertUntouched(string $title, int $archives): void
    {
        $this->assertFalse($this->leaseHeld(), 'no lease');
        $this->assertFileDoesNotExist($this->root.'/lease.lock');
        $this->assertCount($archives, $this->archiveRows(), 'no safety backup');
        $this->assertSame($title, $this->title(), 'the live database is untouched');
        $this->assertSame([], self::names($this->root.'/tmp'), 'no plaintext left in tmp/');
    }

    public function testRestoreBringsTheArchiveBack(): void
    {
        $this->write('tasks/1/aaaa', 'attachment');
        $id = $this->backup();
        $this->setTitle('changed title');
        $codes = [];

        $report = $this->service()->restore($id, null, [], 1, function (string $code) use (&$codes): void {
            $codes[] = $code;
            $this->assertTrue($this->leaseHeld());
            $this->assertTrue(Lease::ownedHere(), 'the gate must not 503 the restoring process');
        });

        $this->assertSame('archived title', $this->title());
        $this->assertCount(1, $codes);
        $this->assertMatchesRegularExpression('/^[0-9A-Z]{20}$/D', $codes[0]);
        $this->assertFalse($this->leaseHeld(), 'released');
        $this->assertFalse(Lease::ownedHere());
        $this->assertSame([], self::names($this->root.'/tmp'));
        $this->assertSame(1, $report->filesRestored);
        $this->assertSame([], $report->warnings);
        $this->assertContains('tasks', $report->tables);
        $this->assertNotContains('lifeboat_log', $report->tables);
        $this->assertSame(['backup ok', 'backup ok', 'restore ok'], $this->actions());
        $detail = json_decode($this->lastLog()['detail'], true);
        $this->assertSame($id, $detail['archive']);
        $this->assertSame($report->safetyArchiveId, $detail['safety']);
        $this->assertStringNotContainsString($codes[0], json_encode($this->logRows()).json_encode($this->log->lines), 'the unlock code is never logged');
        $this->assertContains([\Psr\Log\LogLevel::INFO, 'Lifeboat: restore ok'], $this->log->lines);
    }

    public function testDatabaseOnlyArchiveLeavesFilesAlone(): void
    {
        $id = $this->container['lifeboatBackup']->create(false, null, 'manual', 1);
        $this->setTitle('changed title');
        rmdir($this->files);

        $report = $this->service()->restore($id, null, [], 1);

        $this->assertSame('archived title', $this->title());
        $this->assertSame(0, $report->filesRestored);
        $this->assertDirectoryDoesNotExist($this->files, 'FILES_DIR is not created for an archive without files');
        $this->assertSame(0, (int) $this->container['lifeboatArchives']->get($report->safetyArchiveId)['includes_files']);
    }

    public function testWrongKeyTakesNoLease(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');

        // Wrong instance key: decrypt_failed, for pre-flight and restore alike.
        self::assertCode('decrypt_failed', fn () => $this->service()->preflight($id, Key::instance(random_bytes(32))));
        self::assertCode('decrypt_failed', fn () => $this->service()->restore($id, Key::instance(random_bytes(32)), [], 1));
        $this->assertUntouched('changed title', 1);
        $this->assertSame(['backup ok', 'restore fail'], $this->actions());
        $this->assertSame('{"code":"decrypt_failed","phase":"preflight"}', $this->lastLog()['detail']);

        // A fresh install: no key file and no LIFEBOAT_KEY. key_missing, and no new key is made.
        unlink($this->root.'/key');
        self::assertCode('key_missing', fn () => $this->service()->restore($id, null, [], 1));
        $this->assertFileDoesNotExist($this->root.'/key', 'a restore never creates an instance key');
        $this->assertUntouched('changed title', 1);
    }

    /** Decision 17: a plain zip is unencrypted_untrusted for every caller that does not pass the trust flag (the web never does). */
    public function testPlainZipNeedsTheTrustFlag(): void
    {
        $id = $this->backup();
        $name = 'lifeboat-20261125T120000Z-00112233445566ff.zip.lbx';
        $store = new KeyStore($this->root, null);
        ArchiveCipher::decrypt($this->container['lifeboatArchives']->pathOf($id), $this->container['lifeboatPaths']->import().'/'.$name, fn () => Key::instance($store->instanceKey()));
        $this->setTitle('changed title');

        $this->assertFalse($this->service()->encrypted($name));
        $this->assertTrue($this->service()->encrypted($id));
        self::assertCode('unencrypted_untrusted', fn () => $this->service()->preflight($name, null));
        self::assertCode('unencrypted_untrusted', fn () => $this->service()->restore($name, Key::instance(random_bytes(32)), [], 1));
        $this->assertUntouched('changed title', 1);
        $this->assertSame('{"code":"unencrypted_untrusted","phase":"preflight"}', $this->lastLog()['detail']);

        $this->service()->restore($name, null, [], 1, null, null, true);
        $this->assertSame('archived title', $this->title());
        $detail = json_decode($this->lastLog()['detail'], true);
        $this->assertSame(['restore', 'ok', true], [$this->lastLog()['action'], $this->lastLog()['outcome'], $detail['trust_unencrypted']]);
        $this->assertSame([], self::names($this->root.'/tmp'), 'the plain copy in tmp/ is gone');
    }

    public function testPassphraseArchiveNeedsItsPassphrase(): void
    {
        $id = $this->backup('correct horse');
        $this->setTitle('changed title');

        self::assertCode('key_missing', fn () => $this->service()->restore($id, null, [], 1));
        self::assertCode('decrypt_failed', fn () => $this->service()->restore($id, $this->service()->passphraseKey($id, 'wrong horse'), [], 1));
        $this->assertUntouched('changed title', 1);

        $report = $this->service()->preflight($id, $this->service()->passphraseKey($id, 'correct horse'));
        $this->assertSame(['admin'], $report->admins);
        $this->assertUntouched('changed title', 1);
    }

    /**
     * A long pre-flight (the whole archive decrypts, attachments too) must not die at the host's time limit or when
     * the tab closes, and a fatal part-way must not leave the plaintext in tmp/. PHPUnit cannot survive a real
     * fatal, so the exposure probe (it runs while the plaintext sits in tmp/) calls the shutdown handler itself,
     * as PHP would after a max_execution_time fatal, then throws only to unwind the test.
     */
    public function testPreflightSurvivesLongArchivesAndShutdownSweepsPlaintext(): void
    {
        $id = $this->backup();
        $this->container['lifeboatEnv']->root = $this->base;
        $seen = null;
        $probe = function () use (&$seen): never {
            $during = [ini_get('max_execution_time'), ignore_user_abort(), self::names($this->root.'/tmp') !== []];
            RestoreService::onShutdown();
            $seen = [...$during, self::names($this->root.'/tmp')];
            throw new \Error('unwind');
        };
        set_time_limit(300);
        $abort = ignore_user_abort(false);
        try {
            (new RestoreService($this->container, $probe))->preflight($id, null);
            $this->fail('expected the probe to unwind');
        } catch (\Error $e) {
            $this->assertSame('unwind', $e->getMessage());
        } finally {
            set_time_limit(0);
            ignore_user_abort((bool) $abort);
        }

        $this->assertSame(['0', 1, true, []], $seen, 'no time limit, user abort ignored, plaintext present then swept');
    }

    /**
     * Ruling R37: the lease comes before the safety backup, so no request can write between the safety snapshot
     * and the copy (the gate 503s every process but the restoring one), and a failed safety backup releases it.
     */
    public function testLeaseTakenBeforeTheSafetyBackup(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');
        $probe = new class ($this->container) extends BackupService {
            public array $seen = [];
            public bool $fail = false;

            public function createWithHeldLock(bool $includeFiles, #[\SensitiveParameter] ?string $passphrase, string $kind, ?int $userId, $lock, array $protect = []): int
            {
                $db = $this->container['db'];
                $this->seen[] = [
                    'lease' => $this->container['lifeboatLease']->held(),
                    'owned' => Lease::ownedHere(),
                    'other' => $this->otherProcess(),
                    'title' => $db->table('tasks')->eq('id', 1)->findOneColumn('title'),
                    'kind' => $kind,
                    'files' => $includeFiles,
                ];
                if ($this->fail) {
                    throw new LifeboatException('disk_space', ['where' => 'archives']);
                }

                return parent::createWithHeldLock($includeFiles, $passphrase, $kind, $userId, $lock, $protect);
            }

            /** What the gate does to another process (a request or a CLI command) while the snapshot is taken. */
            private function otherProcess(): ?int
            {
                Lease::disown();
                $status = null;
                try {
                    (new MaintenanceGate($this->container, 'cli', ['./cli', 'list'], function (int $code) use (&$status): never {
                        $status = $code;
                        throw new \RuntimeException('gate exit');
                    }))->onBootstrap();
                } catch (\RuntimeException) {
                } finally {
                    Lease::own();
                }

                return $status;
            }
        };
        unset($this->container['lifeboatBackup']);
        $this->container['lifeboatBackup'] = $probe;

        // A failed safety backup stops the restore before the copy, and releases the lease it took.
        $probe->fail = true;
        self::assertCode('disk_space', fn () => $this->service()->restore($id, null, [], 1));
        $this->assertUntouched('changed title', 1);
        $this->assertSame('{"code":"disk_space","phase":"safety","lease":"released"}', $this->lastLog()['detail']);

        $probe->fail = false;
        $report = $this->service()->restore($id, null, [], 1);

        $this->assertSame(['lease' => true, 'owned' => true, 'other' => BaseCommand::EXIT_LEASE_HELD, 'title' => 'changed title', 'kind' => 'safety', 'files' => true], $probe->seen[1]);
        $safety = $this->container['lifeboatArchives']->get($report->safetyArchiveId);
        $this->assertSame('safety', $safety['kind']);
        $this->assertSame('archived title', $this->title());
        $this->assertFalse($this->leaseHeld());

        // The safety archive holds the pre-restore database: restoring it brings the change back.
        $this->service()->restore($report->safetyArchiveId, null, [], 1);
        $this->assertSame('changed title', $this->title());
    }

    /**
     * Ruling R38: a request that passed the gate before the lease (still writing) is drained before the safety
     * snapshot: its last write happens before the snapshot, never between the snapshot and the copy.
     */
    public function testInFlightRequestDrainedBeforeTheSafetyBackup(): void
    {
        foreach (['pcntl_fork', 'posix_kill', 'pcntl_waitpid'] as $fn) {
            if (!function_exists($fn)) {
                $this->markTestSkipped("needs ext-pcntl and ext-posix ($fn is missing)");
            }
        }
        $id = $this->backup();
        $path = $this->container['lifeboatPaths']->inFlight();
        $ready = $this->base.'/ready';
        $done = $this->base.'/done';
        $pid = pcntl_fork();
        if ($pid === 0) {
            $h = fopen($path, 'c');
            flock($h, LOCK_SH);
            touch($ready);
            usleep(400000);
            touch($done); // the in-flight request's last write
            posix_kill(getmypid(), SIGKILL);
        }
        $this->assertGreaterThan(0, $pid, 'fork');
        for ($i = 0; $i < 200 && !file_exists($ready); $i++) {
            usleep(10000);
        }
        $probe = new class ($this->container) extends BackupService {
            public ?string $done = null;
            public ?bool $seen = null;

            public function createWithHeldLock(bool $includeFiles, #[\SensitiveParameter] ?string $passphrase, string $kind, ?int $userId, $lock, array $protect = []): int
            {
                $this->seen = file_exists($this->done);

                return parent::createWithHeldLock($includeFiles, $passphrase, $kind, $userId, $lock, $protect);
            }
        };
        $probe->done = $done;
        unset($this->container['lifeboatBackup']);
        $this->container['lifeboatBackup'] = $probe;
        $phases = [];

        (new RestoreService($this->container, drainSeconds: 5.0))->restore($id, null, [], 1, null, function (string $p) use (&$phases): void {
            $phases[] = $p;
        });
        pcntl_waitpid($pid, $status);

        $this->assertSame(['preflight', 'lease', 'drain', 'safety'], array_slice($phases, 0, 4));
        $this->assertTrue($probe->seen, 'the snapshot was taken only after the in-flight request ended');
    }

    public function testRequestOutlastingTheDrainRefusesTheRestore(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');
        $path = $this->container['lifeboatPaths']->inFlight();
        $other = fopen($path, 'c');
        $this->assertTrue(flock($other, LOCK_SH | LOCK_NB));

        $e = self::assertCode('requests_running', fn () => (new RestoreService($this->container, drainSeconds: 0.2))->restore($id, null, [], 1));
        $this->assertUntouched('changed title', 1);
        $this->assertSame('{"code":"requests_running","phase":"drain","lease":"released"}', $this->lastLog()['detail']);
        fclose($other);

        // The restoring request's own shared lock (taken at its bootstrap) never blocks its drain.
        try {
            $this->assertSame(InFlight::HELD, InFlight::enter($path));
            (new RestoreService($this->container, drainSeconds: 0.2))->restore($id, null, [], 1);
        } finally {
            InFlight::leave();
        }
        $this->assertSame('archived title', $this->title());
    }

    public function testAttachmentsSwappedWhole(): void
    {
        $this->write('tasks/1/aaaa', 'archived bytes');
        $this->write('projects/1/bbbb', 'project file');
        $id = $this->backup();
        $this->setTitle('changed title');
        $this->write('tasks/1/aaaa', 'a local edit that is a good deal longer than the archived bytes');
        $this->write('tasks/1/later', 'added after the backup');
        $outside = $this->base.'/outside';
        mkdir($outside, 0700);
        file_put_contents($outside.'/sentinel', 'untouched');

        // A directory in FILES_DIR that is a symlink out of it: refused before the database is touched.
        rename($this->files.'/projects', $this->base.'/projects-real');
        symlink($outside, $this->files.'/projects');
        $e = self::assertCode('archive_invalid', fn () => $this->service()->restore($id, null, [], 1));
        $this->assertSame(['rule' => 'destination', 'path' => 'projects/1/bbbb'], $e->context(), 'the relative path, rawurlencoded per segment');
        $this->assertSame(['sentinel'], self::names($outside), 'nothing written outside FILES_DIR');
        $this->assertSame('a local edit that is a good deal longer than the archived bytes', file_get_contents($this->files.'/tasks/1/aaaa'));
        $this->assertUntouched('changed title', 1);
        unlink($this->files.'/projects');
        rename($this->base.'/projects-real', $this->files.'/projects');

        // A hardlink at the target is replaced, never written through.
        unlink($this->files.'/projects/1/bbbb');
        link($outside.'/sentinel', $this->files.'/projects/1/bbbb');

        $report = $this->service()->restore($id, null, [], 1);

        $this->assertSame('archived bytes', file_get_contents($this->files.'/tasks/1/aaaa'), 'swapped whole, not merged');
        $this->assertSame('project file', file_get_contents($this->files.'/projects/1/bbbb'));
        $this->assertSame('untouched', file_get_contents($outside.'/sentinel'), 'a hardlink is replaced, not written through');
        $this->assertSame('added after the backup', file_get_contents($this->files.'/tasks/1/later'), 'files the archive does not list are kept');
        $this->assertSame(2, $report->filesRestored);
        $this->assertSame([], self::names($this->root.'/tmp'), 'staging removed');

        // A .php entry in an archive (a doctored one, re-encrypted with the instance key): refused at open.
        $this->setTitle('changed again');
        $name = $this->doctored($id, ['files/tasks/1/shell.php' => '<?php echo 1;']);
        self::assertCode('archive_invalid', fn () => $this->service()->restore($name, null, [], 1));
        $this->assertFileDoesNotExist($this->files.'/tasks/1/shell.php');
        $this->assertUntouched('changed again', 2);

        // An import reference is a bare archive name, never a path.
        foreach (['../archives/'.$this->archiveRows()[0]['filename'], '/etc/passwd', 'lifeboat-x.zip.lbx', $name.'/'] as $bad) {
            self::assertCode('archive_invalid', fn () => $this->service()->preflight($bad, null));
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSessionsEmptyAfterRestore(): void
    {
        $id = $this->backup();
        $db = $this->db();
        $this->assertNotFalse($db->table('password_reset')->insert(['token' => 'tok-1', 'user_id' => 1, 'date_expiration' => time() + 60, 'date_creation' => time(), 'ip' => '', 'user_agent' => '', 'is_active' => 1]));
        $this->assertNotFalse($db->table('invites')->insert(['email' => 'a@example.test', 'project_id' => 1, 'token' => 'tok-2']));
        $this->assertNotFalse($db->table('remember_me')->insert(['user_id' => 1, 'token' => 'tok-3', 'sequence' => 's', 'expiration' => time() + 60, 'date_creation' => time()]));
        $this->assertNotFalse($db->table('sessions')->insert(['id' => 'someone-else', 'expire_at' => time() + 60, 'data' => '']));

        // The restoring request's own session, on Kanboard's database session handler.
        ini_set('session.use_cookies', '0');
        ini_set('session.use_only_cookies', '0');
        ini_set('session.cache_limiter', '');
        session_set_save_handler(new SessionHandler($db), true);
        session_id('restoring-admin');
        $this->assertTrue(session_start());
        $_SESSION['user'] = ['id' => 1, 'role' => 'app-admin'];

        $this->service()->restore($id, null, [], 1);
        session_write_close();

        foreach (['sessions', 'remember_me', 'password_reset', 'invites'] as $table) {
            $this->assertSame(0, $db->table($table)->count(), "$table is empty");
        }
        $this->assertNotSame(PHP_SESSION_ACTIVE, session_status());
    }

    public function testApplicationUrlKept(): void
    {
        $config = $this->container['configModel'];
        $config->save(['application_url' => 'https://old.example.test/', 'application_language' => 'fr_FR']);
        $id = $this->backup();
        $config->save(['application_url' => 'https://new.example.test/', 'application_language' => 'de_DE']);

        $this->service()->restore($id, null, [], 1);

        $settings = $this->db()->hashtable('settings')->getAll('option', 'value');
        $this->assertSame('https://new.example.test/', $settings['application_url'], 'kept from the target');
        $this->assertSame('fr_FR', $settings['application_language'], 'every other setting comes from the archive');
    }

    public function testLifeboatLogPreserved(): void
    {
        $id = $this->backup();
        $this->container['lifeboatLog']->add('backup', 'ok', ['marker' => 'after the backup'], 1);
        $this->container['lifeboatSettings']->set('retention_local', '7');
        $before = $this->logRows();

        $this->service()->restore($id, null, [], 1);

        $after = $this->logRows();
        $this->assertSame($before, array_slice($after, 0, count($before)), 'no log row deleted or replaced');
        $this->assertSame(['backup ok', 'backup ok', 'backup ok', 'restore ok'], $this->actions());
        $this->assertSame(7, $this->container['lifeboatSettings']->retentionLocal(), 'Lifeboat settings kept');
        $this->assertCount(2, $this->archiveRows(), 'the archive list (with the safety archive) is the target\'s');
    }

    public function testUnownedTablesMustBeAcknowledgedExactly(): void
    {
        $pdo = $this->db()->getConnection();
        $pdo->exec('CREATE TABLE notes_entries (id INTEGER PRIMARY KEY, body TEXT)');
        $pdo->exec("INSERT INTO notes_entries VALUES (1, 'x')");
        $id = $this->backup();
        $pdo->exec('DROP TABLE notes_entries');
        $this->setTitle('changed title');

        $e = self::assertCode('table_unowned', fn () => $this->service()->restore($id, null, [], 1));
        $this->assertSame(['tables' => ['notes_entries']], $e->context());
        self::assertCode('table_unowned', fn () => $this->service()->restore($id, null, ['notes_entries', 'tasks'], 1));
        $this->assertUntouched('changed title', 1);

        $report = $this->service()->restore($id, null, ['notes_entries'], 1);
        $this->assertSame('archived title', $this->title());
        $this->assertSame(['notes_entries'], $report->skippedTables);
    }

    public function testVerifyFailureRollsBackAndReleases(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');
        // A trigger that rewrites the title on insert: the copy commits nothing because verify (inside the
        // transaction) sees a hash that differs from the archive's.
        $this->db()->getConnection()->exec("CREATE TRIGGER lb_doctor AFTER INSERT ON tasks BEGIN UPDATE tasks SET title = 'doctored' WHERE id = NEW.id; END");

        $e = self::assertCode('verify_failed', fn () => $this->service()->restore($id, null, [], 1));
        $this->assertSame('tasks', $e->context()['table']);
        $this->assertSame('changed title', $this->title(), 'rolled back');
        $this->assertFalse($this->leaseHeld(), 'a clean rollback releases the lease');
        $this->assertSame(['backup ok', 'backup ok', 'restore fail'], $this->actions());
        $this->assertSame('{"code":"verify_failed","phase":"copy","safety":'.$this->archiveRows()[1]['id'].',"lease":"released"}', $this->lastLog()['detail']);
    }

    public function testAttachmentFailureAfterCommitPutsTheSafetyBackupBack(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores directory permissions');
        }
        $this->write('projects/1/bbbb', 'archived project file');
        $this->write('tasks/1/aaaa', 'archived task file');
        $id = $this->backup();
        $this->setTitle('changed title');
        $this->write('projects/1/bbbb', 'local project file');
        $this->write('tasks/1/aaaa', 'local task file');
        // projects/ swaps first (archive order); tasks/1 refuses the rename, after the database committed.
        chmod($this->files.'/tasks/1', 0500);
        try {
            $e = self::assertCode('archive_invalid', fn () => $this->service()->restore($id, null, [], 1));
        } finally {
            chmod($this->files.'/tasks/1', 0755);
        }

        $this->assertSame(['reason' => 'io'], $e->context());
        $this->assertSame('changed title', $this->title(), 'the safety archive\'s database is back');
        $this->assertSame('local project file', file_get_contents($this->files.'/projects/1/bbbb'), 'a swapped file is put back');
        $this->assertSame('local task file', file_get_contents($this->files.'/tasks/1/aaaa'));
        $this->assertFalse($this->leaseHeld(), 'everything undone: the lease is released');
        $this->assertSame([], self::names($this->root.'/tmp'));
        $detail = json_decode($this->lastLog()['detail'], true);
        $this->assertSame(['code' => 'archive_invalid', 'phase' => 'files', 'safety' => (int) $this->archiveRows()[1]['id'], 'lease' => 'released',
            'files' => ['restored' => 1, 'removed' => 0, 'failed' => 0], 'database' => 'restored'], $detail);
    }

    public function testFailedCommitKeepsTheLease(): void
    {
        $config = $this->container['configModel'];
        $config->save(['application_url' => 'https://old.example.test/']);
        $id = $this->backup();
        $this->setTitle('changed title');
        // After verify passed, the application_url write adds a row whose foreign key SQLite checks only at COMMIT:
        // the COMMIT itself fails. From the outside that is a commit of unknown outcome, so the lease stays held.
        $this->db()->getConnection()->exec("CREATE TRIGGER lb_late AFTER UPDATE ON settings WHEN NEW.option = 'application_url'
            BEGIN INSERT INTO subtasks (title, task_id) VALUES ('orphan', 99999); END");
        $codes = [];

        try {
            $this->service()->restore($id, null, [], 1, function (string $c) use (&$codes) { $codes[] = $c; });
            $this->fail('the COMMIT should fail');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('FOREIGN KEY', $e->getMessage());
        }

        $this->assertTrue($this->leaseHeld(), 'an ambiguous failure keeps the lease for an explicit unlock');
        $this->assertFalse(Lease::ownedHere());
        $this->assertSame('changed title', $this->title(), 'SQLite did roll back');
        $this->assertSame('{"code":"database","phase":"copy","safety":2,"lease":"held"}', $this->lastLog()['detail']);
        $this->assertTrue($this->container['lifeboatLease']->unlockWithCode($codes[0], null, '203.0.113.1'), 'the run ended: the code opens it');
    }

    public function testSourceArchiveSurvivesSafetyRetention(): void
    {
        // Restoring the oldest of SAFETY_KEEP safety archives makes a new one; retention must not retire the source.
        $backup = $this->container['lifeboatBackup'];
        $ids = [];
        for ($i = 0; $i < \Kanboard\Plugin\Lifeboat\Model\ArchiveModel::SAFETY_KEEP; $i++) {
            $ids[] = $backup->create(true, null, 'safety', 1);
        }
        $oldest = $ids[0];
        $path = $this->container['lifeboatArchives']->pathOf($oldest);
        $this->setTitle('changed title');

        $this->service()->restore($oldest, null, [], 1);
        $this->assertSame('archived title', $this->title());
        $this->assertNotNull($this->container['lifeboatArchives']->get($oldest), 'kept after a successful restore');
        $this->assertFileExists($path);

        $this->setTitle('changed again');
        $this->db()->getConnection()->exec("CREATE TRIGGER lb_doctor AFTER INSERT ON tasks BEGIN UPDATE tasks SET title = 'doctored' WHERE id = NEW.id; END");
        self::assertCode('verify_failed', fn () => $this->service()->restore($oldest, null, [], 1));
        $this->assertNotNull($this->container['lifeboatArchives']->get($oldest), 'kept after a failed restore');
        $this->assertFileExists($path);
        $this->assertSame($path, $this->container['lifeboatArchives']->pathOf($oldest));
    }

    public function testHeldLeaseStopsBeforeTheSafetyBackup(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');
        $this->container['lifeboatLease']->acquire('migrate', 1);

        $e = self::assertCode('lease_held', fn () => $this->service()->restore($id, null, [], 1));
        $this->assertSame(['operation' => 'restore'], $e->context());
        $this->assertCount(1, $this->archiveRows(), 'no safety backup, so no safety pool rotation');
        $this->assertSame('changed title', $this->title());
        $this->assertSame('{"code":"lease_held","phase":"lease"}', $this->lastLog()['detail']);
        $this->assertTrue($this->leaseHeld(), 'the other lease is left alone');
    }

    public function testSafetyRestoreNeedsDiskAndLogsItsCode(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores directory permissions');
        }
        $this->write('tasks/1/aaaa', 'archived task file');
        $id = $this->backup();
        $this->setTitle('changed title');
        $this->write('tasks/1/aaaa', 'local task file');
        chmod($this->files.'/tasks/1', 0500);
        // Free space under tmp/ is asked twice: the pre-flight (plenty), then before decrypting the safety archive (none).
        $tmpCalls = 0;
        $tmpDir = realpath($this->container['lifeboatPaths']->tmp());
        $free = function (string $dir) use (&$tmpCalls, $tmpDir) {
            if ($dir === $tmpDir && ++$tmpCalls > 1) {
                return 10;
            }

            return PHP_INT_MAX;
        };
        try {
            self::assertCode('archive_invalid', fn () => (new RestoreService($this->container, null, $free))->restore($id, null, [], 1));
        } finally {
            chmod($this->files.'/tasks/1', 0755);
        }

        $this->assertSame(2, $tmpCalls);
        $detail = json_decode($this->lastLog()['detail'], true);
        $this->assertSame('not_restored', $detail['database']);
        $this->assertSame('disk_space', $detail['database_code']);
        $this->assertSame('held', $detail['lease'], 'the safety database is not back: the lease stays');
        $this->assertTrue($this->leaseHeld());
        $this->assertSame('archived title', $this->title(), 'the committed copy is left as it was, not half-replaced');
    }

    public function testManifestArchiveIdMustMatchTheHeader(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');
        $name = $this->doctored($id, [], str_repeat('ab', 16));

        $e = self::assertCode('archive_invalid', fn () => $this->service()->restore($name, null, [], 1));
        $this->assertSame(['rule' => 'archive_id'], $e->context());
        $this->assertUntouched('changed title', 1);
    }

    /** Re-encrypts archive $id's plaintext with $extra entries added, as an import named like a real archive. */
    private function doctored(int $id, array $extra, ?string $headerId = null): string
    {
        $raw = (new KeyStore($this->root, null))->instanceKey();
        $plain = $this->base.'/doctored.zip';
        ArchiveCipher::decrypt($this->container['lifeboatArchives']->pathOf($id), $plain, fn () => Key::instance($raw));
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($plain));
        foreach ($extra as $entry => $bytes) {
            $zip->addFromString($entry, $bytes);
        }
        $zip->close();
        $name = 'lifeboat-20260101T000000Z-0123456789abcdef.zip.lbx';
        $archiveId = $this->container['lifeboatArchives']->get($id)['archive_id'];
        ArchiveCipher::encrypt($plain, $this->container['lifeboatPaths']->import().'/'.$name, Key::instance($raw), hex2bin($headerId ?? $archiveId));
        unlink($plain);

        return $name;
    }

    // Kills: a pre-flight that takes a second lock (lease_held against its own caller), lets go of the caller's, or
    // leaves a crashed run's plaintext or its own behind.
    public function testPreflightRunsUnderAHeldLock(): void
    {
        $id = $this->backup();
        file_put_contents($this->container['lifeboatPaths']->tmp().'/lifeboat-crashed.zip', 'old plaintext');
        $lock = RunLock::acquire($this->root.'/run.lock', 'check');
        $report = $this->service()->preflight($id, null, heldLock: $lock);
        $this->assertFalse($report->blocking());
        $this->assertTrue(RunLock::heldByARun($this->root.'/run.lock'));
        RunLock::release($lock);
        $this->assertSame([], self::names($this->root.'/tmp'));
    }
}
