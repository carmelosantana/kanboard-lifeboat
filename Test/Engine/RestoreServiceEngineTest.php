<?php
use Kanboard\Core\Log\Logger;
use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveReader;
use Kanboard\Plugin\Lifeboat\Core\Archive\EntryPolicy;
use Kanboard\Plugin\Lifeboat\Core\Crypto\ArchiveCipher;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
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
 * The Kanboard glue end to end on every engine: BackupService, then RestoreService (safety backup, lease, copy and
 * verify, attachments, session purge) through PicoDb on the engine under test.
 *
 * @group engines
 */
class RestoreServiceEngineTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lifeboat-restore-service-engine-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/files/tasks/1', 0755, true);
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

    public function testRestoreOnEachEngine(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $seeded = EngineFixture::fresh($engine);
        EngineFixture::seed($seeded, 'basic');
        $db = new Database(EngineFixture::settings($engine, $seeded) + ['charset' => 'utf8mb4']);
        $seeded = null;
        $pdo = $db->getConnection();
        require_once __DIR__.'/../../Schema/'.['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'][$engine].'.php';
        \Kanboard\Plugin\Lifeboat\Schema\version_1($pdo);
        file_put_contents($this->dir.'/files/tasks/1/aaaa', 'archived attachment');
        $c = $this->container($db, $engine);

        $id = $c['lifeboatBackup']->create(true, null, 'manual', 1);
        $pdo->exec("UPDATE tasks SET title = 'changed after the backup' WHERE id = 1");
        file_put_contents($this->dir.'/files/tasks/1/aaaa', 'changed attachment');
        $pdo->exec("INSERT INTO sessions (id, expire_at, data) VALUES ('s1', ".(time() + 60).", '')");

        $report = (new RestoreService($c))->restore($id, null, [], 1);

        $this->assertSame([], $report->warnings);
        $this->assertFalse($c['lifeboatLease']->held(), 'lease released');
        $this->assertSame('archived attachment', file_get_contents($this->dir.'/files/tasks/1/aaaa'));
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
        $actions = $pdo->query('SELECT action, outcome FROM lifeboat_log ORDER BY id')->fetchAll(PDO::FETCH_NUM);
        $this->assertSame([['backup', 'ok'], ['backup', 'ok'], ['restore', 'ok']], $actions);
        $this->assertSame('safety', $c['lifeboatArchives']->get($report->safetyArchiveId)['kind']);

        // Every restored table hashes to the archive's manifest value.
        $plain = $this->dir.'/plain.zip';
        $raw = (new KeyStore($this->dir.'/lifeboat', null))->instanceKey();
        ArchiveCipher::decrypt($c['lifeboatArchives']->pathOf($id), $plain, fn () => Key::instance($raw));
        $reader = ArchiveReader::open($plain, new EntryPolicy());
        try {
            $m = $reader->manifest();
            $introspector = new Introspector($pdo);
            $this->assertContains('tasks', $report->tables);
            foreach ($report->tables as $table) {
                $t = $m->table($table);
                $info = $introspector->table($table);
                $rows = (function () use ($pdo, $info): Generator {
                    foreach ((new RowReader($pdo, $info))->rows() as $row) {
                        yield Normaliser::row($row, $info);
                    }
                })();
                $this->assertSame($t['sha256'], TableHasher::hash($rows, $t['columns'], $t['float_precision']), $table);
            }
        } finally {
            $reader->close();
        }
        $this->assertNotSame('changed after the backup', (string) $pdo->query('SELECT title FROM tasks WHERE id = 1')->fetchColumn());
        if ($engine === 'mysql') {
            $this->assertSame(1, (int) $pdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn());
        }
        $db->closeConnection();
    }

    /** The plugin's container keys over $db, as Plugin::initialize() registers them, minus routes and hooks. */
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
                return [];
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
