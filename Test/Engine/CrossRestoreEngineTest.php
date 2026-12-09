<?php
use Kanboard\Core\Log\Logger;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\Export\Exporter;
use Kanboard\Plugin\Lifeboat\Core\Export\ExportRequest;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Core\Schema\TargetSchemaBuilder;
use Kanboard\Plugin\Lifeboat\Model\ArchiveModel;
use Kanboard\Plugin\Lifeboat\Model\BackupService;
use Kanboard\Plugin\Lifeboat\Model\ExposureCheck;
use Kanboard\Plugin\Lifeboat\Model\Environment;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Model\LogModel;
use Kanboard\Plugin\Lifeboat\Model\Paths;
use Kanboard\Plugin\Lifeboat\Model\RestoreService;
use Kanboard\Plugin\Lifeboat\Model\SettingsModel;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use Kanboard\Plugin\Lifeboat\Test\Engine\RestoreFixture;
use PHPUnit\Framework\TestCase;
use PicoDb\Database;
use Pimple\Container;

/**
 * An archive restored into a Kanboard on another engine (spec Decisions 6, 13, 14; Task 17), through RestoreService
 * end to end: pre-flight with the value scan, lease, drain, safety backup, copy and verify, session purge.
 *
 * Each engine's process restores its own engine's archive into the other two, so the `all` run covers all six
 * directions. Both databases are built in this process by TargetSchemaBuilder (Kanboard's migrations for each
 * engine, plus Lifeboat and SchedulerPlugin), as a move target is, so each side carries its engine's own quirks:
 * MySQL's links 6–11 paired the other way round, its NULL users.lock_expiration_date for the admin, Postgres
 * padding CHAR(3), the SQLite-only legacy columns.
 *
 * @group engines
 */
class CrossRestoreEngineTest extends TestCase
{
    private const SCHEDULER = ['name' => 'SchedulerPlugin', 'version' => '1.0.1', 'has_tables' => true];

