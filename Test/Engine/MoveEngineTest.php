<?php
use Kanboard\Core\Log\Logger;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Identity;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Core\Schema\TargetSchemaBuilder;
use Kanboard\Plugin\Lifeboat\Model\Environment;
use Kanboard\Plugin\Lifeboat\Model\ErrorText;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Model\LogModel;
use Kanboard\Plugin\Lifeboat\Model\MoveService;
use Kanboard\Plugin\Lifeboat\Model\Paths;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use Kanboard\Plugin\Lifeboat\Test\Engine\RestoreFixture;
use PHPUnit\Framework\TestCase;
use PicoDb\Database;
use Pimple\Container;

/**
 * The move to another engine end to end (spec: Flows → Move, steps 1–5; rulings R40–R45), through MoveService on
 * real databases: identity, the empty target, the schema built in this process, the copy from the snapshot with
 * the value checks, verify, the config lines.
 *
 * Each engine's process moves its own engine's database into the other two, so the `all` run covers all six
 * directions. The source is built as a move target is (TargetSchemaBuilder: Kanboard's migrations plus Lifeboat's
 * and SchedulerPlugin's) and holds the `edge` seed, SchedulerPlugin's rows and Lifeboat's own.
 *
 * @group engines
 */
class MoveEngineTest extends TestCase
{
    private const PLUGINS = [
        ['name' => 'Lifeboat', 'version' => '0.1.0', 'has_tables' => true],
        ['name' => 'SchedulerPlugin', 'version' => '1.0.1', 'has_tables' => true],
    ];

