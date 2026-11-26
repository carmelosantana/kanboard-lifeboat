<?php
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Schema\TargetSchemaBuilder;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use PHPUnit\Framework\TestCase;
use Pimple\Container;
use PicoDb\Database;

/**
 * The move target's schema, built in this process by the target engine's own migrations under
 * Lifeboat\TargetSchema\<Engine>, while Kanboard's \Schema for the source engine is already loaded.
 *
 * @group engines
 */
class TargetSchemaEngineTest extends TestCase
{
    private const DIALECTS = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'];

    // What Lifeboat and SchedulerPlugin (the plugins mounted in the engine container) add to Kanboard's core tables.
    private const PLUGIN_TABLES = ['lifeboat_archives', 'lifeboat_lease', 'lifeboat_log', 'lifeboat_settings', 'scheduler_moves', 'scheduler_runs'];

    private string $cache;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir().'/lb-tse-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cache.'/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->cache.'/*') ?: [] as $dir) {
            rmdir($dir);
        }
        @rmdir($this->cache);
    }

    public static function tearDownAfterClass(): void
    {
        EngineFixture::dropAll();
    }

    private static function kanboardRoot(): string
    {
        return dirname((new ReflectionClass(Role::class))->getFileName(), 4);
    }

    /** @return list<array{name: string, dir: string}> */
    private static function plugins(): array
    {
        $lifeboat = dirname(__DIR__, 2);

        return [['name' => 'Lifeboat', 'dir' => $lifeboat], ['name' => 'SchedulerPlugin', 'dir' => dirname($lifeboat).'/SchedulerPlugin']];
    }

    private function build(PDO $target, string $engine): void
    {
        (new TargetSchemaBuilder(self::kanboardRoot(), $this->cache))->build($target, $engine, self::plugins());
    }

    /** The table set Kanboard plus the two plugins give on $engine (schema_version is PicoDb's, not on SQLite). */
    private static function expectedTables(string $engine): array
    {
        $tables = array_merge(EngineFixture::KANBOARD_1_2_47_TABLES, self::PLUGIN_TABLES, $engine === 'sqlite' ? [] : ['schema_version']);
        sort($tables);

        return $tables;
    }

    /** The core schema version and every plugin_schema_versions row, as the database records them. */
    private static function versions(PDO $pdo, string $engine): array
    {
        $core = $engine === 'sqlite'
            ? $pdo->query('PRAGMA user_version')->fetchColumn()
            : $pdo->query('SELECT version FROM schema_version')->fetchAll(PDO::FETCH_COLUMN);
        $plugins = $pdo->query('SELECT plugin, version FROM plugin_schema_versions ORDER BY plugin')->fetchAll(PDO::FETCH_ASSOC);

        return ['core' => is_array($core) ? array_map('intval', $core) : [(int) $core],
            'plugins' => array_map(fn (array $r) => ['plugin' => $r['plugin'], 'version' => (int) $r['version']], $plugins)];
    }

    /** VERSION as Kanboard's app/Schema/<Engine>.php declares it. */
    private static function coreVersion(string $engine): int
    {
        preg_match('/^const VERSION = (\d+);$/m', file_get_contents(self::kanboardRoot().'/app/Schema/'.self::DIALECTS[$engine].'.php'), $m);

        return (int) $m[1];
    }

    private function assertBuilt(PDO $target, string $engine): void
    {
        $this->assertSame(self::expectedTables($engine), (new Introspector($target))->tables());
        $this->assertSame([
            'core' => [self::coreVersion($engine)],
            'plugins' => [['plugin' => 'lifeboat', 'version' => 1], ['plugin' => 'schedulerplugin', 'version' => 1]],
        ], self::versions($target, $engine));
    }

    public function testBuildsPostgresSchemaFromSqliteProcess(): void
    {
        EngineFixture::skipUnlessEngine($this, 'sqlite');
        EngineFixture::fresh('sqlite'); // Kanboard's own \Schema (SQLite) is loaded in this process
        $this->assertTrue(function_exists('Schema\\version_1'));

        $target = EngineFixture::blank('postgres');
        $this->build($target, 'postgres');

        $this->assertBuilt($target, 'postgres');
    }

    public function testBuildsMysqlSchemaFromSqliteProcess(): void
    {
        EngineFixture::skipUnlessEngine($this, 'sqlite');
        EngineFixture::fresh('sqlite');
        $this->assertTrue(function_exists('Schema\\version_1'));

        $target = EngineFixture::blank('mysql');
        $this->build($target, 'mysql');

        $this->assertBuilt($target, 'mysql');
    }

    // Kanboard's Migration.php picks its last-insert-id query by the process's driver constant; MySQL's links
    // migration calls it. From a Postgres process the copy must still use MySQL's.
    public function testBuildsMysqlSchemaFromPostgresProcess(): void
    {
        EngineFixture::skipUnlessEngine($this, 'postgres');
        EngineFixture::fresh('postgres');

        $target = EngineFixture::blank('mysql');
        $this->build($target, 'mysql');

        $this->assertBuilt($target, 'mysql');
        $pairs = $target->query('SELECT l.label, o.label AS opposite FROM links l LEFT JOIN links o ON o.id = l.opposite_id ORDER BY l.id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame('is blocked by', $pairs['blocks']);
        $this->assertSame('blocks', $pairs['is blocked by']);
        $this->assertSame('is fixed by', $pairs['fixes']);
    }

    public function testBuildsSqliteSchemaFromMysqlProcess(): void
    {
        EngineFixture::skipUnlessEngine($this, 'mysql');
        EngineFixture::fresh('mysql');

        $target = EngineFixture::blank('sqlite');
        $this->build($target, 'sqlite');

        $this->assertBuilt($target, 'sqlite');
    }

    // R47 on every engine: the real Agents plugin, whose schema loads its backfill models from inside version_2 and
    // version_3, builds on a target of another engine (and its own), with its plugin_schema_versions row.
    public function testBuildsAgentsPluginSchema(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $agents = dirname(__DIR__, 3).'/Agents';
        $this->assertFileExists($agents.'/Schema/Sqlite.php', 'testing/lifeboat/engine-tests.sh mounts Agents');
        $process = EngineFixture::engine();
        EngineFixture::fresh($process);
        foreach (EngineFixture::ENGINES as $engine) {
            $target = EngineFixture::blank($engine);
            (new TargetSchemaBuilder(self::kanboardRoot(), $this->cache))->build($target, $engine, [...self::plugins(), ['name' => 'Agents', 'dir' => $agents]]);

            preg_match('/^const VERSION = (\d+);$/m', file_get_contents($agents.'/Schema/'.self::DIALECTS[$engine].'.php'), $m);
            $this->assertSame((int) $m[1], (int) $target->query("SELECT version FROM plugin_schema_versions WHERE plugin = 'agents'")->fetchColumn(), "$engine from $process");
            $this->assertContains('agents', (new Introspector($target))->tables(), "$engine from $process");
        }
    }

    /**
     * On the process's own engine: the built target records the same core version and plugin_schema_versions rows
     * as a database Kanboard built (core through its migrations, the plugins through its SchemaHandler).
     */
    public function testVersionsMatchKanboardBuiltDatabase(): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $kanboard = EngineFixture::fresh($engine);
        $db = new Database(EngineFixture::picoDbSettings($engine, $kanboard));
        $handler = new SchemaHandler(new Container(['db' => $db]));
        foreach (self::plugins() as $plugin) {
            require_once $plugin['dir'].'/Schema/'.self::DIALECTS[$engine].'.php';
            $handler->migrateSchema($plugin['name']);
        }
        $db->getDriver()->closeConnection();

        $target = EngineFixture::blank($engine);
        $this->build($target, $engine);

        $this->assertSame(self::versions($kanboard, $engine), self::versions($target, $engine));
        $this->assertSame((new Introspector($kanboard))->tables(), (new Introspector($target))->tables());
        $this->assertBuilt($target, $engine);
    }
}
