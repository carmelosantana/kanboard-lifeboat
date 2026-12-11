<?php
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use PHPUnit\Framework\TestCase;

/**
 * Introspection on SQLite, on the host: Kanboard's own schema (built by its migrations) and small crafted ones.
 */
class IntrospectorTest extends TestCase
{
    public static function tearDownAfterClass(): void
    {
        EngineFixture::dropAll();
    }

    private static function memory(string ...$ddl): PDO
    {
        $pdo = Connection::open(['driver' => 'sqlite', 'filename' => ':memory:']);
        foreach ($ddl as $sql) {
            $pdo->exec($sql);
        }

        return $pdo;
    }

    public function testKanboardInsertOrderPutsUsersBeforeTasks(): void
    {
        $introspector = new Introspector(EngineFixture::fresh('sqlite'));
        $order = $introspector->insertOrder($introspector->tables());

        $this->assertSame($introspector->tables(), array_values(array_intersect($introspector->tables(), $order)));
        $this->assertCount(count($introspector->tables()), $order);
        $this->assertLessThan(array_search('tasks', $order, true), array_search('users', $order, true));
        $this->assertLessThan(array_search('columns', $order, true), array_search('projects', $order, true));
    }

    public function testSqliteIntegerAffinityMarksIntColumns(): void
    {
        // SQLite's rule: a declared type containing INT has INTEGER affinity, whatever else it says. BOOLEAN
        // (NUMERIC affinity) holds 0/1 and is written as an int, like a Postgres boolean.
        $introspector = new Introspector(self::memory(
            'CREATE TABLE t (a UNSIGNED BIG INT, b BIG INT, c MEDIUM INT, d INT8, e INTEGER, f TINYINT, g BOOLEAN, h TEXT, i REAL, j VARCHAR(5), k NUMERIC)',
        ));
        $columns = $introspector->table('t')->columns;

        $this->assertSame(
            ['a' => true, 'b' => true, 'c' => true, 'd' => true, 'e' => true, 'f' => true, 'g' => true, 'h' => false, 'i' => false, 'j' => false, 'k' => false],
            array_map(fn (array $c) => $c['int'], $columns),
        );
    }

    public function testIntPrimaryKeyFollowsTheSameRule(): void
    {
        $introspector = new Introspector(self::memory('CREATE TABLE t (id UNSIGNED BIG INT PRIMARY KEY)', 'CREATE TABLE u (id TEXT PRIMARY KEY)'));

        $this->assertTrue($introspector->table('t')->intPrimaryKey);
        $this->assertFalse($introspector->table('u')->intPrimaryKey);
    }

    public function testCycleThrows(): void
    {
        $introspector = new Introspector(self::memory(
            'CREATE TABLE a (id INTEGER PRIMARY KEY, b_id INTEGER REFERENCES b(id))',
            'CREATE TABLE b (id INTEGER PRIMARY KEY, a_id INTEGER REFERENCES a(id))',
            'CREATE TABLE c (id INTEGER PRIMARY KEY, a_id INTEGER REFERENCES a(id))',
            'CREATE TABLE d (id INTEGER PRIMARY KEY)',
        ));
        try {
            $introspector->insertOrder($introspector->tables());
            $this->fail('a foreign-key cycle was ordered');
        } catch (LifeboatException $e) {
            $this->assertSame('fk_cycle', $e->code());
            // Only the tables on the cycle, not those that merely depend on it.
            $this->assertSame(['tables' => ['a', 'b']], $e->context());
        }
    }

    public function testSelfReferenceIsIgnoredAndOutsideTablesToo(): void
    {
        $introspector = new Introspector(self::memory(
            'CREATE TABLE child (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parent(id), up INTEGER REFERENCES child(id))',
            'CREATE TABLE parent (id INTEGER PRIMARY KEY, other INTEGER REFERENCES elsewhere(id))',
        ));
        $this->assertSame(['parent', 'child'], $introspector->insertOrder(['child', 'parent']));
        $this->assertSame(['child'], $introspector->insertOrder(['child']));
    }

    public function testTablesAreSortedBaseTablesWithoutSqliteInternals(): void
    {
        $introspector = new Introspector(self::memory(
            'CREATE TABLE zeta (id INTEGER PRIMARY KEY AUTOINCREMENT)',
            'CREATE TABLE alpha (id INTEGER)',
            'CREATE VIEW beta AS SELECT id FROM alpha',
            'INSERT INTO zeta DEFAULT VALUES',
        ));
        $this->assertSame(['alpha', 'zeta'], $introspector->tables());
        $this->assertFalse($introspector->isEmpty());
        $this->assertTrue((new Introspector(self::memory()))->isEmpty());
    }

