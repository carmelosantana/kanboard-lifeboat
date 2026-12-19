<?php
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Core\Schema\TargetSchemaBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The target schema builder on SQLite (the host has pdo_sqlite only): the cached copies, their rewrite and the
 * refusals. Every engine, and the cross-engine builds, are in Test/Engine/TargetSchemaEngineTest.php.
 *
 * Only Kanboard's real SQLite schema is ever included here: the builder always loads into
 * Lifeboat\TargetSchema\Sqlite, so a second, different file would redeclare its functions. Every fake source below
 * is one the builder refuses before it includes anything.
 */
class TargetSchemaBuilderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lb-tsb-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private static function kanboardRoot(): string
    {
        return dirname((new ReflectionClass(Role::class))->getFileName(), 4);
    }

    private static function lifeboat(): array
    {
        return ['name' => 'Lifeboat', 'dir' => dirname(__DIR__, 2)];
    }

    private function target(string $name = 'target'): PDO
    {
        return Connection::open(['driver' => 'sqlite', 'filename' => $this->dir.'/'.$name.'.sqlite']);
    }

    private function cache(): string
    {
        return $this->dir.'/schema-cache';
    }

    private static function tables(PDO $pdo): array
    {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Lines of $copy that differ from $source, by 1-based line number; null when the line counts differ. */
    private static function changedLines(string $source, string $copy): ?array
    {
        $a = explode("\n", $source);
        $b = explode("\n", $copy);
        if (count($a) !== count($b)) {
            return null;
        }
        $changed = [];
        foreach ($a as $i => $line) {
            if ($line !== $b[$i]) {
                $changed[$i + 1] = $b[$i];
            }
        }

        return $changed;
    }

    /** The one cached copy of $source (its lines differ from $source in at most $maxChanged places). */
    private static function copyOf(string $source, array $copies, int $maxChanged = 2): array
    {
        $found = [];
        foreach ($copies as $path => $copy) {
            $changed = self::changedLines($source, $copy);
            if ($changed !== null && count($changed) <= $maxChanged) {
                $found[$path] = $changed;
            }
        }
        self::assertCount(1, $found, 'exactly one cached copy per source');

        return [array_key_first($found), reset($found)];
    }

    public function testRewritesOnlyNamespaceLine(): void
    {
        $root = self::kanboardRoot();
        $target = $this->target();
        (new TargetSchemaBuilder($root, $this->cache()))->build($target, 'sqlite', [self::lifeboat()]);

        $copies = [];
        foreach (glob($this->cache().'/sqlite/*') as $path) {
            $copies[$path] = file_get_contents($path);
            // Named for its own content, so a changed byte no longer matches its name.
            $this->assertSame(hash('sha256', $copies[$path]).'.lbschema', basename($path));
        }
        $this->assertCount(3, $copies, 'Sqlite.php, Migration.php and Lifeboat\'s Schema/Sqlite.php, nothing else');

        [$migration, $changed] = self::copyOf(file_get_contents("$root/app/Schema/Migration.php"), $copies);
        $this->assertSame([3 => 'namespace Lifeboat\\TargetSchema\\Sqlite;'], $changed);

        [, $changed] = self::copyOf(file_get_contents("$root/app/Schema/Sqlite.php"), $copies);
        $this->assertSame([
            3 => 'namespace Lifeboat\\TargetSchema\\Sqlite;',
            5 => "require_once __DIR__.'/".basename($migration)."';",
        ], $changed);

        [, $changed] = self::copyOf(file_get_contents(dirname(__DIR__, 2).'/Schema/Sqlite.php'), $copies);
        $this->assertSame([2 => 'namespace Lifeboat\\TargetSchema\\Sqlite\\Plugin\\Lifeboat;'], $changed);

        // And the copies ran: Kanboard's core version, Lifeboat's tables and its plugin_schema_versions row.
        preg_match('/^const VERSION = (\d+);$/m', file_get_contents("$root/app/Schema/Sqlite.php"), $m);
        $this->assertSame((int) $m[1], (int) $target->query('PRAGMA user_version')->fetchColumn());
        $this->assertSame([['plugin' => 'lifeboat', 'version' => 1]], $target->query('SELECT plugin, version FROM plugin_schema_versions')->fetchAll(PDO::FETCH_ASSOC));
        $this->assertContains('lifeboat_archives', self::tables($target));
        $this->assertContains('tasks', self::tables($target));
        $this->assertSame(1, (int) $target->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'Kanboard\'s seeded admin');
    }

    public function testBuildingTwiceInOneProcessReusesTheCache(): void
    {
        $builder = new TargetSchemaBuilder(self::kanboardRoot(), $this->cache());
        $builder->build($this->target('a'), 'sqlite', [self::lifeboat()]);
        $before = array_map('filemtime', glob($this->cache().'/sqlite/*'));
        $second = $this->target('b');
        $builder->build($second, 'sqlite', [self::lifeboat()]);

        $this->assertSame($before, array_map('filemtime', glob($this->cache().'/sqlite/*')));
        $this->assertSame(self::tables($this->target('a')), self::tables($second));
        $this->assertSame([['plugin' => 'lifeboat', 'version' => 1]], $second->query('SELECT plugin, version FROM plugin_schema_versions')->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testCacheIsPrivate(): void
    {
        (new TargetSchemaBuilder(self::kanboardRoot(), $this->cache()))->build($this->target(), 'sqlite', [self::lifeboat()]);

        $this->assertSame(0700, fileperms($this->cache()) & 0777);
        $this->assertSame(0700, fileperms($this->cache().'/sqlite') & 0777);
        $files = glob($this->cache().'/sqlite/{,.}*', GLOB_BRACE);
        $files = array_values(array_filter($files, fn (string $f) => !in_array(basename($f), ['.', '..'], true)));
        $this->assertCount(3, $files, 'no temporary file is left behind');
        foreach ($files as $file) {
            $this->assertSame(0600, fileperms($file) & 0777, basename($file));
        }
    }

    public function testRefusesTamperedCache(): void
    {
        $builder = new TargetSchemaBuilder(self::kanboardRoot(), $this->cache());
        $builder->build($this->target('a'), 'sqlite', [self::lifeboat()]);
        $copies = glob($this->cache().'/sqlite/*.lbschema');
        usort($copies, fn (string $a, string $b) => filesize($b) <=> filesize($a));
        file_put_contents($copies[0], "\n// changed", FILE_APPEND); // Kanboard's Sqlite.php copy, the largest

        $target = $this->target('b');
        try {
            $builder->build($target, 'sqlite', [self::lifeboat()]);
            $this->fail('a tampered cache copy was used');
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
        }
        $this->assertSame([], self::tables($target), 'nothing ran on the target');
    }

    /** Every path under $dir whose name ends in .php, in any case. */
    private static function phpFiles(string $dir): array
    {
        $found = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            if (str_ends_with(strtolower($f->getFilename()), '.php')) {
                $found[] = substr($f->getPathname(), strlen($dir) + 1);
            }
        }
        sort($found);

        return $found;
    }

    // Ruling R53 (pentest F1): a web server that runs `\.php$` before it denies data/ would execute a cached copy,
    // so the cache never holds a .php file, and one left by an earlier version is deleted when the cache is used.
    public function testCacheWritesNoPhpFileAndDeletesLegacyOnes(): void
    {
        PrivateFile::directory($this->cache().'/sqlite');
        PrivateFile::directory($this->cache().'/mysql');
        $legacy = [$this->cache().'/sqlite/'.str_repeat('a', 64).'.php', $this->cache().'/mysql/'.str_repeat('b', 64).'.php', $this->cache().'/stray.PHP'];
        foreach ($legacy as $path) {
            file_put_contents($path, "<?php\n");
        }
        // A legacy name reached through a symlinked engine dir is not followed: only the link's own dir is swept.
        mkdir($this->dir.'/elsewhere', 0700);
        file_put_contents($this->dir.'/elsewhere/keep.php', "<?php\n");
        symlink($this->dir.'/elsewhere', $this->cache().'/postgres');

        (new TargetSchemaBuilder(self::kanboardRoot(), $this->cache()))->build($this->target(), 'sqlite', [self::lifeboat()]);

        foreach ($legacy as $path) {
            $this->assertFileDoesNotExist($path);
        }
        $this->assertFileExists($this->dir.'/elsewhere/keep.php', 'nothing outside the cache is touched');
        unlink($this->cache().'/postgres');
        unlink($this->dir.'/elsewhere/keep.php');
        $this->assertSame([], self::phpFiles($this->dir));
        $this->assertCount(3, glob($this->cache().'/sqlite/*.lbschema'));
    }

    /** @return array<string, array{0: string, 1: ?string}> Sqlite.php, then Migration.php (null: Kanboard's) */
    public static function refusedCoreSources(): array
    {
        $require = "require_once __DIR__.'/Migration.php';";
        $migration = "<?php\n\nnamespace Schema;\n\nuse PDO;\n\nfunction lb_probe_migration() {}\n";

        return [
            'second namespace' => ["<?php\n\nnamespace Schema;\n\nconst VERSION = 1;\n\nnamespace Other;\n\nfunction version_1() {}\n", null],
            'braced namespace' => ["<?php\n\nnamespace Schema;\n\nnamespace Other { function version_1() {} }\n", null],
            'no namespace line' => ["<?php\n\nconst VERSION = 1;\n", null],
            'another namespace' => ["<?php\n\nnamespace Evil;\n\nconst VERSION = 1;\n", null],
            'indented namespace line' => ["<?php\n\n namespace Schema;\n\nconst VERSION = 1;\n", null],
            'extra require' => ["<?php\n\nnamespace Schema;\n\n$require\nrequire '/tmp/lb-probe.php';\n", null],
            'include in a function' => ["<?php\n\nnamespace Schema;\n\nfunction version_1(\$pdo) { include_once 'lb-probe.php'; }\n", null],
            'require on the same line' => ["<?php\n\nnamespace Schema;\n\nconst VERSION = 1; require_once __DIR__.'/Migration.php';\n", null],
            'second Migration require' => ["<?php\n\nnamespace Schema;\n\n$require\n$require\n", null],
            'second Migration reference' => ["<?php\n\nnamespace Schema;\n\n$require\n\$f = 'Migration.php';\n", null],
            'Migration with a require' => ["<?php\n\nnamespace Schema;\n\n$require\n", "<?php\n\nnamespace Schema;\n\nrequire_once '/tmp/lb-probe.php';\n"],
            'Migration with a second namespace' => ["<?php\n\nnamespace Schema;\n\n$require\n", $migration."namespace Other;\n"],
            'Migration without one' => ["<?php\n\nnamespace Schema;\n\n$require\n", "<?php\n\nfunction lb_probe_migration() {}\n"],
        ];
    }

    /** @dataProvider refusedCoreSources */
    public function testRefusesUnexpectedStatementsInCoreSchema(string $sqlite, ?string $migration): void
    {
        $root = $this->dir.'/kanboard';
        mkdir("$root/app/Schema", 0700, true);
        file_put_contents("$root/app/Schema/Sqlite.php", $sqlite);
        file_put_contents("$root/app/Schema/Migration.php", $migration ?? file_get_contents(self::kanboardRoot().'/app/Schema/Migration.php'));

        $this->assertRefused(new TargetSchemaBuilder($root, $this->cache()), [], null);
    }

    /** @return array<string, array{0: string}> a plugin's Schema/Sqlite.php */
    public static function refusedPluginSources(): array
    {
        return [
            'another plugin\'s namespace' => ["<?php\nnamespace Kanboard\\Plugin\\Other\\Schema;\n\nconst VERSION = 1;\n"],
            'Kanboard\'s core namespace' => ["<?php\nnamespace Schema;\n\nconst VERSION = 1;\n"],
            'a require not on its own line' => ["<?php\nnamespace Kanboard\\Plugin\\LbProbe\\Schema;\n\nfunction version_1(\$pdo) { require_once __DIR__.'/../Model/X.php'; }\n"],
            'a second namespace' => ["<?php\nnamespace Kanboard\\Plugin\\LbProbe\\Schema;\n\nnamespace Kanboard\\Plugin\\LbProbe\\Other;\n"],
            'a Migration reference' => ["<?php\nnamespace Kanboard\\Plugin\\LbProbe\\Schema;\n\n// see Migration.php\n"],
        ];
    }

    /** @dataProvider refusedPluginSources */
    public function testRefusesUnexpectedStatementsInPluginSchema(string $source): void
    {
        $plugin = $this->dir.'/LbProbe';
        mkdir("$plugin/Schema", 0700, true);
        file_put_contents("$plugin/Schema/Sqlite.php", $source);

        $this->assertRefused(new TargetSchemaBuilder(self::kanboardRoot(), $this->cache()), [self::lifeboat(), ['name' => 'LbProbe', 'dir' => $plugin]]);
    }

    /** @param ?string $plugin the plugin the refusal names (final review M2); null for Kanboard's own schema */
    private function assertRefused(TargetSchemaBuilder $builder, array $plugins, ?string $plugin = 'LbProbe'): void
    {
        $target = $this->target();
        try {
            $builder->build($target, 'sqlite', $plugins);
            $this->fail('an unexpected statement was accepted');
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
            $this->assertSame($plugin, $e->context()['plugin'] ?? null);
        }
        $this->assertSame([], self::tables($target), 'nothing ran on the target');
        $this->assertFalse(function_exists('Lifeboat\\TargetSchema\\Sqlite\\lb_probe_migration'), 'nothing was included');
    }

    private static function agents(): array
    {
        return ['name' => 'Agents', 'dir' => dirname(__DIR__, 3).'/Agents'];
    }

    // R47: a plugin schema's `require_once __DIR__.'/../<rel>.php';` lines (Agents loads its backfill models from
    // inside version_2 and version_3) become the absolute path literal; nothing else in the copy changes.
    public function testPluginModelRequiresBecomeAbsolutePaths(): void
    {
        $agents = self::agents();
        if (!is_file($agents['dir'].'/Schema/Sqlite.php')) {
            $this->markTestSkipped('the Agents plugin is not checked out beside Lifeboat');
        }
        $target = $this->target();
        (new TargetSchemaBuilder(self::kanboardRoot(), $this->cache()))->build($target, 'sqlite', [self::lifeboat(), $agents]);

        $copies = [];
        foreach (glob($this->cache().'/sqlite/*.lbschema') as $path) {
            $copies[$path] = file_get_contents($path);
        }
        [, $changed] = self::copyOf(file_get_contents($agents['dir'].'/Schema/Sqlite.php'), $copies, 3);
        $real = realpath($agents['dir']);
        $this->assertSame([
            'namespace Lifeboat\\TargetSchema\\Sqlite\\Plugin\\Agents;',
            '    require_once '.var_export($real.'/Model/ProvenanceBackfill.php', true).';',
            '    require_once '.var_export($real.'/Model/ProvenanceRelabel.php', true).';',
        ], array_values($changed), 'Agents may move these lines');
        preg_match('/^const VERSION = (\d+);$/m', file_get_contents($agents['dir'].'/Schema/Sqlite.php'), $m);
        $this->assertSame((int) $m[1], (int) $target->query("SELECT version FROM plugin_schema_versions WHERE plugin = 'agents'")->fetchColumn());
        $this->assertContains('agents', self::tables($target));
        // Each plugin namespace gets the target's driver constant too.
        $this->assertSame('sqlite', constant('Lifeboat\\TargetSchema\\Sqlite\\Plugin\\Agents\\DB_DRIVER'));
        $this->assertSame('sqlite', constant('Lifeboat\\TargetSchema\\Sqlite\\Plugin\\Lifeboat\\DB_DRIVER'));
    }

    /** @return array<string, array{0: string}> a require line in LbProbe's version_1 */
    public static function refusedPluginRequires(): array
    {
        return [
            'escapes the plugin dir' => ["require_once __DIR__.'/../../Lifeboat/Plugin.php';"],
            'dot segment' => ["require_once __DIR__.'/../Model/../Model/Probe.php';"],
            'a symlink' => ["require_once __DIR__.'/../Model/Link.php';"],
            'into Schema/' => ["require_once __DIR__.'/../Schema/Other.php';"],
            'into schema/, lower case' => ["require_once __DIR__.'/../schema/Other.php';"],
            'not a .php file' => ["require_once __DIR__.'/../Model/Probe.txt';"],
            'missing file' => ["require_once __DIR__.'/../Model/Missing.php';"],
            'not __DIR__' => ["require_once dirname(__DIR__).'/Model/Probe.php';"],
            'absolute path' => ["require_once '/tmp/Model/Probe.php';"],
            'same dir' => ["require_once __DIR__.'/Other.php';"],
            'plain require' => ["require __DIR__.'/../Model/Probe.php';"],
            'include_once' => ["include_once __DIR__.'/../Model/Probe.php';"],
            'two on one line' => ["require_once __DIR__.'/../Model/Probe.php'; require_once '/tmp/x.php';"],
        ];
    }

    /** @dataProvider refusedPluginRequires */
    public function testRefusesPluginRequiresOutsideR47(string $line): void
    {
        $plugin = $this->dir.'/LbProbe';
        mkdir("$plugin/Schema", 0700, true);
        mkdir("$plugin/Model", 0700);
        file_put_contents("$plugin/Model/Probe.php", "<?php\n");
        file_put_contents("$plugin/Model/Probe.txt", "<?php\n");
        file_put_contents("$plugin/Schema/Other.php", "<?php\n");
        mkdir("$plugin/schema", 0700);
        file_put_contents("$plugin/schema/Other.php", "<?php\n");
        symlink("$plugin/Model/Probe.php", "$plugin/Model/Link.php");
        file_put_contents("$plugin/Schema/Sqlite.php", "<?php\nnamespace Kanboard\\Plugin\\LbProbe\\Schema;\n\nconst VERSION = 1;\n\nfunction version_1(\$pdo)\n{\n    $line\n}\n");

        $this->assertRefused(new TargetSchemaBuilder(self::kanboardRoot(), $this->cache()), [self::lifeboat(), ['name' => 'LbProbe', 'dir' => $plugin]]);
    }

    /**
     * The plugin's Model/ is a symlink to a directory outside it holding a regular Probe.php: the file itself is no
     * link, so only the realpath($path) !== $path comparison catches it.
     */
    public function testRefusesARequireThroughASymlinkedDirectory(): void
    {
        $plugin = $this->dir.'/LbProbe';
        mkdir("$plugin/Schema", 0700, true);
        mkdir($this->dir.'/outside', 0700);
        file_put_contents($this->dir.'/outside/Probe.php', "<?php\n");
        symlink($this->dir.'/outside', "$plugin/Model");
        file_put_contents("$plugin/Schema/Sqlite.php", "<?php\nnamespace Kanboard\\Plugin\\LbProbe\\Schema;\n\nconst VERSION = 1;\n\nfunction version_1(\$pdo)\n{\n    require_once __DIR__.'/../Model/Probe.php';\n}\n");

        $this->assertRefused(new TargetSchemaBuilder(self::kanboardRoot(), $this->cache()), [self::lifeboat(), ['name' => 'LbProbe', 'dir' => $plugin]]);
    }

    public function testRefusesATargetWithoutExceptions(): void
    {
        $target = $this->target();
        $target->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        try {
            (new TargetSchemaBuilder(self::kanboardRoot(), $this->cache()))->build($target, 'sqlite', [self::lifeboat()]);
            $this->fail('a target that hides SQL errors was accepted');
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
            $this->assertSame(['reason' => 'pdo_errmode'], $e->context());
        }
        $this->assertSame([], self::tables($target));
    }

    /** @return array<string, array{0: mixed}> */
    public static function badPluginNames(): array
    {
        return [
            'path' => ['../Lifeboat'],
            'namespace separator' => ['Lifeboat\\Schema'],
            'leading digit' => ['1Lifeboat'],
            'empty' => [''],
            'trailing newline' => ["Lifeboat\n"],
            'not a string' => [['Lifeboat']],
        ];
    }

    /** @dataProvider badPluginNames */
    public function testPluginNameMustBeAnIdentifier(mixed $name): void
    {
        $target = $this->target();
        $this->expectException(InvalidArgumentException::class);
        try {
            (new TargetSchemaBuilder(self::kanboardRoot(), $this->cache()))->build($target, 'sqlite', [['name' => $name, 'dir' => dirname(__DIR__, 2)]]);
        } finally {
            $this->assertSame([], self::tables($target));
        }
    }

    public function testEngineMustMatchTheTarget(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TargetSchemaBuilder(self::kanboardRoot(), $this->cache()))->build($this->target(), 'mysql', [self::lifeboat()]);
    }

    public function testATamperedPluginCopyNamesThePlugin(): void
    {
        // Final review M2: the refusal says whose schema file it is.
        $builder = new TargetSchemaBuilder(self::kanboardRoot(), $this->cache());
        $builder->build($this->target('a'), 'sqlite', [self::lifeboat()]);
        $copies = glob($this->cache().'/sqlite/*.lbschema');
        usort($copies, fn (string $a, string $b) => filesize($a) <=> filesize($b));
        $lifeboat = array_values(array_filter($copies, fn (string $c) => str_contains(file_get_contents($c), 'Plugin\\Lifeboat;')))[0];
        file_put_contents($lifeboat, "\n// changed", FILE_APPEND);

        try {
            $builder->build($this->target('b'), 'sqlite', [self::lifeboat()]);
            $this->fail('a tampered cache copy was used');
        } catch (LifeboatException $e) {
            $this->assertSame(['reason' => 'cache copy changed', 'plugin' => 'Lifeboat'], $e->context());
        }
    }

    public function testRefusesASymlinkedCacheCopy(): void
    {
        $builder = new TargetSchemaBuilder(self::kanboardRoot(), $this->cache());
        $builder->build($this->target('a'), 'sqlite', [self::lifeboat()]);
        $copy = glob($this->cache().'/sqlite/*.lbschema')[0];
        rename($copy, $this->dir.'/elsewhere.lbschema');
        symlink($this->dir.'/elsewhere.lbschema', $copy);

        try {
            $builder->build($this->target('b'), 'sqlite', [self::lifeboat()]);
            $this->fail('a symlinked cache copy was used');
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
        }
    }
}
