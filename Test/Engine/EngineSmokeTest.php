<?php
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use PHPUnit\Framework\TestCase;

/**
 * @group engines
 */
class EngineSmokeTest extends TestCase
{
    public static function tearDownAfterClass(): void
    {
        EngineFixture::dropAll();
    }

    public function testFreshKanboardSchemaHasUsersTable(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $pdo = EngineFixture::fresh(EngineFixture::engine());

        $this->assertSame([['username' => 'admin']], $pdo->query("SELECT username FROM users WHERE username = 'admin'")->fetchAll(PDO::FETCH_ASSOC));
        $this->assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
    }

    public function testSeedProfilesLoad(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        foreach (['basic' => 3, 'edge' => 6] as $profile => $tasks) {
            $pdo = EngineFixture::fresh(EngineFixture::engine());
            EngineFixture::seed($pdo, $profile);
            $this->assertSame($tasks, (int) $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn(), $profile);
            $this->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), $profile);
        }
        $this->assertSame('Emoji 🛟 and ü, ß, 漢字', $pdo->query('SELECT title FROM tasks WHERE id = 2147483000')->fetchColumn());
        $this->assertSame(9007199254740000, (int) $pdo->query('SELECT date_due FROM tasks WHERE id = 2147483000')->fetchColumn());
        // A row inserted without an id lands after the seeded ones on every engine (Postgres: the sequence moved).
        $pdo->exec("INSERT INTO tags (name, project_id, color_id) VALUES ('after-seed', 1, '')");
        $this->assertSame(3, (int) $pdo->query("SELECT id FROM tags WHERE name = 'after-seed'")->fetchColumn());
    }

    public function testLocalInfileRefused(): void
    {
        EngineFixture::skipUnlessEngine($this, 'mysql');
        // The default is already off in pdo_mysql, so the option itself is asserted too: Lifeboat's connections
        // (Connection::options(), which open() and fresh() use) state it rather than inherit it, with exceptions on.
        $options = Connection::options('mysql');
        $this->assertFalse($options[PDO::MYSQL_ATTR_LOCAL_INFILE] ?? null);
        $this->assertSame(PDO::ERRMODE_EXCEPTION, $options[PDO::ATTR_ERRMODE] ?? null);

        $pdo = EngineFixture::fresh('mysql');
        $pdo->exec('CREATE TABLE lb_infile_probe (line TEXT)');
        try {
            $pdo->exec("LOAD DATA LOCAL INFILE '/etc/hostname' INTO TABLE lb_infile_probe");
            $this->fail('LOAD DATA LOCAL INFILE was accepted');
        } catch (PDOException $e) {
            // The client refusing the server's file request (mysqlnd 2068), or the server refusing LOCAL (1148);
            // any other error (a typo, a missing table) would not prove the option.
            $this->assertContains((int) ($e->errorInfo[1] ?? 0), [2068, 1148], $e->getMessage());
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM lb_infile_probe')->fetchColumn());
        }
    }

    // Lifeboat's own version_1 for this engine, run twice on a Kanboard database: the second run changes nothing.
    public function testLifeboatSchemaRunsTwice(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        require_once __DIR__.'/../../Schema/'.['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'][$engine].'.php';
        $pdo = EngineFixture::fresh($engine);

        \Kanboard\Plugin\Lifeboat\Schema\version_1($pdo);
        \Kanboard\Plugin\Lifeboat\Schema\version_1($pdo);

        $archive = fn (string $n) => $pdo->prepare('INSERT INTO lifeboat_archives (archive_id, filename, size, sha256, created_at, kind, key_kind, includes_files, kanboard_version, engine)
            VALUES (?, ?, 5000000000, ?, 1795000000, ?, ?, 1, ?, ?)')->execute([str_repeat($n, 32), "f$n.zip.lbx", str_repeat('e', 64), 'manual', 'instance', '1.2.47', $engine]);
        $archive('a');
        $archive('b');
        $ids = $pdo->query('SELECT id FROM lifeboat_archives ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $pdo->exec('DELETE FROM lifeboat_archives WHERE id = '.(int) $ids[1]);
        $archive('c');
        $this->assertGreaterThan((int) $ids[1], (int) $pdo->query("SELECT id FROM lifeboat_archives WHERE filename = 'fc.zip.lbx'")->fetchColumn(), 'id reused');
        $this->assertSame(5000000000, (int) $pdo->query("SELECT size FROM lifeboat_archives WHERE filename = 'fa.zip.lbx'")->fetchColumn());

        $pdo->exec("INSERT INTO lifeboat_lease (id, operation, holder_user_id, started_at, unlock_hash) VALUES (1, 'restore', 1, 1, 'x')");
        try {
            $pdo->exec("INSERT INTO lifeboat_lease (id, operation, holder_user_id, started_at, unlock_hash) VALUES (2, 'restore', 1, 1, 'x')");
            $this->fail('a second lease row was accepted');
        } catch (PDOException) {
            $this->addToAssertionCount(1);
        }

        $indexes = match ($engine) {
            'sqlite' => "SELECT name FROM sqlite_master WHERE type = 'index' AND name LIKE 'lifeboat\\_%\\_idx' ESCAPE '\\'",
            'mysql' => "SELECT DISTINCT index_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name LIKE 'lifeboat\\_%\\_idx'",
            'postgres' => "SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND indexname LIKE 'lifeboat\\_%\\_idx'",
        };
        $found = $pdo->query($indexes)->fetchAll(PDO::FETCH_COLUMN);
        sort($found);
        $this->assertSame(['lifeboat_archives_created_at_idx', 'lifeboat_log_created_at_idx'], $found);
    }

    public function testPostgresReadsFloatsAtFullPrecision(): void
    {
        // Task 17 re-review: before Postgres 12 a real reads back with 6 digits unless extra_float_digits is 3,
        // which every Lifeboat connection sets. Postgres 17 already sends the shortest exact text; the setting is
        // asserted so an older server reads the same.
        EngineFixture::skipUnlessEngine($this, 'postgres');
        $pdo = EngineFixture::blank('postgres');

        $this->assertSame('3', $pdo->query('SHOW extra_float_digits')->fetchColumn());
        $pdo->exec('CREATE TABLE lb_float_probe (r real)');
        $pdo->exec('INSERT INTO lb_float_probe VALUES (0.123456789)');
        $this->assertSame('0.12345679', \Kanboard\Plugin\Lifeboat\Core\Data\Normaliser::float($pdo->query('SELECT r FROM lb_float_probe')->fetchColumn(), 'single'));
    }

    /**
     * Review I1 (Task 18): backups, the move's snapshot and the restore's copy and verify read through Kanboard's own
     * PicoDb connection, which never sets extra_float_digits. `SET extra_float_digits = 0` on Postgres 17 gives the
     * output a server before 12 sends by default (a real at 6 digits): the snapshot must still read every digit.
     */
    public function testSnapshotReadsFullPrecisionOnAConnectionLifeboatDidNotOpen(): void
    {
        EngineFixture::skipUnlessEngine($this, 'postgres');
        $pdo = EngineFixture::fresh('postgres');
        $pdo->exec("INSERT INTO currencies (currency, rate) VALUES ('XTS', 0.123456789)");
        $pdo->exec('SET extra_float_digits = 0');
        $this->assertSame('0.123457', (string) $pdo->query("SELECT rate FROM currencies WHERE currency = 'XTS'")->fetchColumn(), 'pre-12 output reproduced');
        $dir = sys_get_temp_dir().'/lifeboat-float-'.bin2hex(random_bytes(6));
        $snapshot = new \Kanboard\Plugin\Lifeboat\Core\Export\Snapshot();
        try {
            $read = $snapshot->begin($pdo, new \Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles($dir.'/tmp'));
            $this->assertSame('0.12345679', \Kanboard\Plugin\Lifeboat\Core\Data\Normaliser::float($read->query("SELECT rate FROM currencies WHERE currency = 'XTS'")->fetchColumn(), 'single'));
        } finally {
            $snapshot->end();
            \Kanboard\Plugin\Lifeboat\Test\Engine\RestoreFixture::rmTree($dir);
        }
        $this->assertSame('0', $pdo->query('SHOW extra_float_digits')->fetchColumn(), "Kanboard's session setting is left as it was");
    }

    /** Review I1: the restore's copy and its verify, on Kanboard's connection, read the target at full precision. */
    public function testCopyAndVerifyReadFullPrecisionOnAConnectionLifeboatDidNotOpen(): void
    {
        EngineFixture::skipUnlessEngine($this, 'postgres');
        $pdo = EngineFixture::fresh('postgres');
        $pdo->exec('SET extra_float_digits = 0');
        $m = new \Kanboard\Plugin\Lifeboat\Core\Archive\Manifest(str_repeat('a', 32), 0, '1.2.47', 'postgres', [], [
            ['name' => 'currencies', 'rows' => 1, 'sha256' => str_repeat('0', 64), 'columns' => ['currency', 'rate'], 'float_precision' => ['rate' => 'single']],
        ], [], false);
        $plan = \Kanboard\Plugin\Lifeboat\Core\Copy\CopyPlan::forTarget(new \Kanboard\Plugin\Lifeboat\Core\Db\Introspector($pdo), $m, []);
        $rowsFor = fn (string $t) => [['currency' => 'XTS', 'rate' => '0.12345679']];
        $seen = null;

        (new \Kanboard\Plugin\Lifeboat\Core\Copy\RowCopier($pdo))->replace($plan, $rowsFor, function () use ($pdo, $plan, $m, $rowsFor, &$seen): void {
            $seen = (string) $pdo->query("SELECT rate FROM currencies WHERE currency = 'XTS'")->fetchColumn();
            (new \Kanboard\Plugin\Lifeboat\Core\Copy\Verifier())->verify($pdo, $plan, $m, $rowsFor);
        });

        $this->assertSame('0.12345679', \Kanboard\Plugin\Lifeboat\Core\Data\Normaliser::float($seen, 'single'));
        $this->assertSame('0', $pdo->query('SHOW extra_float_digits')->fetchColumn(), "Kanboard's session setting is left as it was");
    }
}
