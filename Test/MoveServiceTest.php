<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Model\MoveReport;
use Kanboard\Plugin\Lifeboat\Model\MoveService;
use Kanboard\Plugin\Lifeboat\Test\Engine\RestoreFixture;

/**
 * The move service on the host, from Kanboard's in-memory test database into a new SQLite file (spec: Flows →
 * Move; rulings R40–R45). The six engine directions are MoveEngineTest's; this covers the rules around the copy:
 * the SQLite target file, the source check, locks, lease and drain, the log row, a failure part-way.
 */
class MoveServiceTest extends LifeboatTestCase
{
    private const TARGET = ['driver' => 'sqlite', 'filename' => 'moved.sqlite'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->env()->data = $this->base;
        $this->env()->pluginList = [];
        $this->assertSame(1, $this->container['projectModel']->create(['name' => 'Move me']));
        $this->assertSame(1, $this->container['taskCreationModel']->create(['title' => 'moved title', 'project_id' => 1]));
    }

    protected function tearDown(): void
    {
        Lease::disown();
        parent::tearDown();
    }

    private function env(): LifeboatTestEnvironment
    {
        return $this->container['lifeboatEnv'];
    }

    private function service(?float $drain = null, ?\Closure $freeBytes = null): MoveService
    {
        return new MoveService($this->container, $drain, $freeBytes);
    }

    private function source(): PDO
    {
        return $this->container['db']->getConnection();
    }

    private function target(): PDO
    {
        return Connection::open(['driver' => 'sqlite', 'filename' => $this->base.'/moved.sqlite']);
    }