    public function testVirtualTablesAndTheirShadowTablesAreNotBaseTables(): void
    {
        // A full-text index: sqlite_master lists primer_fts and its five shadow tables as type 'table'. The shadow
        // tables hold binary pages, which no archive can carry as text; the real rows live in docs.
        $pdo = self::memory(
            'CREATE TABLE docs (id INTEGER PRIMARY KEY, body TEXT)',
            'CREATE VIRTUAL TABLE docs_fts USING fts5(body)',
            'CREATE TABLE docs_fts_notes (id INTEGER PRIMARY KEY)',
            'CREATE TABLE plain_data (id INTEGER PRIMARY KEY)',
            "INSERT INTO docs_fts (rowid, body) VALUES (1, 'release checklist')"
        );
        $listed = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('docs_fts_data', $listed);

        // A table that only shares the prefix, and one that only shares a shadow suffix, are still base tables.
        $this->assertSame(['docs', 'docs_fts_notes', 'plain_data'], (new Introspector($pdo))->tables());
    }

    public function testTableInfoOnSqlite(): void
    {
        $introspector = new Introspector(self::memory(
            'CREATE TABLE owners (id INTEGER PRIMARY KEY, code VARCHAR(10) NOT NULL UNIQUE)',
            'CREATE TABLE things (
                id INTEGER PRIMARY KEY,
                owner_code VARCHAR(10) REFERENCES owners(code),
                name VARCHAR(255) NOT NULL,
                body TEXT,
                code CHAR(3),
                ratio REAL,
                hours NUMERIC DEFAULT 0,
                project INTEGER, slot INTEGER,
                UNIQUE (project, slot)
            )',
            'CREATE UNIQUE INDEX things_name_idx ON things (name)',
            'CREATE INDEX things_body_idx ON things (body)',
            'CREATE TABLE pairs (a INTEGER, b INTEGER, PRIMARY KEY (b, a), FOREIGN KEY (a) REFERENCES owners)',
        ));

        $things = $introspector->table('things');
        $this->assertInstanceOf(TableInfo::class, $things);
        $this->assertSame('things', $things->name);
        $this->assertSame(['id', 'owner_code', 'name', 'body', 'code', 'ratio', 'hours', 'project', 'slot'], array_keys($things->columns));
        $this->assertSame(['type' => 'varchar', 'length' => 255, 'nullable' => false, 'float' => null, 'int' => false, 'fixed' => false], $things->columns['name']);
        $this->assertSame(['type' => 'text', 'length' => null, 'nullable' => true, 'float' => null, 'int' => false, 'fixed' => false], $things->columns['body']);
        // SQLite keeps a CHAR(n) value's trailing spaces: they are data there, never padding (ruling R48).
        $this->assertSame(['type' => 'char', 'length' => 3, 'nullable' => true, 'float' => null, 'int' => false, 'fixed' => false], $things->columns['code']);
        $this->assertTrue($things->columns['id']['int']);
        $this->assertFalse($things->columns['ratio']['int']);
        $this->assertSame('double', $things->columns['ratio']['float']);
        $this->assertSame('double', $things->columns['hours']['float']);
        $this->assertNull($things->columns['id']['float']);
        $this->assertSame(['id'], $things->primaryKey);
        $this->assertTrue($things->intPrimaryKey);
        $this->assertNull($things->sequence);
        $this->assertSame([['columns' => ['owner_code'], 'refTable' => 'owners', 'refColumns' => ['code']]], $things->foreignKeys);
        $this->assertSame([['name'], ['project', 'slot']], $things->uniqueColumns);

        $pairs = $introspector->table('pairs');
        $this->assertSame(['b', 'a'], $pairs->primaryKey);
        $this->assertFalse($pairs->intPrimaryKey);
        // REFERENCES owners with no column list means owners' primary key.
        $this->assertSame([['columns' => ['a'], 'refTable' => 'owners', 'refColumns' => ['id']]], $pairs->foreignKeys);
        $this->assertSame([['code']], $introspector->table('owners')->uniqueColumns);
    }

    public function testUnknownTableIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Introspector(self::memory('CREATE TABLE a (id INTEGER)')))->table('b');
    }
}
