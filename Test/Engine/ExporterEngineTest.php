<?php
use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveReader;
use Kanboard\Plugin\Lifeboat\Core\Archive\EntryPolicy;
use Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles;
use Kanboard\Plugin\Lifeboat\Core\Crypto\ArchiveCipher;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Header;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\Export\Exporter;
use Kanboard\Plugin\Lifeboat\Core\Export\ExportRequest;
use Kanboard\Plugin\Lifeboat\Core\Export\Snapshot;
use Kanboard\Plugin\Lifeboat\Core\Policy;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use PHPUnit\Framework\TestCase;

/**
 * The snapshot holds on every engine while a second connection writes, and an export decrypts and reads back
 * with the source's own per-table hashes.
 *
 * @group engines
 */
class ExporterEngineTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lifeboat-export-engine-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/tmp', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (['tmp', ''] as $sub) {
            foreach (glob($this->dir.'/'.$sub.'/*') ?: [] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
        }
        @rmdir($this->dir.'/tmp');
        @rmdir($this->dir);
    }

    public static function tearDownAfterClass(): void
    {
        EngineFixture::dropAll();
    }

    private static function taskCount(PDO $pdo): int
    {
        return (int) $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
    }

    public function testSnapshotIgnoresConcurrentInsert(): void
    {
        // Kills: START TRANSACTION (MySQL) or BEGIN (Postgres) dropped; Postgres snapshot taken lazily at the
        // first read instead of in begin(); SQLite reading the live file instead of the VACUUM INTO copy.
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $pdo = EngineFixture::fresh($engine);
        EngineFixture::seed($pdo, 'basic');
        $writer = Connection::open(EngineFixture::settings($engine, $pdo));
        $before = self::taskCount($pdo);

        $snapshot = new Snapshot();
        $read = $snapshot->begin($pdo, new TempFiles($this->dir.'/tmp'));
        try {
            $writer->prepare('INSERT INTO tasks (id, title, description, date_creation, date_modification, date_moved, color_id, project_id, column_id,
                swimlane_id, owner_id, creator_id, position, is_active, score, time_estimated, time_spent) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([99, 'Concurrent', '', 1795000000, 1795000000, 1795000000, 'yellow', 1, 1, 1, 0, 2, 9, 1, 0, 0, 0]);
            $this->assertSame($before + 1, self::taskCount($writer));

            $this->assertSame($before, self::taskCount($read));
            $info = (new Introspector($read))->table('tasks');
            $this->assertCount($before, iterator_to_array((new RowReader($read, $info))->rows(), false));
        } finally {
            $snapshot->end();
        }
        unset($read);
        $this->assertSame([], array_values(array_diff(scandir($this->dir.'/tmp'), ['.', '..'])));
        if ($engine !== 'sqlite') {
            $this->assertFalse($pdo->inTransaction(), 'end() rolls the read transaction back');
            $this->assertSame($before + 1, self::taskCount($pdo));
        }
    }

    public function testEndSurvivesADeadConnection(): void
    {
        // Kills: ROLLBACK's PDOException escaping end(), where (in a finally) it would replace the exception
        // that is really wrong; end() not marking the snapshot ended.
        EngineFixture::skipUnlessEngine($this, 'mysql', 'postgres');
        $engine = EngineFixture::engine();
        $pdo = EngineFixture::fresh($engine);
        $killer = Connection::open(EngineFixture::settings($engine, $pdo));
        $id = (int) $pdo->query($engine === 'mysql' ? 'SELECT CONNECTION_ID()' : 'SELECT pg_backend_pid()')->fetchColumn();

        $snapshot = new Snapshot();
        $snapshot->begin($pdo, new TempFiles($this->dir.'/tmp'));
        $killer->exec($engine === 'mysql' ? "KILL $id" : "SELECT pg_terminate_backend($id)");
        usleep(200000);

        $snapshot->end();
        $snapshot->end();
        // Ended, so it can begin again (on a live connection) instead of refusing "already begun".
        $snapshot->begin($killer, new TempFiles($this->dir.'/tmp'));
        $this->assertTrue($killer->inTransaction());
        $snapshot->end();
        $this->assertFalse($killer->inTransaction());
    }

    public function testExportRoundTripsWithSourceHashes(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $pdo = EngineFixture::fresh($engine);
        EngineFixture::seed($pdo, 'edge');
        $raw = random_bytes(32);

        $result = (new Exporter($pdo, new TempFiles($this->dir.'/tmp')))->export(new ExportRequest(
            kanboardVersion: '1.2.47',
            plugins: [],
            filesDir: null,
            outPath: $this->dir.'/a.lbx',
            key: Key::instance($raw),
        ));
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame([], array_values(array_diff(scandir($this->dir.'/tmp'), ['.', '..'])));

        $header = null;
        ArchiveCipher::decrypt($result->path, $this->dir.'/plain.zip', function (Header $h) use (&$header, $raw): Key {
            $header = $h;
            return Key::instance($raw);
        });
        $reader = ArchiveReader::open($this->dir.'/plain.zip', new EntryPolicy());
        $manifest = $reader->manifest();
        $this->assertSame($result->archiveId, bin2hex($header->archiveId));
        $this->assertSame($result->archiveId, $manifest->archiveId);
        $this->assertSame($engine, $manifest->sourceEngine);

        $introspector = new Introspector($pdo);
        $expected = array_values(array_diff($introspector->tables(), Policy::NEVER_COPIED));
        $this->assertEqualsCanonicalizing($expected, array_column($manifest->tables, 'name'));
        foreach ($manifest->tables as $t) {
            $info = $introspector->table($t['name']);
            $this->assertSame(TableHasher::hash(self::normalised($pdo, $info), $t['columns'], $t['float_precision']), $t['sha256'], $t['name']);
            $this->assertCount($t['rows'], iterator_to_array($reader->rows($t['name']), false));
        }
        $reader->close();
    }

    private static function normalised(PDO $pdo, TableInfo $info): Generator
    {
        foreach ((new RowReader($pdo, $info))->rows() as $row) {
            yield Normaliser::row($row, $info);
        }
    }
}