    private function lastLog(): array
    {
        $rows = $this->logRows();

        return end($rows);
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

    /** The source without lifeboat_log, which a move writes its row to. */
    private function sourceDump(): array
    {
        $dump = RestoreFixture::dump($this->source());
        unset($dump['lifeboat_log']);

        return $dump;
    }

    public function testMovesIntoANewSqliteFile(): void
    {
        $source = $this->source();
        $source->exec("INSERT INTO lifeboat_settings (name, value) VALUES ('retention', '7')");
        $source->exec("INSERT INTO sessions (id, expire_at, data) VALUES ('s1', ".(time() + 60).", '')");
        $before = $this->sourceDump();
        $identity = $this->service()->check(self::TARGET);
        $this->assertSame(['identity' => 'sqlite:'.realpath($this->base).'/moved.sqlite', 'engine' => 'sqlite'], $identity);
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite', 'check() creates nothing');
        $codes = [];
        $phases = [];
        $leaseDuringCopy = null;

        $report = $this->service()->run(self::TARGET, $identity['identity'], true, 1, function (string $code) use (&$codes): void {
            $codes[] = $code;
        }, function (string $phase) use (&$phases, &$leaseDuringCopy): void {
            $phases[] = $phase;
            if ($phase === 'copy') {
                $leaseDuringCopy = $this->container['lifeboatLease']->state()['operation'] ?? null;
            }
        });

        $this->assertInstanceOf(MoveReport::class, $report);
        $this->assertSame(['target', 'lease', 'drain', 'snapshot', 'build', 'preflight', 'copy'], $phases);
        $this->assertSame('move', $leaseDuringCopy);
        $this->assertCount(1, $codes);
        $this->assertFalse($this->container['lifeboatLease']->held(), 'lease released');
        $this->assertSame(['sqlite', 'sqlite', true, []], [$report->sourceEngine, $report->targetEngine, $report->leased, $report->warnings]);
        $this->assertGreaterThan(0, $report->elapsedSeconds);
        $this->assertSame(0600, fileperms($this->base.'/moved.sqlite') & 0777);

        $target = $this->target();
        $this->assertSame('moved title', $target->query('SELECT title FROM tasks WHERE id = 1')->fetchColumn());
        $this->assertSame('7', $target->query("SELECT value FROM lifeboat_settings WHERE name = 'retention'")->fetchColumn(), "Lifeboat's own tables are copied");
        $this->assertContains('lifeboat_settings', $report->tables);
        foreach (['lifeboat_lease', 'sessions', 'remember_me', 'schema_version', 'plugin_schema_versions'] as $table) {
            $this->assertNotContains($table, $report->tables, $table);
        }
        $this->assertSame(0, (int) $target->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
        $this->assertSame(0, (int) $target->query('SELECT COUNT(*) FROM lifeboat_lease')->fetchColumn(), 'the lease row is never copied');
        // Ruling R40: Lifeboat's schema is built although the plugin list does not name it; the version rows are
        // the target's own migrations'.
        $this->assertSame([['lifeboat', 1]], $target->query('SELECT plugin, version FROM plugin_schema_versions')->fetchAll(PDO::FETCH_NUM));
        $this->assertSame(\Schema\VERSION, (int) $target->query('PRAGMA user_version')->fetchColumn());

        // Ruling R41: DB_* lines, the password a placeholder.
        $this->assertSame(['DB_DRIVER=sqlite', 'DB_FILENAME='.realpath($this->base).'/moved.sqlite'], $report->configLines['env']);

        // The source is unchanged but for the log row, and the lease came and went.
        $this->assertSame($before, $this->sourceDump());
        $log = $this->lastLog();
        $this->assertSame(['migrate', 'ok'], [$log['action'], $log['outcome']]);
        $detail = json_decode($log['detail'], true);
        $this->assertSame(['from', 'to', 'target', 'seconds'], array_keys($detail));
        $this->assertSame(substr(hash('sha256', $identity['identity']), 0, 12), $detail['target']);
        $this->assertStringNotContainsString('moved.sqlite', $log['detail']);
        $this->assertStringNotContainsString($this->base, $log['detail']);
        $this->assertSame([], self::names($this->root.'/tmp'), 'no snapshot copy left');
    }

    // Ruling R53 (pentest F1): a move leaves no .php file anywhere under DATA_DIR, where a web server that runs
    // `\.php$` before it denies data/ would execute it. The schema cache holds its copies under another extension.
    public function testMoveWritesNoPhpFileUnderTheDataDir(): void
    {
        $identity = $this->service()->check(self::TARGET);
        $this->service()->run(self::TARGET, $identity['identity'], true, 1);

        $this->assertNotSame([], glob($this->root.'/schema-cache/sqlite/*.lbschema'), 'the move used the schema cache');
        $php = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            if (str_ends_with(strtolower($f->getFilename()), '.php')) {
                $php[] = substr($f->getPathname(), strlen($this->base) + 1);
            }
        }
        $this->assertSame([], $php);
    }

    public function testWithoutTheLeaseThereIsNoLeaseAndNoDrain(): void
    {
        // A running request holds the in-flight lock: a drain would wait for it and refuse.
        $other = fopen($this->container['lifeboatPaths']->inFlight(), 'c');
        $this->assertTrue(flock($other, LOCK_SH | LOCK_NB));
        $phases = [];
        try {
            $report = $this->service(0.2)->run(self::TARGET, $this->service()->check(self::TARGET)['identity'], false, 1, function (): void {
                $this->fail('no lease, no unlock code');
            }, function (string $phase) use (&$phases): void {
                $phases[] = $phase;
            });
        } finally {
            fclose($other);
        }

        $this->assertFalse($report->leased);
        $this->assertSame(['target', 'snapshot', 'build', 'preflight', 'copy'], $phases);
        $this->assertSame('moved title', $this->target()->query('SELECT title FROM tasks WHERE id = 1')->fetchColumn());
        $this->assertNotContains('lease', array_column($this->logRows(), 'action'));
    }

    public function testRequestOutlastingTheDrainRefusesTheMove(): void
    {
        $other = fopen($this->container['lifeboatPaths']->inFlight(), 'c');
        $this->assertTrue(flock($other, LOCK_SH | LOCK_NB));
        $identity = $this->service()->check(self::TARGET)['identity'];
        $failure = null;
        try {
            self::assertCode('requests_running', function () use ($identity, &$failure): void {
                $this->service(0.2)->run(self::TARGET, $identity, true, 1, null, null, function (array $d) use (&$failure): void {
                    $failure = $d;
                });
            });
        } finally {
            fclose($other);
        }

        $this->assertSame(['code' => 'requests_running', 'phase' => 'drain', 'target_state' => 'created_empty'], $failure);
        $this->assertSame(0, filesize($this->base.'/moved.sqlite'), 'the target file was created, and left empty');
        $this->assertFalse($this->container['lifeboatLease']->held(), 'lease released');
        $this->assertSame([], (new Introspector($this->target()))->tables(), 'nothing built');
        $detail = json_decode($this->lastLog()['detail'], true);
        $this->assertSame(['from', 'to', 'target', 'seconds', 'code', 'phase'], array_keys($detail));
        $this->assertSame(['requests_running', 'drain'], [$detail['code'], $detail['phase']]);
    }

    public function testAnotherRunOrLeaseRefusesTheMove(): void
    {
        $identity = $this->service()->check(self::TARGET)['identity'];
        $lock = fopen($this->container['lifeboatPaths']->runLock(), 'c');
        flock($lock, LOCK_EX);
        try {
            self::assertCode('lease_held', fn () => $this->service()->run(self::TARGET, $identity, true, 1));
        } finally {
            fclose($lock);
        }
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');

        $this->container['lifeboatLease']->acquire('restore', 1);
        self::assertCode('lease_held', fn () => $this->service()->run(self::TARGET, $identity, true, 1));
        $this->assertSame('restore', $this->container['lifeboatLease']->state()['operation'], "another operation's lease is left alone");
        $this->assertSame([], (new Introspector($this->target()))->tables());
    }

    public static function badNames(): array
    {
        return [
            'path' => ['../moved.sqlite'], 'absolute' => ['/tmp/moved.sqlite'], 'subdir' => ['lifeboat/moved.sqlite'],
            'upper case' => ['Moved.sqlite'], 'other extension' => ['moved.db'], 'php' => ['moved.php'], 'dot first' => ['.moved.sqlite'],
            'bare extension' => ['.sqlite'], 'newline' => ["moved.sqlite\n"], 'empty' => [''], 'too long' => [str_repeat('a', 64).'.sqlite'],
        ];
    }

    /** @dataProvider badNames */
    public function testSqliteTargetIsABareNameInTheDataDir(string $name): void
    {
        // Ruling R42: never a path from request input.
        $this->expectException(InvalidArgumentException::class);
        $this->service()->check(['driver' => 'sqlite', 'filename' => $name]);
    }

    public function testSqliteTargetFileMustBeNewOrEmpty(): void
    {
        $this->assertSame('sqlite', $this->service()->check(['driver' => 'sqlite', 'filename' => str_repeat('a', 63).'.sqlite'])['engine']);
        touch($this->base.'/empty.sqlite');
        $this->assertSame('sqlite:'.realpath($this->base).'/empty.sqlite', $this->service()->check(['driver' => 'sqlite', 'filename' => 'empty.sqlite'])['identity']);

        file_put_contents($this->base.'/full.sqlite', 'x');
        mkdir($this->base.'/dir.sqlite');
        symlink($this->base.'/empty.sqlite', $this->base.'/link.sqlite');
        symlink($this->base.'/nowhere', $this->base.'/dangling.sqlite');
        foreach (['full', 'dir', 'link', 'dangling'] as $name) {
            $e = self::assertCode('target_not_empty', fn () => $this->service()->check(['driver' => 'sqlite', 'filename' => "$name.sqlite"]));
            $this->assertSame(['reason' => 'file'], $e->context(), $name);
        }
        $this->assertFileDoesNotExist($this->base.'/nowhere', 'a dangling link is never followed');

        $identity = 'sqlite:'.realpath($this->base).'/link.sqlite';
        self::assertCode('target_not_empty', fn () => $this->service()->run(['driver' => 'sqlite', 'filename' => 'link.sqlite'], $identity, false, 1));
        $this->assertSame(0, filesize($this->base.'/empty.sqlite'), 'the link target was not written');
    }

    public function testTargetIsSourceRefused(): void
    {
        // The source is a SQLite file in DATA_DIR, named through another spelling of its path.
        $file = $this->base.'/kanboard.sqlite';
        Connection::open(['driver' => 'sqlite', 'filename' => $file])->exec('CREATE TABLE t (id INTEGER)');
        $this->env()->dbFile = $this->base.'/./kanboard.sqlite';
        $target = ['driver' => 'sqlite', 'filename' => 'kanboard.sqlite'];

        self::assertCode('target_is_source', fn () => $this->service()->check($target));
        self::assertCode('target_is_source', fn () => $this->service()->run($target, 'sqlite:'.realpath($file), false, 1));
        $this->assertSame(['t'], (new Introspector(Connection::open(['driver' => 'sqlite', 'filename' => $file])))->tables());
    }

    public function testIdentityMustBeTheOneConfirmed(): void
    {
        $confirmed = $this->service()->check(self::TARGET)['identity'];
        $other = ['driver' => 'sqlite', 'filename' => 'other.sqlite'];

        $e = self::assertCode('target_is_source', fn () => $this->service()->run($other, $confirmed, true, 1));
        $this->assertSame(['reason' => 'identity_changed'], $e->context());
        $this->assertFileDoesNotExist($this->base.'/other.sqlite');
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
        $this->assertFalse($this->container['lifeboatLease']->held());
    }

    public function testNonEmptyTargetRefused(): void
    {
        touch($this->base.'/moved.sqlite');
        $identity = $this->service()->check(self::TARGET)['identity'];
        $this->target()->exec('CREATE TABLE leftover (id INTEGER)');

        // A file with a table in it is no longer empty: refused by its size before it is opened.
        self::assertCode('target_not_empty', fn () => $this->service()->check(self::TARGET));
        self::assertCode('target_not_empty', fn () => $this->service()->run(self::TARGET, $identity, true, 1));
        $this->assertSame(['leftover'], (new Introspector($this->target()))->tables());
        $this->assertFalse($this->container['lifeboatLease']->held());
    }

    public function testUnreachableTargetShowsNothingOfTheDriverError(): void
    {
        // The host has no pdo_mysql: the connection fails with the driver's own message, which must go nowhere.
        $settings = ['driver' => 'mysql', 'hostname' => 'db.example.test', 'port' => '3306', 'username' => 'kanboard', 'password' => 'S3cr3t-pa55', 'database' => 'kanboard'];

        foreach ([fn () => $this->service()->check($settings), fn () => $this->service()->run($settings, 'mysql:x/kanboard', true, 1)] as $call) {
            $e = self::assertCode('target_unreachable', $call);
            $this->assertSame(['engine' => 'mysql'], $e->context());
            $this->assertNull($e->getPrevious());
            $this->assertSame('target_unreachable', $e->getMessage());
        }
        $log = $this->lastLog();
        $this->assertSame(['migrate', 'fail'], [$log['action'], $log['outcome']]);
        foreach (['S3cr3t', 'db.example.test', 'kanboard', '3306', 'driver'] as $leak) {
            $this->assertStringNotContainsString($leak, $log['detail']);
        }
        $this->assertFalse($this->container['lifeboatLease']->held());
    }

    public function testPluginWithTablesButNoSchemaForTheTargetRefusedUpFront(): void
    {
        // Ruling R40 / spec Testing: a plugin with no schema for the target engine.
        mkdir($this->base.'/plugins/Gizmo/Schema', 0700, true);
        file_put_contents($this->base.'/plugins/Gizmo/Schema/Mysql.php', "<?php\nnamespace Kanboard\\Plugin\\Gizmo\\Schema;\nconst VERSION = 1;\n");
        $this->env()->pluginsPath = $this->base.'/plugins';
        $this->env()->pluginList = [['name' => 'Gizmo', 'version' => '1.0.0', 'has_tables' => true]];
        $identity = $this->service()->check(self::TARGET)['identity'];

        $e = self::assertCode('table_unowned', fn () => $this->service()->run(self::TARGET, $identity, true, 1));
        $this->assertSame(['plugin' => 'Gizmo', 'engine' => 'sqlite'], $e->context());
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
        $this->assertFalse($this->container['lifeboatLease']->held());

        // A plugin without tables needs no schema there.
        $this->env()->pluginList = [['name' => 'Gizmo', 'version' => '1.0.0', 'has_tables' => false]];
        $this->assertSame([], $this->service()->run(self::TARGET, $identity, false, 1)->warnings);
    }

    public function testLeftoverSourceTableRefusedBeforeTheLeaseAndTheBuild(): void
    {
        // Final review I1 / ruling R51: a table a removed plugin left behind. Nothing installed builds it on the
        // target, so the move refuses up front, naming it: no lease, no target file, no build.
        $this->source()->exec('CREATE TABLE bigboard_stale (id INTEGER PRIMARY KEY, note TEXT)');
        $this->source()->exec("INSERT INTO bigboard_stale (note) VALUES ('kept')");
        $this->source()->exec('CREATE TABLE zz_old (id INTEGER PRIMARY KEY)');
        $identity = $this->service()->check(self::TARGET)['identity'];
        $failure = null;
        $phases = [];

        $e = self::assertCode('table_unowned', function () use ($identity, &$phases, &$failure): void {
            $this->service()->run(self::TARGET, $identity, true, 1, function (): void {
                $this->fail('no lease, no unlock code');
            }, function (string $phase) use (&$phases): void {
                $phases[] = $phase;
            }, function (array $d) use (&$failure): void {
                $failure = $d;
            });
        });

        $this->assertSame(['table' => 'bigboard_stale', 'tables' => ['bigboard_stale', 'zz_old']], $e->context());
        $this->assertSame(['bigboard_stale', 'zz_old'], \Kanboard\Plugin\Lifeboat\Model\ErrorText::details($e));
        $this->assertStringContainsString('Drop the leftover table', \Kanboard\Plugin\Lifeboat\Model\ErrorText::of($e, 'move'));
        $this->assertSame(['target'], $phases);
        $this->assertSame(['code' => 'table_unowned', 'phase' => 'target', 'target_state' => 'untouched'], $failure);
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
        $this->assertFalse($this->container['lifeboatLease']->held());
        $this->assertNotContains('lease', array_column($this->logRows(), 'action'));
    }

    public function testTableThatAppearsAfterTheCheckIsRefusedAfterTheBuildByName(): void
    {
        // Ruling R51: the up-front check reads the source's table list before the lease; a table created after it
        // reaches the snapshot, and the copy plan refuses it against the built target, by name, worded the same.
        $identity = $this->service()->check(self::TARGET)['identity'];
        $failure = null;

        $e = self::assertCode('table_unowned', function () use ($identity, &$failure): void {
            $this->service()->run(self::TARGET, $identity, true, 1, null, function (string $phase): void {
                if ($phase === 'lease') {
                    $this->source()->exec('CREATE TABLE late_table (id INTEGER PRIMARY KEY)');
                }
            }, function (array $d) use (&$failure): void {
                $failure = $d;
            });
        });

        $this->assertSame(['table' => 'late_table'], $e->context());
        $this->assertSame(['late_table'], \Kanboard\Plugin\Lifeboat\Model\ErrorText::details($e));
        $this->assertStringContainsString('Drop the leftover table', \Kanboard\Plugin\Lifeboat\Model\ErrorText::of($e, 'move'));
        $this->assertSame(['code' => 'table_unowned', 'phase' => 'preflight', 'target_state' => 'left_as_is'], $failure);
        $this->assertFalse($this->container['lifeboatLease']->held());
    }

    public function testInvalidUtf8InTheSourceIsNamedByColumnAndId(): void
    {
        // Final review I2 / ruling R52: the snapshot's hash pass meets it first; the refusal reads as the
        // pre-flight's finding (table, column, integer id), never the value.
        $this->assertSame(2, $this->container['taskCreationModel']->create(['title' => 'second', 'project_id' => 1]));
        $this->source()->prepare('UPDATE tasks SET description = ? WHERE id = 2')->execute(["lb-secret-value\xff"]);
        $identity = $this->service()->check(self::TARGET)['identity'];
        $failure = null;

        $e = self::assertCode('invalid_utf8', function () use ($identity, &$failure): void {
            $this->service()->run(self::TARGET, $identity, true, 1, null, null, function (array $d) use (&$failure): void {
                $failure = $d;
            });
        });

        $this->assertSame(['findings' => [['code' => 'invalid_utf8', 'table' => 'tasks', 'column' => 'description', 'id' => 2]], 'truncated' => false], $e->context());
        $this->assertSame(['tasks.description, row id 2'], \Kanboard\Plugin\Lifeboat\Model\ErrorText::details($e));
        $this->assertSame('snapshot', $failure['phase']);
        $this->assertStringNotContainsString('lb-secret-value', json_encode($e->context()).json_encode($this->logRows()));
    }

    public function testFailureAfterTheBuildLeavesTheTargetAsItIs(): void
    {
        // A plugin migration that fails part-way: the core schema is already built on the target.
        mkdir($this->base.'/plugins/Gizmo/Schema', 0700, true);
        file_put_contents($this->base.'/plugins/Gizmo/Schema/Sqlite.php', "<?php\nnamespace Kanboard\\Plugin\\Gizmo\\Schema;\n\nuse PDO;\n\nconst VERSION = 1;\n\nfunction version_1(PDO \$pdo)\n{\n    throw new \\RuntimeException('migration failed');\n}\n");
        $this->env()->pluginsPath = $this->base.'/plugins';
        $this->env()->pluginList = [['name' => 'Gizmo', 'version' => '1.0.0', 'has_tables' => true]];
        $before = $this->sourceDump();
        $identity = $this->service()->check(self::TARGET)['identity'];
        $failure = null;

        $thrown = null;
        try {
            $this->service()->run(self::TARGET, $identity, true, 1, null, null, function (array $d) use (&$failure): void {
                $failure = $d;
            });
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertSame('migration failed', $thrown?->getMessage(), 'the plugin migration\'s own error comes through');
        $this->assertSame(['code' => 'error', 'phase' => 'build', 'target_state' => 'left_as_is'], $failure);
        $this->assertContains('tasks', (new Introspector($this->target()))->tables(), 'nothing on the target is dropped');
        $this->assertFalse($this->container['lifeboatLease']->held(), 'the source was never changed: lease released');
        $this->assertSame($before, $this->sourceDump());
        $this->assertSame([], self::names($this->root.'/tmp'));
        // The next attempt at the same target is refused: it is no longer empty.
        self::assertCode('target_not_empty', fn () => $this->service()->check(self::TARGET));
    }

    public function testTargetStateSaysWhetherTheMoveCreatedTheFile(): void
    {
        // Task 18 review M4: `untouched` only when no target file was created.
        $identity = $this->service()->check(self::TARGET)['identity'];
        $this->container['lifeboatLease']->acquire('restore', 1);
        $states = [];
        $onFailure = function (array $d) use (&$states): void {
            $states[] = $d['target_state'];
        };
        try {
            // The file is created once the target checks out; the lease is taken after it.
            self::assertCode('lease_held', fn () => $this->service()->run(self::TARGET, $identity, true, 1, null, null, $onFailure));
            // The second attempt finds the empty file already there: it creates nothing.
            self::assertCode('lease_held', fn () => $this->service()->run(self::TARGET, $identity, true, 1, null, null, $onFailure));
        } finally {
            $this->container['lifeboatLease']->release();
        }

        $this->assertSame(['created_empty', 'untouched'], $states);
        $this->assertSame(0, filesize($this->base.'/moved.sqlite'));
    }

    public function testMoveNeedsFreeDiskForItsLocalWrites(): void
    {
        // Task 18 review M3: a SQLite source is copied whole into tmp/ (VACUUM INTO) and a SQLite target fills a file
        // in DATA_DIR, so both need the source's size free (twice that when they share a disk), checked before
        // either is written.
        $identity = $this->service()->check(self::TARGET)['identity'];
        $source = $this->source();
        $size = fn () => (int) $source->query('PRAGMA page_count')->fetchColumn() * (int) $source->query('PRAGMA page_size')->fetchColumn();
        $tmp = realpath($this->root.'/tmp') ?: $this->root.'/tmp';
        $failure = null;
        $onFailure = function (array $d) use (&$failure): void {
            $failure = $d;
        };

        $seen = [];
        $need = $size();
        $service = $this->service(null, function (string $dir) use (&$seen) {
            $seen[] = $dir;

            return 0;
        });
        $e = self::assertCode('disk_space', fn () => $service->run(self::TARGET, $identity, true, 1, null, null, $onFailure));
        $this->assertSame(['need' => $need, 'free' => 0, 'where' => 'tmp'], $e->context());
        $this->assertSame([realpath($this->root.'/tmp')], $seen);
        $this->assertSame(['code' => 'disk_space', 'phase' => 'target', 'target_state' => 'untouched'], $failure);
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite', 'refused before the target file is created');
        $this->assertFalse($this->container['lifeboatLease']->held());
        $this->assertSame([], self::names($tmp), 'no snapshot copy made');

        // tmp/ has room for the copy, but the target file on the same disk needs as much again.
        $seen = [];
        $need = $size();
        $service = $this->service(null, function (string $dir) use (&$seen, $need) {
            $seen[] = $dir;

            return 2 * $need - 1;
        });
        $e = self::assertCode('disk_space', fn () => $service->run(self::TARGET, $identity, true, 1));
        $this->assertSame(['need' => 2 * $need, 'free' => 2 * $need - 1, 'where' => 'data'], $e->context());
        $this->assertSame([realpath($this->root.'/tmp'), realpath($this->base)], $seen);
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');

        // Exactly the need runs; so does unknown free space (false).
        $need = $size();
        $this->assertSame([], $this->service(null, fn () => 2 * $need)->run(self::TARGET, $identity, false, 1)->warnings);
        unlink($this->base.'/moved.sqlite');
        $this->assertSame([], $this->service(null, fn () => false)->run(self::TARGET, $identity, false, 1)->warnings);
    }

    public function testLeaseThatWillNotGoIsAWarning(): void
    {
        // Task 18 review M2: the one release in a finally still turns a failed release into a warning.
        $real = $this->container['lifeboatLease'];
        unset($this->container['lifeboatLease']);
        $this->container['lifeboatLease'] = new class ($this->container) extends Lease {
            public int $releases = 0;

            public function release(): void
            {
                $this->releases++;
                throw new \RuntimeException('cannot remove the lease file');
            }
        };
        try {
            $report = $this->service()->run(self::TARGET, $this->service()->check(self::TARGET)['identity'], true, 1);
            $this->assertSame(['lease_not_released'], $report->warnings);
            $this->assertSame(1, $this->container['lifeboatLease']->releases);
            $this->assertSame(['migrate', 'ok'], [$this->lastLog()['action'], $this->lastLog()['outcome']]);
        } finally {
            $real->release();
        }
    }

    public function testLeaseThatWillNotGoAfterAFailureIsReported(): void
    {
        // Task 19 review M1: a failed move whose lease stays held says so, for the page and the CLI to word.
        $this->source()->prepare('UPDATE tasks SET title = ? WHERE id = 1')->execute(["not utf-8 \xff"]);
        $real = $this->container['lifeboatLease'];
        unset($this->container['lifeboatLease']);
        $this->container['lifeboatLease'] = new class ($this->container) extends Lease {
            public function release(): void
            {
                throw new \RuntimeException('cannot remove the lease file');
            }
        };
        $failure = null;
        try {
            $identity = $this->service()->check(self::TARGET)['identity'];
            $onFailure = function (array $d) use (&$failure): void {
                $failure = $d;
            };
            self::assertCode('invalid_utf8', fn () => $this->service()->run(self::TARGET, $identity, true, 1, null, null, $onFailure));
        } finally {
            $real->release();
        }

        $this->assertSame('held', $failure['lease'] ?? null);
        $this->assertSame('invalid_utf8', $failure['code']);
    }

    public function testFailedMoveWithoutAStuckLeaseSaysNothingOfTheLease(): void
    {
        $this->source()->prepare('UPDATE tasks SET title = ? WHERE id = 1')->execute(["not utf-8 \xff"]);
        $identity = $this->service()->check(self::TARGET)['identity'];
        $failure = null;
        $onFailure = function (array $d) use (&$failure): void {
            $failure = $d;
        };
        self::assertCode('invalid_utf8', fn () => $this->service()->run(self::TARGET, $identity, true, 1, null, null, $onFailure));

        $this->assertArrayNotHasKey('lease', $failure);
        $this->assertFalse($this->container['lifeboatLease']->held());
    }

    public function testSettingsFromOutsideTakeTheKnownKeysOnly(): void
    {
        // Task 19: the wizard and the CLI build settings here. The web never names a file (ssl_*: CLI only).
        $mysql = ['driver' => 'mysql', 'hostname' => 'db.example.test', 'port' => 3306, 'username' => 'kb', 'password' => 'p', 'database' => 'kanboard', 'filename' => null];
        $this->assertSame(['driver' => 'mysql', 'hostname' => 'db.example.test', 'port' => '3306', 'username' => 'kb', 'password' => 'p', 'database' => 'kanboard'], MoveService::settingsFrom($mysql));
        $this->assertSame('/ca.pem', MoveService::settingsFrom(['ssl_ca' => '/ca.pem'] + $mysql, true)['ssl_ca']);
        foreach ([['ssl_ca' => '/ca.pem'] + $mysql, ['dsn' => 'mysql://x'] + $mysql, ['timeout' => '1'] + $mysql, ['port' => ['3306']] + $mysql, ['driver' => 'mssql'], []] as $i => $raw) {
            try {
                MoveService::settingsFrom($raw);
                $this->fail("case $i");
            } catch (InvalidArgumentException) {
            }
        }

        // The lines a page shows before the run ends are the run's own.
        $this->assertSame(['DB_DRIVER=sqlite', 'DB_FILENAME='.realpath($this->base).'/moved.sqlite'], $this->service()->configLines(self::TARGET)['env']);
        $this->assertSame($this->service()->run(self::TARGET, $this->service()->check(self::TARGET)['identity'], false, 1)->configLines, $this->service()->configLines(self::TARGET));
    }
}