    private string $dir;
    private string $raw;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lifeboat-cross-restore-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/lifeboat/import', 0700, true);
        mkdir($this->dir.'/export-tmp', 0700);
        mkdir($this->dir.'/files', 0700);
        $this->raw = random_bytes(32);
    }

    protected function tearDown(): void
    {
        Lease::disown();
        RestoreFixture::rmTree($this->dir);
    }

    public static function tearDownAfterClass(): void
    {
        EngineFixture::dropAll();
    }

    public static function targets(): array
    {
        return ['into sqlite' => ['sqlite'], 'into mysql' => ['mysql'], 'into postgres' => ['postgres']];
    }

    /** @dataProvider targets */
    public function testArchiveRestoresIntoAnotherEngine(string $target): void
    {
        // Kills: the engine refusal kept; a float hashed at double precision on a MySQL target (Decision 13); a
        // MySQL FLOAT read at the 6 digits MySQL prints; Postgres CHAR padding compared as data; links 6–11 kept
        // from the target's own migration.
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $sourceEngine = EngineFixture::engine();
        if ($target === $sourceEngine) {
            $this->markTestSkipped('same engine: RestoreServiceEngineTest');
        }
        $source = $this->built($sourceEngine);
        EngineFixture::seed($source, 'edge');
        $name = $this->export($source);
        $pdo = $this->built($target);
        $db = new Database(EngineFixture::picoDbSettings($target, $pdo));
        $pdo = $db->getConnection();
        $pdo->exec("INSERT INTO sessions (id, expire_at, data) VALUES ('s1', ".(time() + 60).", '')");

        $report = (new RestoreService($this->container($db, $target)))->restore($name, Key::instance($this->raw), [], 1);

        $this->assertSame([], $report->warnings);
        $this->assertSame($sourceEngine, $report->preflight->archive['source_engine']);
        foreach (['length_exceeded', 'invalid_utf8'] as $code) {
            $this->assertTrue(self::check($report->preflight->checks, $code)['ok'], $code);
        }
        foreach (['tasks', 'links', 'currencies', 'users', 'scheduler_runs', 'scheduler_moves'] as $table) {
            $this->assertContains($table, $report->tables);
        }
        $this->assertNotContains('schema_version', $report->tables);
        $this->assertNotContains('plugin_schema_versions', $report->tables);
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
        $this->assertSame($sourceEngine === 'sqlite' ? ['users' => ['is_admin', 'is_project_admin']] : [], array_intersect_key($report->preflight->droppedColumns, ['users' => 1]));

        // Every restored table hashes the same on both sides: the shared columns, a float at single precision when
        // either side is single, a target CHAR(n) without its padding.
        $from = new Introspector($source);
        $to = new Introspector($pdo);
        foreach ($report->tables as $table) {
            $a = $from->table($table);
            $b = $to->table($table);
            $columns = array_values(array_intersect(array_keys($a->columns), array_keys($b->columns)));
            $precision = [];
            foreach ($columns as $c) {
                $sides = [$a->columns[$c]['float'], $b->columns[$c]['float']];
                if (in_array('single', $sides, true) || in_array('double', $sides, true)) {
                    $precision[$c] = in_array('single', $sides, true) ? 'single' : 'double';
                }
            }
            $padded = array_values(array_filter($columns, fn (string $c) => $b->columns[$c]['fixed']));
            $this->assertSame(
                TableHasher::hash(self::rows($source, $a), $columns, $precision, $padded),
                TableHasher::hash(self::rows($pdo, $b), $columns, $precision, $padded),
                "$sourceEngine → $target: $table",
            );
        }

        $links = 'SELECT l.id, l.label, l.opposite_id FROM links l ORDER BY l.id';
        $this->assertSame($source->query($links)->fetchAll(PDO::FETCH_NUM), $pdo->query($links)->fetchAll(PDO::FETCH_NUM), 'links come whole from the archive');
        $this->assertSame([2147483647], array_map('intval', $pdo->query('SELECT id FROM scheduler_runs')->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertSame('cron', $pdo->query('SELECT '.($target === 'mysql' ? '`trigger`' : '"trigger"').' FROM scheduler_runs')->fetchColumn());
        $lock = $pdo->query('SELECT lock_expiration_date FROM users WHERE id = 1')->fetchColumn();
        $sourceLock = $source->query('SELECT lock_expiration_date FROM users WHERE id = 1')->fetchColumn();
        $this->assertSame($sourceLock === null ? null : (int) $sourceLock, $lock === null ? null : (int) $lock, "the admin's lock_expiration_date as the source had it (MySQL: NULL)");
        // MySQL prints a FLOAT with 6 digits; RowReader reads it as a double.
        $rate = $target === 'mysql' ? '(rate + 0E0)' : 'rate';
        $this->assertSame('1.2345679', Normaliser::float((float) $pdo->query("SELECT $rate FROM currencies WHERE currency = 'XTS'")->fetchColumn(), 'single'));
        $this->assertSame('1.1234565', Normaliser::float((float) $pdo->query("SELECT $rate FROM currencies WHERE currency = 'XTR'")->fetchColumn(), 'single'));
        // Decision 13: the report lists the columns compared at single precision (MySQL FLOAT, Postgres real).
        $this->assertContains('rate', $report->preflight->singleColumns['currencies'] ?? []);
        if (in_array('mysql', [$sourceEngine, $target], true)) {
            $this->assertEqualsCanonicalizing(['time_estimated', 'time_spent'], $report->preflight->singleColumns['tasks'] ?? []);
        }
        $this->assertSame('ZZ', rtrim((string) $pdo->query("SELECT currency FROM currencies WHERE rate = 0.5")->fetchColumn(), ' '));
        $this->assertSame('Emoji 🛟 and ü, ß, 漢字', $pdo->query('SELECT title FROM tasks WHERE id = 2147483000')->fetchColumn());
        $this->assertSame(9007199254740000, (int) $pdo->query('SELECT date_due FROM tasks WHERE id = 2147483000')->fetchColumn());
        if ($target === 'mysql') {
            $this->assertSame(1, (int) $pdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn());
        }
        $db->closeConnection();
    }

    public static function lossyValues(): array
    {
        return [
            // pdo_pgsql would cut "abc\0def" at the NUL without an error.
            'NUL into postgres' => ['postgres', 'tasks', 'title', "kept\0lost", ['code' => 'nul_in_text', 'table' => 'tasks', 'column' => 'title', 'id' => 2]],
            // tasks.reference is VARCHAR(191) on MySQL; STRICT_ALL_TABLES is only on Lifeboat's own connections.
            'too long for mysql' => ['mysql', 'tasks', 'reference', str_repeat('r', 256), ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'reference', 'id' => 2]],
            // Ruling R48: MySQL CHAR(3) would strip the space. currencies has no integer key, so no id.
            'trailing space into mysql CHAR' => ['mysql', 'currencies', 'currency', 'US ', ['code' => 'length_exceeded', 'table' => 'currencies', 'column' => 'currency', 'id' => null, 'reason' => 'trailing_space']],
        ];
    }

    /** @dataProvider lossyValues */
    public function testLossyValueRefusedBeforeAnyWrite(string $target, string $table, string $column, string $value, array $finding): void
    {
        EngineFixture::skipUnlessEngine($this, 'sqlite');
        $code = $finding['code'];
        $source = $this->built('sqlite');
        EngineFixture::seed($source, 'basic');
        if ($table === 'currencies') {
            $source->prepare('INSERT INTO currencies (currency, rate) VALUES (?, 1)')->execute([$value]);
        } else {
            $source->prepare("UPDATE $table SET $column = ? WHERE id = 2")->execute([$value]);
        }
        $name = $this->export($source);
        $pdo = $this->built($target);
        $db = new Database(EngineFixture::picoDbSettings($target, $pdo));
        $before = RestoreFixture::dump($db->getConnection());
        $c = $this->container($db, $target);

        try {
            (new RestoreService($c))->restore($name, Key::instance($this->raw), [], 1);
            $this->fail("$code expected");
        } catch (LifeboatException $e) {
            $this->assertSame($code, $e->code());
            $this->assertSame([$finding], $e->context()['findings']);
            $this->assertFalse($e->context()['truncated']);
        }
        $this->assertFalse($c['lifeboatLease']->held(), 'no lease');
        $this->assertSame([], $c['lifeboatArchives']->all(), 'no safety backup');
        $after = RestoreFixture::dump($db->getConnection());
        unset($before['lifeboat_log'], $after['lifeboat_log']);
        $this->assertSame($before, $after, 'nothing written');
        $db->closeConnection();
    }

    /** A blank database on $engine with Kanboard's schema plus Lifeboat's and SchedulerPlugin's. */
    private function built(string $engine): PDO
    {
        $pdo = EngineFixture::blank($engine);
        $lifeboat = dirname(__DIR__, 2);
        $kanboard = dirname((new ReflectionClass(Role::class))->getFileName(), 4);
        (new TargetSchemaBuilder($kanboard, $this->dir.'/schema-cache'))->build($pdo, $engine, [
            ['name' => 'Lifeboat', 'dir' => $lifeboat],
            ['name' => 'SchedulerPlugin', 'dir' => dirname($lifeboat).'/SchedulerPlugin'],
        ]);

        return $pdo;
    }

    /** Exports $source into import/ under an archive name and answers that name. */
    private function export(PDO $source): string
    {
        $name = 'lifeboat-20261126T120000Z-'.bin2hex(random_bytes(8)).'.zip.lbx';
        (new Exporter($source, new TempFiles($this->dir.'/export-tmp')))->export(new ExportRequest(
            kanboardVersion: '1.2.47',
            plugins: [self::SCHEDULER],
            filesDir: null,
            outPath: $this->dir.'/lifeboat/import/'.$name,
            key: Key::instance($this->raw),
        ));

        return $name;
    }

    private static function rows(PDO $pdo, TableInfo $info): Generator
    {
        foreach ((new RowReader($pdo, $info))->rows() as $row) {
            yield Normaliser::row($row, $info);
        }
    }

    private static function check(array $checks, string $id): ?array
    {
        foreach ($checks as $check) {
            if ($check['id'] === $id) {
                return $check;
            }
        }

        return null;
    }

    /** The plugin's container keys over $db on $engine, as RestoreServiceEngineTest builds them. */
    private function container(Database $db, string $engine): Container
    {
        $c = new Container();
        $c['db'] = $db;
        $c['logger'] = new Logger();
        $files = $this->dir.'/files';
        $c['lifeboatEnv'] = new class ($c, $engine, $files) extends Environment {
            public function __construct(Container $c, private string $engine, private string $files)
            {
                parent::__construct($c);
            }

            public function kanboardVersion(): string
            {
                return '1.2.47';
            }

            public function driver(): string
            {
                return $this->engine;
            }

            public function filesDir(): string
            {
                return $this->files;
            }

            public function rootDir(): string
            {
                return '/nonexistent-kanboard-root';
            }

            public function envKey(): ?string
            {
                return null;
            }

            public function plugins(): array
            {
                return [['name' => 'SchedulerPlugin', 'version' => '1.0.1', 'has_tables' => true]];
            }
        };
        $c['lifeboatPaths'] = new Paths($this->dir.'/lifeboat');
        $c['lifeboatArchives'] = fn ($c) => new ArchiveModel($c);
        $c['lifeboatLog'] = fn ($c) => new LogModel($c);
        $c['lifeboatSettings'] = fn ($c) => new SettingsModel($c);
        $c['lifeboatBackup'] = fn ($c) => new BackupService($c);
        // BackupService asks the exposure check before a manual backup. This container has no config model, so the
        // check answers "nothing to check", as it does with no application_url.
        $c['lifeboatExposure'] = fn ($c) => new class ($c) extends ExposureCheck {
            public function status(bool $force = false): array
            {
                return ['state' => ExposureCheck::NONE, 'checked_at' => null];
            }
        };
        $c['lifeboatLease'] = fn ($c) => new Lease($c);

        return $c;
    }
}
