<?php
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use PHPUnit\Framework\TestCase;

/**
 * Introspection on each engine, against Kanboard's core schema as its own migrations build it there.
 *
 * @group engines
 */
class IntrospectorEngineTest extends TestCase
{
    private const TABLES = [
        'sqlite' => EngineFixture::KANBOARD_1_2_47_TABLES,
        'mysql' => EngineFixture::KANBOARD_1_2_47_TABLES,
        'postgres' => EngineFixture::KANBOARD_1_2_47_TABLES,
    ];

    public static function tearDownAfterClass(): void
    {
        EngineFixture::dropAll();
    }

    public function testSameTableSetOnAllEngines(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $tables = (new Introspector(EngineFixture::fresh($engine)))->tables();

        $this->assertSame(self::TABLES[$engine], array_values(array_diff($tables, ['schema_version'])));
        // PicoDb keeps the schema version in a schema_version table on MySQL and Postgres, in PRAGMA user_version
        // on SQLite.
        $engine === 'sqlite' ? $this->assertNotContains('schema_version', $tables) : $this->assertContains('schema_version', $tables);
    }

    public function testMysqlFloatColumnsAreSingle(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $tasks = (new Introspector(EngineFixture::fresh($engine)))->table('tasks');

        $this->assertSame($engine === 'mysql' ? 'single' : 'double', $tasks->columns['time_spent']['float']);
        $this->assertNull($tasks->columns['title']['float']);
    }

    public function testMysqlDoubleColumnsAreDouble(): void
    {
        // Task 19 review: ValueChecks refuses an infinity or NaN into a MySQL DOUBLE only when the Introspector
        // tags the column `double` on a real server. Kanboard's own schema has no DOUBLE, so a table of each spelling.
        EngineFixture::skipUnlessEngine($this, 'mysql');
        $pdo = EngineFixture::fresh('mysql');
        $pdo->exec('CREATE TABLE lb_floats (id INT PRIMARY KEY, d DOUBLE, dp DOUBLE PRECISION, r REAL, f FLOAT, f53 FLOAT(53), f24 FLOAT(24), n DECIMAL(10,2))');

        $columns = (new Introspector($pdo))->table('lb_floats')->columns;

        $this->assertSame(['double', 'double', 'double', 'single', 'double', 'single', null], array_map(fn (string $c) => $columns[$c]['float'], ['d', 'dp', 'r', 'f', 'f53', 'f24', 'n']));
    }

    public function testFixedCharOnMysqlAndPostgresOnly(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $currencies = (new Introspector(EngineFixture::fresh($engine)))->table('currencies');

        // currencies.currency is CHAR(3) on MySQL and Postgres, TEXT on SQLite.
        $this->assertSame($engine !== 'sqlite', $currencies->columns['currency']['fixed']);
        $this->assertFalse($currencies->columns['rate']['fixed']);
    }

    public function testIntColumnsOnEveryEngine(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $pdo = EngineFixture::fresh($engine);
        $introspector = new Introspector($pdo);
        $projects = $introspector->table('projects');

        // projects.is_active is BOOLEAN on Postgres, TINYINT on MySQL, INTEGER on SQLite: an int everywhere.
        $this->assertTrue($projects->columns['is_active']['int']);
        $this->assertTrue($projects->columns['id']['int']);
        $this->assertFalse($projects->columns['name']['int']);
        $this->assertFalse($introspector->table('tasks')->columns['time_spent']['int']);
        if ($engine === 'postgres') {
            // interval and point contain "int" but hold no integer.
            $pdo->exec('CREATE TABLE lb_int_probe (id BIGINT PRIMARY KEY, span INTERVAL, spot POINT, flag BOOLEAN)');
            $probe = $introspector->table('lb_int_probe');
            $this->assertSame(['id' => true, 'span' => false, 'spot' => false, 'flag' => true], array_map(fn (array $c) => $c['int'], $probe->columns));
            $this->assertTrue($probe->intPrimaryKey);
        } elseif ($engine === 'mysql') {
            $pdo->exec('CREATE TABLE lb_int_probe (id BIGINT UNSIGNED PRIMARY KEY, spot POINT, n MEDIUMINT, flag BOOLEAN) ENGINE=InnoDB');
            $probe = $introspector->table('lb_int_probe');
            $this->assertSame(['id' => true, 'spot' => false, 'n' => true, 'flag' => true], array_map(fn (array $c) => $c['int'], $probe->columns));
        }
    }

    public function testKanboardTasksTable(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $introspector = new Introspector(EngineFixture::fresh($engine));
        $tasks = $introspector->table('tasks');

        $this->assertSame(['id'], $tasks->primaryKey);
        $this->assertTrue($tasks->intPrimaryKey);
        $this->assertSame($engine === 'postgres' ? 'public.tasks_id_seq' : null, $tasks->sequence);
        $this->assertContains(['columns' => ['project_id'], 'refTable' => 'projects', 'refColumns' => ['id']], $tasks->foreignKeys);
        $this->assertFalse($tasks->columns['title']['nullable']);
        $this->assertContains(['username'], $introspector->table('users')->uniqueColumns);

        $order = $introspector->insertOrder($introspector->tables());
        $this->assertLessThan(array_search('tasks', $order, true), array_search('users', $order, true));
        $this->assertLessThan(array_search('columns', $order, true), array_search('projects', $order, true));
        $this->assertFalse($introspector->isEmpty());
    }

    // A foreign key to a table of the same name in another database (MySQL) or schema (Postgres) is not one of
    // this database's references.
    public function testForeignKeysOutsideTheDatabaseAreIgnored(): void
    {
        EngineFixture::skipUnlessEngine($this, 'mysql', 'postgres');
        $engine = EngineFixture::engine();
        $pdo = EngineFixture::fresh($engine);
        if ($engine === 'mysql') {
            $other = (string) EngineFixture::fresh('mysql')->query('SELECT DATABASE()')->fetchColumn();
            $pdo->exec("CREATE TABLE lb_xref (id INT PRIMARY KEY, user_id INT, FOREIGN KEY (user_id) REFERENCES `$other`.users(id)) ENGINE=InnoDB");
        } else {
            $pdo->exec('CREATE SCHEMA lb_other');
            $pdo->exec('CREATE TABLE lb_other.users (id INTEGER PRIMARY KEY)');
            $pdo->exec('CREATE TABLE lb_xref (id INTEGER PRIMARY KEY, user_id INTEGER REFERENCES lb_other.users(id))');
        }

        $this->assertSame([], (new Introspector($pdo))->table('lb_xref')->foreignKeys);
    }

    public function testConnectionAppliesLifeboatRules(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $pdo = Connection::open(EngineFixture::settings($engine, EngineFixture::fresh($engine)));

        $this->assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
        $this->assertSame($engine, Connection::driver($pdo));
        $this->assertTrue((new Introspector($pdo))->table('users')->intPrimaryKey);
        if ($engine !== 'mysql') {
            return;
        }
        $this->assertContains('STRICT_ALL_TABLES', explode(',', (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn()));
        $this->assertSame('utf8mb4', $pdo->query('SELECT @@character_set_client')->fetchColumn());
        $pdo->exec('CREATE TABLE lb_infile_probe (line TEXT)');
        try {
            $pdo->exec("LOAD DATA LOCAL INFILE '/etc/hostname' INTO TABLE lb_infile_probe");
            $this->fail('LOAD DATA LOCAL INFILE was accepted');
        } catch (PDOException $e) {
            $this->assertContains((int) ($e->errorInfo[1] ?? 0), [2068, 1148], $e->getMessage());
        }
    }
}
