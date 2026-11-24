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
    // Kanboard 1.2.47's core tables, minus schema_version (PicoDb's own, MySQL and Postgres only), recorded from the fixture on each engine
    // on 2026-11-24: the three lists were identical (47 tables). fresh() runs core migrations only, so this is
    // "core only": no plugin's tables (Lifeboat's, SchedulerPlugin's) are in it; plugin_schema_versions is core's.
    // A change in Kanboard or in the Introspector fails loudly here.
    private const KANBOARD_1_2_47 = [
        'action_has_params', 'actions', 'column_has_move_restrictions', 'column_has_restrictions', 'columns',
        'comments', 'currencies', 'custom_filters', 'group_has_users', 'groups', 'invites', 'last_logins', 'links',
        'password_reset', 'plugin_schema_versions', 'predefined_task_descriptions', 'project_activities',
        'project_daily_column_stats', 'project_daily_stats', 'project_has_categories', 'project_has_files',
        'project_has_groups', 'project_has_metadata', 'project_has_notification_types', 'project_has_roles',
        'project_has_users', 'project_role_has_restrictions', 'projects', 'remember_me', 'sessions', 'settings',
        'subtask_time_tracking', 'subtasks', 'swimlanes', 'tags', 'task_has_external_links', 'task_has_files',
        'task_has_links', 'task_has_metadata', 'task_has_tags', 'tasks', 'transitions', 'user_has_metadata',
        'user_has_notification_types', 'user_has_notifications', 'user_has_unread_notifications', 'users',
    ];

    private const TABLES = [
        'sqlite' => self::KANBOARD_1_2_47,
        'mysql' => self::KANBOARD_1_2_47,
        'postgres' => self::KANBOARD_1_2_47,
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
