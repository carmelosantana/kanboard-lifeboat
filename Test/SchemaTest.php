<?php
use PHPUnit\Framework\TestCase;

// The three dialects share one namespace, so loading two of them in one process would redeclare version_1().
// Each is loaded instead from a copy under its own namespace alias. That also keeps these tests clear of a
// Kanboard plugin loader that may have required the real file for the suite's own DB_DRIVER.
class SchemaTest extends TestCase
{
    private const TABLES = ['lifeboat_archives', 'lifeboat_log', 'lifeboat_settings', 'lifeboat_lease'];

    // One row per table, every column set.
    private const ROWS = [
        'lifeboat_archives' => [
            'archive_id' => '0123456789abcdef0123456789abcdef',
            'filename' => 'lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx',
            'size' => 5000000000,
            'sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'created_at' => 1795000000,
            'kind' => 'manual',
            'key_kind' => 'instance',
            'includes_files' => 1,
            'kanboard_version' => '1.2.47',
            'engine' => 'sqlite',
            'created_by' => null,
        ],
        'lifeboat_log' => ['created_at' => 1795000000, 'user_id' => 1, 'action' => 'backup', 'outcome' => 'ok', 'detail' => '{"archive":1}'],
        'lifeboat_settings' => ['name' => 'schedule', 'value' => 'daily'],
        'lifeboat_lease' => ['id' => 1, 'operation' => 'restore', 'holder_user_id' => 1, 'started_at' => 1795000000, 'unlock_hash' => '$2y$10$abcdefghijklmnopqrstuv'],
    ];

    /** Loads Schema/<Dialect>.php under its own namespace and answers that namespace. */
    private static function loadDialect(string $dialect): string
    {
        $alias = 'LifeboatSchemaAlias\\'.$dialect;
        if (!function_exists($alias.'\\version_1')) {
            $src = file_get_contents(__DIR__."/../Schema/$dialect.php");
            $count = 0;
            $src = preg_replace('/^namespace Kanboard\\\\Plugin\\\\Lifeboat\\\\Schema;$/m', 'namespace '.$alias.';', $src, -1, $count);
            self::assertSame(1, $count, "$dialect declares namespace Kanboard\\Plugin\\Lifeboat\\Schema");
            $file = tempnam(sys_get_temp_dir(), 'lifeboat-schema-');
            file_put_contents($file, $src);
            require $file;
            unlink($file);
        }
        return $alias;
    }

    private function sqlite(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $ns = self::loadDialect('Sqlite');
        ($ns.'\\version_1')($pdo);
        return $pdo;
    }

    public function testCreatesTables(): void
    {
        $pdo = $this->sqlite();
        foreach (self::ROWS as $table => $row) {
            $cols = array_keys($row);
            $pdo->prepare('INSERT INTO '.$table.' ('.implode(', ', $cols).') VALUES ('.implode(', ', array_fill(0, count($cols), '?')).')')
                ->execute(array_values($row));
            $read = $pdo->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
            $this->assertCount(1, $read, $table);
            foreach ($row as $col => $value) {
                $this->assertEquals($value, $read[0][$col], "$table.$col");
            }
        }
        $this->assertEquals(1, $pdo->query('SELECT id FROM lifeboat_archives')->fetchColumn(), 'archives.id is assigned');
        $this->assertEquals(1, $pdo->query('SELECT id FROM lifeboat_log')->fetchColumn(), 'log.id is assigned');
    }