    private string $dir;
    private ?Database $db = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lifeboat-move-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/lifeboat', 0700, true);
    }

    protected function tearDown(): void
    {
        Lease::disown();
        $this->db?->closeConnection();
        RestoreFixture::rmTree($this->dir);
    }

    public static function tearDownAfterClass(): void
    {
        EngineFixture::dropAll();
    }

    public static function directions(): array
    {
        return ['into sqlite' => ['sqlite'], 'into mysql' => ['mysql'], 'into postgres' => ['postgres']];
    }

    /** @dataProvider directions */
    public function testMoveHashesMatch(string $engine): void
    {
        // sqlite → postgres (testMoveSqliteToPostgresHashesMatch) and the other five directions, one per process.
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $from = EngineFixture::engine();
        if ($engine === $from) {
            $this->markTestSkipped('a move is to another engine');
        }
        [$source, $c] = $this->source($from);
        $before = self::withoutLog(RestoreFixture::dump($source));
        $settings = $this->targetSettings($engine);
        $identity = (new MoveService($c))->check($settings);
        $this->assertSame($engine, $identity['engine']);

        $report = (new MoveService($c))->run($settings, $identity['identity'], true, 1);
        $target = $this->open($engine, $settings);

        $this->assertSame([], $report->warnings);
        $this->assertSame([$from, $engine], [$report->sourceEngine, $report->targetEngine]);
        foreach (['tasks', 'links', 'currencies', 'users', 'scheduler_runs', 'scheduler_moves', 'lifeboat_archives', 'lifeboat_log', 'lifeboat_settings'] as $table) {
            $this->assertContains($table, $report->tables);
        }
        foreach (['lifeboat_lease', 'sessions', 'remember_me', 'schema_version', 'plugin_schema_versions'] as $table) {
            $this->assertNotContains($table, $report->tables);
        }

        // Every copied table hashes the same on both sides: the shared columns, a float at single precision when
        // either side is single, a target CHAR(n) without its padding.
        $a = new Introspector($source);
        $b = new Introspector($target);
        foreach ($report->tables as $table) {
            if ($table === 'lifeboat_log') {
                continue; // the source has gained the move's own row since
            }
            [$want, $got] = self::hashes($source, $a->table($table), $target, $b->table($table));
            $this->assertSame($want, $got, "$from → $engine: $table");
        }
        $count = fn (PDO $pdo) => (int) $pdo->query('SELECT COUNT(*) FROM lifeboat_log')->fetchColumn();
        $this->assertSame($count($source) - 1, $count($target), "the log as it was at the snapshot");
        $this->assertSame(0, (int) $target->query('SELECT COUNT(*) FROM lifeboat_lease')->fetchColumn(), 'the lease row (held during the copy) is not copied');
        $this->assertSame(0, (int) $target->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
        $q = fn (string $id) => Connection::quoteIdentifier($engine, $id);
        $this->assertSame(['lifeboat', 'schedulerplugin'], $target->query('SELECT '.$q('plugin').' FROM plugin_schema_versions ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN), "the target's own version rows");
        $this->assertSame('Emoji 🛟 and ü, ß, 漢字', $target->query('SELECT title FROM tasks WHERE id = 2147483000')->fetchColumn());
        $this->assertSame([2147483647], array_map('intval', $target->query('SELECT id FROM scheduler_runs')->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertSame('ZZ', rtrim((string) $target->query("SELECT currency FROM currencies WHERE rate = 0.5")->fetchColumn(), ' '));
        // A new row on the target gets the next id (Postgres sequences reset to MAX(id)).
        $target->exec("INSERT INTO tags (name, project_id, color_id) VALUES ('after-move', 1, '')");
        $this->assertSame(3, (int) $target->query("SELECT id FROM tags WHERE name = 'after-move'")->fetchColumn());

        // Ruling R41: the lines Kanboard reads, the password never.
        $this->assertContains('DB_DRIVER='.$engine, $report->configLines['env']);
        $this->assertContains($engine === 'sqlite' ? 'DB_FILENAME='.realpath($this->dir).'/moved.sqlite' : 'DB_PASSWORD=<password>', $report->configLines['env']);
        $this->assertStringNotContainsString((string) ($settings['password'] ?? 'no password'), implode("\n", [...$report->configLines['config'], ...$report->configLines['env']]));

        // The source: unchanged but for the log row, the lease taken and released.
        $this->assertSame($before, self::withoutLog(RestoreFixture::dump($source)));
        $this->assertFalse($c['lifeboatLease']->held());
        $log = $this->db->table('lifeboat_log')->desc('id')->findOne();
        $this->assertSame(['migrate', 'ok'], [$log['action'], $log['outcome']]);
        $this->assertSame(['from' => $from, 'to' => $engine, 'target' => substr(hash('sha256', $identity['identity']), 0, 12)],
            array_diff_key(json_decode($log['detail'], true), ['seconds' => 1]));
    }

    public function testSourceUnchanged(): void
    {
        // Without the lease (`--no-lease`): no lease row, no drain, and still not one write to the source.
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $from = EngineFixture::engine();
        $engine = $from === 'postgres' ? 'sqlite' : 'postgres';
        [$source, $c] = $this->source($from);
        $before = self::withoutLog(RestoreFixture::dump($source));
        $settings = $this->targetSettings($engine);

        $report = (new MoveService($c))->run($settings, (new MoveService($c))->check($settings)['identity'], false, 1);

        $this->assertFalse($report->leased);
        $this->assertSame($before, self::withoutLog(RestoreFixture::dump($source)));
        $this->assertSame(['migrate ok'], array_map(fn ($r) => $r['action'].' '.$r['outcome'], $this->db->table('lifeboat_log')->eq('action', 'migrate')->findAll()));
    }

    public function testTargetIsSourceRefused(): void
    {
        // The same database through another spelling: the server's IP address for its container name, or the SQLite
        // file through another path.
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        [$source, $c] = $this->source($engine);
        $settings = EngineFixture::settings($engine, $source);
        if ($engine === 'sqlite') {
            $file = $settings['filename'];
            $c['lifeboatEnv']->data = dirname($file);
            $c['lifeboatEnv']->dbFile = dirname($file).'/../'.basename(dirname($file)).'/'.basename($file);
            $settings = ['driver' => 'sqlite', 'filename' => basename($file)];
            $identity = 'sqlite:'.realpath($file);
        } else {
            $ip = gethostbyname($settings['hostname']);
            $this->assertNotSame($settings['hostname'], $ip);
            $settings['hostname'] = $ip;
            $identity = Identity::of(Connection::open($settings));
            $this->assertSame(Identity::of($source), $identity, 'one identity through either spelling');
        }
        $before = self::withoutLog(RestoreFixture::dump($source));

        self::assertCode('target_is_source', fn () => (new MoveService($c))->check($settings));
        self::assertCode('target_is_source', fn () => (new MoveService($c))->run($settings, $identity, true, 1));
        $this->assertSame($before, self::withoutLog(RestoreFixture::dump($source)));
        $this->assertFalse($c['lifeboatLease']->held());
    }

    public function testNonEmptyTargetRefused(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine() === 'mysql' ? 'postgres' : 'mysql';
        [, $c] = $this->source(EngineFixture::engine());
        $blank = EngineFixture::blank($engine);
        $settings = EngineFixture::settings($engine, $blank);
        $identity = (new MoveService($c))->check($settings)['identity'];
        $blank->exec('CREATE TABLE leftover (id INTEGER)');

        self::assertCode('target_not_empty', fn () => (new MoveService($c))->check($settings));
        self::assertCode('target_not_empty', fn () => (new MoveService($c))->run($settings, $identity, true, 1));
        $this->assertSame(['leftover'], (new Introspector($blank))->tables());
    }

    public function testUnreachableTargetHidesTheDriverError(): void
    {
        // Ruling R43: a wrong password is target_unreachable {engine}, nothing of the server's message.
        EngineFixture::skipUnlessEngine($this, 'sqlite');
        [, $c] = $this->source('sqlite');
        foreach (['mysql', 'postgres'] as $engine) {
            $settings = ['password' => 'Wr0ng-pa55word'] + EngineFixture::settings($engine, EngineFixture::blank($engine));
            foreach ([fn () => (new MoveService($c))->check($settings), fn () => (new MoveService($c))->run($settings, 'x', true, 1)] as $call) {
                $e = self::assertCode('target_unreachable', $call);
                $this->assertSame(['engine' => $engine], $e->context());
                $this->assertNull($e->getPrevious());
            }
            $log = $this->db->table('lifeboat_log')->desc('id')->findOne();
            // The test server's admin user is named `postgres`, like the engine the row names rightly: not a leak.
            $leaks = ['Wr0ng', $settings['hostname'], $settings['database'], 'denied', 'authentication', ...($settings['username'] === $engine ? [] : [$settings['username']])];
            foreach ($leaks as $leak) {
                $this->assertStringNotContainsString($leak, $log['detail'], "$engine: $leak");
            }
        }
    }

    public function testRefusalAfterTheBuildLeavesTheTarget(): void
    {
        // A NUL byte cannot go into Postgres text: the pre-flight refuses against the built target, before any row
        // is written. Nothing on the target is dropped; the admin points the next attempt at an empty database.
        EngineFixture::skipUnlessEngine($this, 'sqlite');
        [$source, $c] = $this->source('sqlite');
        $source->prepare('UPDATE tasks SET title = ? WHERE id = 2')->execute(["kept\0lost"]);
        $before = self::withoutLog(RestoreFixture::dump($source));
        $settings = $this->targetSettings('postgres');
        $failure = null;

        $identity = (new MoveService($c))->check($settings)['identity'];
        $e = self::assertCode('nul_in_text', function () use ($c, $settings, $identity, &$failure): void {
            (new MoveService($c))->run($settings, $identity, true, 1, null, null, function (array $d) use (&$failure): void {
                $failure = $d;
            });
        });

        $this->assertSame([['code' => 'nul_in_text', 'table' => 'tasks', 'column' => 'title', 'id' => 2]], $e->context()['findings']);
        // Ruling R50: what the page and the CLI print of it: the row, under the move's wording, never the value.
        $this->assertSame(['tasks.title, row id 2'], ErrorText::details($e));
        $this->assertStringNotContainsString('archive', ErrorText::of($e, 'move'));
        $this->assertStringNotContainsString('kept', implode(' ', ErrorText::details($e)).ErrorText::of($e, 'move'));
        $this->assertSame(['code' => 'nul_in_text', 'phase' => 'preflight', 'target_state' => 'left_as_is'], $failure);
        $target = $this->open('postgres', $settings);
        $this->assertContains('tasks', (new Introspector($target))->tables(), 'the built schema stays');
        $this->assertSame(0, (int) $target->query('SELECT COUNT(*) FROM tasks')->fetchColumn(), 'no row copied');
        $this->assertSame($before, self::withoutLog(RestoreFixture::dump($source)));
        $this->assertFalse($c['lifeboatLease']->held());
        self::assertCode('target_not_empty', fn () => (new MoveService($c))->check($settings));
    }

    public function testTextInANumberColumnRefusedBeforeTheCopy(): void
    {
        // Final review I3 / ruling R52: SQLite keeps '12a' in an INTEGER column and 'abc' in a float one as text;
        // MySQL (strict) and Postgres would refuse the INSERT part-way with an unlocated database error. The
        // pre-flight names table, column and id instead, never the value.
        EngineFixture::skipUnlessEngine($this, 'sqlite');
        [$source, $c] = $this->source('sqlite');
        $source->prepare('UPDATE tasks SET position = ?, time_spent = ? WHERE id = 2')->execute(['12a-lb-value', 'abc-lb-value']);

        foreach (['mysql', 'postgres'] as $engine) {
            $settings = $this->targetSettings($engine);
            $identity = (new MoveService($c))->check($settings)['identity'];
            $e = self::assertCode('length_exceeded', fn () => (new MoveService($c))->run($settings, $identity, true, 1));

            $this->assertSame([
                ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'position', 'id' => 2, 'reason' => 'not_integer'],
                ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'time_spent', 'id' => 2, 'reason' => 'not_number'],
            ], $e->context()['findings'], $engine);
            $this->assertSame(['tasks.position, row id 2 (not a whole number this column holds)', 'tasks.time_spent, row id 2 (not a number, which this column needs)'], ErrorText::details($e), $engine);
            $this->assertStringNotContainsString('lb-value', json_encode($e->context()).ErrorText::of($e, 'move'), $engine);
            $this->assertSame(0, (int) $this->open($engine, $settings)->query('SELECT COUNT(*) FROM tasks')->fetchColumn(), "$engine: no row copied");
        }
        $this->assertFalse($c['lifeboatLease']->held());
    }

    public function testMariaDbIdentityFallsBackToTheServersOwnName(): void
    {
        // MariaDB has no @@server_uuid: the identity is the server's hostname, port and server_id.
        EngineFixture::skipUnlessEngine($this, 'mysql');
        $pdo = EngineFixture::blank('mysql');
        $name = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();

        $this->assertMatchesRegularExpression('/^mysql:[^\/:]+:3306#\d+\/'.preg_quote($name, '/').'$/D', Identity::of($pdo));
    }

    public function testPostgresIdentityWithoutPgControlSystem(): void
    {
        // A role that may not run pg_control_system() (hosted services revoke it) gets the server's address and port.
        EngineFixture::skipUnlessEngine($this, 'postgres');
        $pdo = EngineFixture::blank('postgres');
        $settings = EngineFixture::settings('postgres', $pdo);
        $this->assertMatchesRegularExpression('/^pgsql:\d+\/lb_t_[0-9a-f]+$/D', Identity::of($pdo));
        $role = 'lb_t_role_'.bin2hex(random_bytes(4));
        $pdo->exec("CREATE ROLE $role LOGIN PASSWORD 'lb-test-role'");
        $pdo->exec('REVOKE EXECUTE ON FUNCTION pg_catalog.pg_control_system() FROM PUBLIC');
        try {
            $limited = Connection::open(['username' => $role, 'password' => 'lb-test-role'] + $settings);
            $this->assertMatchesRegularExpression('/^pgsql:[0-9a-f.:]+:5432\/'.$settings['database'].'$/D', Identity::of($limited));
            $this->assertFalse($limited->inTransaction());
            unset($limited);
        } finally {
            $pdo->exec('GRANT EXECUTE ON FUNCTION pg_catalog.pg_control_system() TO PUBLIC');
            $pdo->exec("DROP ROLE IF EXISTS $role");
        }
    }

    /** @return array{0: string, 1: string} the two sides' hashes over the shared columns */
    private static function hashes(PDO $source, TableInfo $a, PDO $target, TableInfo $b): array
    {
        $columns = array_values(array_intersect(array_keys($a->columns), array_keys($b->columns)));
        $precision = [];
        foreach ($columns as $c) {
            $sides = [$a->columns[$c]['float'], $b->columns[$c]['float']];
            if (in_array('single', $sides, true) || in_array('double', $sides, true)) {
                $precision[$c] = in_array('single', $sides, true) ? 'single' : 'double';
            }
        }
        $padded = array_values(array_filter($columns, fn (string $c) => $b->columns[$c]['fixed']));

        return [TableHasher::hash(self::rows($source, $a), $columns, $precision, $padded), TableHasher::hash(self::rows($target, $b), $columns, $precision, $padded)];
    }

    private static function rows(PDO $pdo, TableInfo $info): Generator
    {
        foreach ((new RowReader($pdo, $info))->rows() as $row) {
            yield Normaliser::row($row, $info);
        }
    }

    private static function withoutLog(array $dump): array
    {
        unset($dump['lifeboat_log']);

        return $dump;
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

    /**
     * A Kanboard database on $engine with Lifeboat's and SchedulerPlugin's schemas, the edge seed and a row in
     * each of Lifeboat's own tables but the lease; and the plugin's container keys over it.
     *
     * @return array{0: PDO, 1: Container}
     */
    private function source(string $engine): array
    {
        $pdo = EngineFixture::blank($engine);
        $lifeboat = dirname(__DIR__, 2);
        (new TargetSchemaBuilder(self::kanboardRoot(), $this->dir.'/build-cache'))->build($pdo, $engine, [
            ['name' => 'Lifeboat', 'dir' => $lifeboat],
            ['name' => 'SchedulerPlugin', 'dir' => dirname($lifeboat).'/SchedulerPlugin'],
        ]);
        EngineFixture::seed($pdo, 'edge');
        $pdo->exec("INSERT INTO lifeboat_archives (archive_id, filename, size, sha256, created_at, kind, key_kind, includes_files, kanboard_version, engine)
            VALUES ('".str_repeat('a', 32)."', 'lifeboat-20261126T120000Z-00112233445566ff.zip.lbx', 5000000000, '".str_repeat('e', 64)."', 1795000000, 'manual', 'instance', 1, '1.2.47', '$engine')");
        $pdo->exec("INSERT INTO lifeboat_settings (name, value) VALUES ('retention', '7')");
        $pdo->exec("INSERT INTO lifeboat_log (created_at, user_id, action, outcome, detail) VALUES (1795000000, 1, 'backup', 'ok', '{}')");
        $pdo->exec("INSERT INTO sessions (id, expire_at, data) VALUES ('s1', ".(time() + 60).", '')");
        $this->db = new Database(EngineFixture::picoDbSettings($engine, $pdo));

        return [$pdo, $this->container($engine, $engine === 'sqlite' ? EngineFixture::settings('sqlite', $pdo)['filename'] : '')];
    }

    /** Settings for an empty move target on $engine: a new file in DATA_DIR for SQLite, else a blank database. */
    private function targetSettings(string $engine): array
    {
        if ($engine === 'sqlite') {
            return ['driver' => 'sqlite', 'filename' => 'moved.sqlite'];
        }

        return EngineFixture::settings($engine, EngineFixture::blank($engine));
    }

    private function open(string $engine, array $settings): PDO
    {
        return Connection::open($engine === 'sqlite' ? ['driver' => 'sqlite', 'filename' => $this->dir.'/moved.sqlite'] : $settings);
    }

    private static function kanboardRoot(): string
    {
        return dirname((new ReflectionClass(Role::class))->getFileName(), 4);
    }

    private function container(string $engine, string $dbFile): Container
    {
        $c = new Container();
        $c['db'] = $this->db;
        $c['logger'] = new Logger();
        $c['lifeboatEnv'] = new class ($c, $engine, $this->dir, $dbFile, self::kanboardRoot(), dirname(__DIR__, 3), self::PLUGINS) extends Environment {
            public function __construct(Container $c, private string $engine, public string $data, public string $dbFile, private string $root, private string $pluginsDir, private array $list)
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

            public function dataDir(): string
            {
                return $this->data;
            }

            public function dbFilename(): string
            {
                return $this->dbFile;
            }

            public function rootDir(): string
            {
                return $this->root;
            }

            public function pluginsDir(): string
            {
                return $this->pluginsDir;
            }

            public function plugins(): array
            {
                return $this->list;
            }
        };
        $c['lifeboatPaths'] = new Paths($this->dir.'/lifeboat');
        $c['lifeboatLog'] = fn ($c) => new LogModel($c);
        $c['lifeboatLease'] = fn ($c) => new Lease($c);

        return $c;
    }
}
