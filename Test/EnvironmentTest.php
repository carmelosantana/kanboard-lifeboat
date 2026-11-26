<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Model\Environment;
use Kanboard\Plugin\Lifeboat\Plugin;

/** The glue's view of Kanboard (version, engine, plugins, LIFEBOAT_KEY) and the private directory layout. */
class EnvironmentTest extends LifeboatTestCase
{
    private function env(): Environment
    {
        return new Environment($this->container);
    }

    public function testContainerKeysAreRegistered(): void
    {
        $fresh = new \Pimple\Container();
        foreach (['db', 'dispatcher', 'route', 'applicationAccessMap', 'cli', 'hook'] as $key) {
            $fresh[$key] = $this->container[$key];
        }
        (new Plugin($fresh))->initialize();
        foreach (['lifeboatPaths', 'lifeboatArchives', 'lifeboatLog', 'lifeboatSettings', 'lifeboatBackup', 'lifeboatEnv', 'lifeboatLease', 'lifeboatGate', 'lifeboatRestore', 'lifeboatReauth', 'lifeboatExposure', 'lifeboatProgress'] as $key) {
            $this->assertTrue(isset($fresh[$key]), $key);
        }
        $this->assertSame(DATA_DIR.'/lifeboat', $fresh['lifeboatPaths']->root());
    }

    public function testReadsKanboardConstants(): void
    {
        $env = $this->env();
        $this->assertSame(APP_VERSION, $env->kanboardVersion());
        $this->assertSame(DB_DRIVER, $env->driver());
        $this->assertSame(FILES_DIR, $env->filesDir());
        $this->assertSame(DATA_DIR, $env->dataDir());
        $this->assertSame($this->container['db']->getConnection(), $env->pdo());
    }

    public function testPluginsSortedByNameWithSchemaFlag(): void
    {
        $plugin = fn (string $version) => new class ($version) {
            public function __construct(private string $v) {}
            public function getPluginVersion(): string { return $this->v; }
        };
        $this->container['pluginLoader'] = new class (['Zeta' => $plugin('2.0.0'), 'Lifeboat' => $plugin('0.1.0'), 'Alpha' => $plugin('1.0.0')]) {
            public function __construct(private array $p) {}
            public function getPlugins(): array { return $this->p; }
        };
        // Alpha ships no Schema/ file but Kanboard has recorded a schema version for it; SchemaHandler stores the
        // name lower-cased.
        $this->container['db']->table('plugin_schema_versions')->insert(['plugin' => 'alpha', 'version' => 3]);

        $this->assertSame([
            ['name' => 'Alpha', 'version' => '1.0.0', 'has_tables' => true],
            ['name' => 'Lifeboat', 'version' => '0.1.0', 'has_tables' => true],
            ['name' => 'Zeta', 'version' => '2.0.0', 'has_tables' => false],
        ], $this->env()->plugins());
    }

    public function testArchivesThisTreeMakesNeverOpenTheCharPaddingException(): void
    {
        // Ruling R48: the exception is for Postgres archives from Lifeboat before 0.2.0, whose Normaliser kept
        // CHAR(n) padding. This tree trims it, so the manifest it writes must not open the exception.
        $this->container['pluginLoader'] = new class (['Lifeboat' => new Plugin($this->container)]) {
            public function __construct(private array $p) {}
            public function getPlugins(): array { return $this->p; }
        };
        $plugins = $this->env()->plugins();
        $manifest = new \Kanboard\Plugin\Lifeboat\Core\Archive\Manifest(str_repeat('a', 32), 1, '1.2.47', 'postgres', $plugins, [], [], false);

        $this->assertSame('Lifeboat', $plugins[0]['name']);
        $this->assertFalse(\Kanboard\Plugin\Lifeboat\Core\Copy\ValueChecks::mayHoldCharPadding($manifest), 'Lifeboat '.$plugins[0]['version']);
    }

    public function testNoPluginLoaderMeansNoPlugins(): void
    {
        unset($this->container['pluginLoader']);
        $this->assertSame([], $this->env()->plugins());
    }

    public function testEnvKeyEmptyOrUnsetIsNull(): void
    {
        $old = getenv('LIFEBOAT_KEY');
        try {
            putenv('LIFEBOAT_KEY');
            $this->assertNull($this->env()->envKey());
            putenv('LIFEBOAT_KEY=');
            $this->assertNull($this->env()->envKey());
            putenv('LIFEBOAT_KEY='.str_repeat('ab', 32));
            $this->assertSame(str_repeat('ab', 32), $this->env()->envKey());
        } finally {
            putenv($old === false ? 'LIFEBOAT_KEY' : 'LIFEBOAT_KEY='.$old);
        }
    }

    public function testPathsAreCreatedPrivate(): void
    {
        $paths = $this->container['lifeboatPaths'];
        foreach (['archives', 'import', 'tmp', 'schemaCache', 'progress'] as $method) {
            $dir = $paths->$method();
            $this->assertStringStartsWith($this->root.'/', $dir, $method);
            $this->assertDirectoryExists($dir);
            $this->assertSame(0700, fileperms($dir) & 0777, $method);
        }
        $this->assertSame($this->root.'/schema-cache', $paths->schemaCache());
        $this->assertSame($this->root, $paths->keyDir());
        $this->assertSame($this->root.'/lease.lock', $paths->leaseFile());
        $this->assertSame($this->root.'/run.lock', $paths->runLock());
        $this->assertSame(0700, fileperms($this->root) & 0777);
    }
}