    public function testArchiveIdAndFilenameAreUnique(): void
    {
        $pdo = $this->sqlite();
        $row = self::ROWS['lifeboat_archives'];
        $insert = fn (array $r) => $pdo->prepare('INSERT INTO lifeboat_archives ('.implode(', ', array_keys($r)).') VALUES ('.implode(', ', array_fill(0, count($r), '?')).')')->execute(array_values($r));
        $insert($row);
        foreach (['archive_id' => 'ffffffffffffffffffffffffffffffff', 'filename' => 'other.zip.lbx'] as $changed => $value) {
            $dupe = [$changed => $value] + $row;
            try {
                $insert($dupe);
                $this->fail("a second row sharing ".($changed === 'archive_id' ? 'filename' : 'archive_id').' was accepted');
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLeaseIsASingleton(): void
    {
        $pdo = $this->sqlite();
        $this->expectException(PDOException::class);
        $pdo->exec("INSERT INTO lifeboat_lease (id, operation, holder_user_id, started_at, unlock_hash) VALUES (2, 'restore', 1, 1, 'x')");
    }

    public function testVersion1IsRerunnable(): void
    {
        $pdo = $this->sqlite();
        (self::loadDialect('Sqlite').'\\version_1')($pdo);
        $indexes = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name LIKE 'lifeboat_%_idx' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['lifeboat_archives_created_at_idx', 'lifeboat_log_created_at_idx'], $indexes);
    }

    // A deleted newest archive's id must never come back: logs and offsite copies name archives by id.
    public function testIdsAreNotReusedAfterDeletingTheNewestRow(): void
    {
        $pdo = $this->sqlite();
        foreach (['lifeboat_archives', 'lifeboat_log'] as $table) {
            $row = self::ROWS[$table];
            $insert = function (int $n) use ($pdo, $table, $row): int {
                if ($table === 'lifeboat_archives') {
                    $row['archive_id'] = str_pad((string) $n, 32, '0', STR_PAD_LEFT);
                    $row['filename'] = "f$n.zip.lbx";
                }
                $pdo->prepare('INSERT INTO '.$table.' ('.implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')')
                    ->execute(array_values($row));
                return (int) $pdo->lastInsertId();
            };
            $insert(1);
            $second = $insert(2);
            $pdo->exec("DELETE FROM $table WHERE id = $second");
            $this->assertGreaterThan($second, $insert(3), "$table.id reused");
        }
    }

    // MySQL and Postgres DDL runs on real engines in Test/Engine; here, every index is idempotent like the tables.
    public function testIndexesAreIdempotentInEveryDialect(): void
    {
        foreach (['Sqlite', 'Postgres'] as $dialect) {
            $src = file_get_contents(__DIR__."/../Schema/$dialect.php");
            $this->assertSame(2, preg_match_all('/CREATE INDEX IF NOT EXISTS lifeboat_\w+_created_at_idx /', $src), $dialect);
            $this->assertSame(0, preg_match('/CREATE INDEX (?!IF NOT EXISTS)/', $src), "$dialect has a bare CREATE INDEX");
        }
        $src = file_get_contents(__DIR__.'/../Schema/Mysql.php');
        $this->assertStringNotContainsString('CREATE INDEX', $src, 'MySQL has no IF NOT EXISTS for indexes; declare them inline');
        foreach (['lifeboat_archives', 'lifeboat_log'] as $table) {
            $this->assertStringContainsString("INDEX {$table}_created_at_idx (created_at)", $src, $table);
        }
    }

    public function testAllThreeDialectsDeclareVersion1(): void
    {
        foreach (['Sqlite', 'Mysql', 'Postgres'] as $dialect) {
            $ns = self::loadDialect($dialect);
            $this->assertSame(1, constant($ns.'\\VERSION'), $dialect);
            $this->assertTrue(function_exists($ns.'\\version_1'), "$dialect version_1");
            $src = file_get_contents(__DIR__."/../Schema/$dialect.php");
            foreach (self::TABLES as $table) {
                $this->assertStringContainsString("CREATE TABLE IF NOT EXISTS $table (", $src, "$dialect $table");
            }
            foreach (self::ROWS as $table => $row) {
                foreach (array_keys($row) as $col) {
                    $this->assertMatchesRegularExpression('/^\s+'.$col.' /m', $src, "$dialect $table.$col");
                }
            }
        }
    }
}
