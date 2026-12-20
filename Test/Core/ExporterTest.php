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
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Export\Exporter;
use Kanboard\Plugin\Lifeboat\Core\Export\ExportRequest;
use Kanboard\Plugin\Lifeboat\Core\Export\Snapshot;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Core\Policy;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use PHPUnit\Framework\TestCase;

/**
 * The exporter on SQLite, on the host: a VACUUM INTO snapshot, every table but the never-copied ones, the files
 * tree, the manifest last, then the zip encrypted to outPath under the manifest's archive id.
 */
class ExporterTest extends TestCase
{
    private string $dir;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lifeboat-export-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        mkdir($this->dir.'/tmp', 0700);
        mkdir($this->dir.'/files/tasks/12', 0700, true);
        mkdir($this->dir.'/out', 0700);
        $this->pdo = EngineFixture::fresh('sqlite');
        EngineFixture::seed($this->pdo, 'basic');
    }

    protected function tearDown(): void
    {
        self::rmTree($this->dir);
    }

    public static function tearDownAfterClass(): void
    {
        EngineFixture::dropAll();
    }

    private static function rmTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path), ['.', '..']) as $e) {
            self::rmTree($path.'/'.$e);
        }
        rmdir($path);
    }

    private static function raw(): string
    {
        return str_repeat("\x24", 32);
    }

    private function request(?string $filesDir, array $excludeDirs = []): ExportRequest
    {
        return new ExportRequest(
            kanboardVersion: '1.2.47',
            plugins: [['name' => 'Lifeboat', 'version' => '0.1.0', 'has_tables' => true]],
            filesDir: $filesDir,
            outPath: $this->dir.'/out/a.lbx',
            key: Key::instance(self::raw()),
            excludeDirs: $excludeDirs,
        );
    }

    private function exporter(?Closure $free = null, ?string $tmpDir = null): Exporter
    {
        return new Exporter($this->pdo, new TempFiles($tmpDir ?? $this->dir.'/tmp'), $free);
    }

    private function outEntries(): array
    {
        return array_values(array_diff(scandir($this->dir.'/out'), ['.', '..']));
    }

    /** Decrypts $lbx into tmp/plain.zip and opens it; returns the reader and the header. */
    private function open(string $lbx): array
    {
        $header = null;
        ArchiveCipher::decrypt($lbx, $this->dir.'/plain.zip', function (Header $h) use (&$header): Key {
            $header = $h;
            return Key::instance(self::raw());
        });

        return [ArchiveReader::open($this->dir.'/plain.zip', new EntryPolicy()), $header];
    }

    private function tmpEntries(): array
    {
        return array_values(array_diff(scandir($this->dir.'/tmp'), ['.', '..']));
    }

    /** 0.3.4: the exporter names each phase as it starts, for the Backups page's status line. */
    public function testReportsEachPhaseAsItStarts(): void
    {
        file_put_contents($this->dir.'/files/tasks/12/a', 'attachment');
        foreach ([[$this->dir.'/files', ['database', 'files', 'encrypt']], [null, ['database', 'encrypt']]] as [$files, $expected]) {
            $steps = [];
            $r = $this->request($files);
            $this->exporter()->export(new ExportRequest($r->kanboardVersion, $r->plugins, $r->filesDir, $r->outPath, $r->key,
                onStep: function (string $step) use (&$steps): void {
                    $steps[] = [$step, is_file($this->dir.'/out/a.lbx')];
                }));
            $this->assertSame(array_map(fn ($s) => [$s, false], $expected), $steps, 'every phase is named before the archive exists');
            unlink($this->dir.'/out/a.lbx');
        }
    }

    public function testExcludesNeverCopied(): void
    {
        // Kills: NEVER_COPIED ignored; own (lifeboat_) tables filtered out (an archive must be complete).
        $this->pdo->exec('CREATE TABLE schema_version (version INTEGER)');
        $this->pdo->exec('INSERT INTO schema_version VALUES (1)');
        $this->pdo->exec('CREATE TABLE lifeboat_lease (id INTEGER PRIMARY KEY, holder TEXT)');
        $this->pdo->exec("INSERT INTO lifeboat_lease VALUES (1, 'x')");
        $this->pdo->exec('CREATE TABLE lifeboat_log (id INTEGER PRIMARY KEY, message TEXT)');

        $result = $this->exporter()->export($this->request(null));
        $names = array_column($result->manifest->tables, 'name');

        $this->assertSame([], array_values(array_intersect($names, Policy::NEVER_COPIED)));
        $this->assertContains('tasks', $names);
        $this->assertContains('lifeboat_lease', $names);
        $this->assertContains('lifeboat_log', $names);
        $source = array_diff((new Introspector($this->pdo))->tables(), Policy::NEVER_COPIED);
        $this->assertEqualsCanonicalizing(array_values($source), $names);
        $this->assertSame(3, $result->manifest->table('tasks')['rows']);
    }

    public function testDatabaseOnlyHasNoFiles(): void
    {
        file_put_contents($this->dir.'/files/tasks/12/abc', 'attachment');
        $result = $this->exporter()->export($this->request(null));

        $this->assertFalse($result->manifest->includesFiles);
        $this->assertSame([], $result->manifest->files);
        [$reader] = $this->open($result->path);
        $this->assertSame([], $reader->manifest()->files);
        $reader->close();
    }

    public function testFileHashesInManifest(): void
    {
        // Kills: symlinks followed; unsorted walk; hash of the wrong file; files outside filesDir picked up.
        file_put_contents($this->dir.'/files/tasks/12/b1', 'second');
        file_put_contents($this->dir.'/files/tasks/12/a1', 'first');
        mkdir($this->dir.'/files/avatars', 0700);
        file_put_contents($this->dir.'/files/avatars/x', '');
        file_put_contents($this->dir.'/files/tasks-x', 'dash');
        mkdir($this->dir.'/outside', 0700);
        file_put_contents($this->dir.'/outside/secret', 'outside');
        symlink($this->dir.'/outside/secret', $this->dir.'/files/tasks/12/link');
        symlink($this->dir.'/outside', $this->dir.'/files/linkdir');

        $result = $this->exporter()->export($this->request($this->dir.'/files'));

        $this->assertTrue($result->manifest->includesFiles);
        $this->assertSame([
            ['path' => 'avatars/x', 'size' => 0, 'sha256' => hash('sha256', '')],
            // byte order of the whole path: '-' (0x2d) sorts before '/' (0x2f), unlike a depth-first walk
            ['path' => 'tasks-x', 'size' => 4, 'sha256' => hash('sha256', 'dash')],
            ['path' => 'tasks/12/a1', 'size' => 5, 'sha256' => hash('sha256', 'first')],
            ['path' => 'tasks/12/b1', 'size' => 6, 'sha256' => hash('sha256', 'second')],
        ], $result->manifest->files);

        [$reader] = $this->open($result->path);
        mkdir($this->dir.'/restored', 0700);
        $reader->extractFile('tasks/12/a1', $this->dir.'/restored');
        $this->assertSame('first', file_get_contents($this->dir.'/restored/tasks/12/a1'));
        $reader->close();
    }

    public function testRoundTripMatchesSourceHashesAndHeaderId(): void
    {
        // Kills: manifest archive_id not the header's id; rows read off the live DB in the wrong order/columns;
        // result size or sha256 of the plaintext instead of the .lbx; plaintext zip or snapshot left in tmp/.
        $result = $this->exporter()->export($this->request($this->dir.'/files'));

        $this->assertSame($this->dir.'/out/a.lbx', $result->path);
        $this->assertSame(filesize($result->path), $result->size);
        $this->assertSame(hash_file('sha256', $result->path), $result->sha256);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $result->archiveId);
        $this->assertSame([], $this->tmpEntries());
        $this->assertSame(0600, fileperms($result->path) & 0777);

        [$reader, $header] = $this->open($result->path);
        $this->assertSame($result->archiveId, bin2hex($header->archiveId));
        $this->assertSame($result->archiveId, $reader->manifest()->archiveId);
        $this->assertSame('sqlite', $reader->manifest()->sourceEngine);
        $this->assertSame('1.2.47', $reader->manifest()->kanboardVersion);

        $introspector = new Introspector($this->pdo);
        foreach ($reader->manifest()->tables as $t) {
            $info = $introspector->table($t['name']);
            $rows = (function () use ($info) {
                foreach ((new RowReader($this->pdo, $info))->rows() as $row) {
                    yield Normaliser::row($row, $info);
                }
            })();
            $this->assertSame(TableHasher::hash($rows, $t['columns'], $t['float_precision']), $t['sha256'], $t['name']);
            iterator_to_array($reader->rows($t['name']), false); // verifies count + digest of the stored stream
        }
        $reader->close();
    }

    public function testDiskSpacePreflight(): void
    {
        // Kills: the 2x factor dropped; files not counted in the estimate; output written before the check.
        file_put_contents($this->dir.'/files/tasks/12/big', str_repeat('x', 1 << 20));
        $seen = null;
        $estimate = function (string $dir) use (&$seen) {
            $seen = $dir;
            return 0;
        };
        try {
            $this->exporter($estimate)->export($this->request($this->dir.'/files'));
            $this->fail('expected disk_space');
        } catch (LifeboatException $e) {
            $this->assertSame('disk_space', $e->code());
        }
        $this->assertSame(realpath($this->dir.'/tmp'), $seen);
        $need = $e->context()['need'];
        $this->assertGreaterThanOrEqual(2 * (1 << 20), $need);
        $this->assertFileDoesNotExist($this->dir.'/out/a.lbx');
        $this->assertSame([], $this->tmpEntries());

        // Just under the need fails, exactly the need passes.
        try {
            $this->exporter(fn () => $need - 1)->export($this->request($this->dir.'/files'));
            $this->fail('expected disk_space');
        } catch (LifeboatException $e) {
            $this->assertSame('disk_space', $e->code());
        }
        $this->exporter(fn () => $need)->export($this->request($this->dir.'/files'));
        $this->assertFileExists($this->dir.'/out/a.lbx');
    }

    public function testFailureLeavesNoPlaintextAndNoOutput(): void
    {
        // Kills: the plaintext zip or the VACUUM copy not released in a finally.
        $this->pdo->exec("INSERT INTO tags (id, name, project_id, color_id) VALUES (50, CAST(X'FF' AS TEXT), 0, '')");
        try {
            $this->exporter()->export($this->request(null));
            $this->fail('expected invalid_utf8');
        } catch (LifeboatException $e) {
            $this->assertSame('invalid_utf8', $e->code());
        }
        $this->assertSame([], $this->tmpEntries());
        $this->assertSame([], array_values(array_diff(scandir($this->dir.'/out'), ['.', '..'])));
    }

    public function testSqliteSnapshotIsACopyRemovedAtEnd(): void
    {
        // Kills: reading the live file (a later insert would show); the VACUUM copy left behind; a quote in the
        // temp path breaking the statement (the path is a SQL string literal).
        $tmp = new TempFiles($this->dir.'/tmp');
        $snapshot = new Snapshot();
        $read = $snapshot->begin($this->pdo, $tmp);
        try {
            $this->pdo->exec("INSERT INTO tags (id, name, project_id, color_id) VALUES (60, 'later', 0, '')");
            $this->assertSame(2, (int) $read->query('SELECT COUNT(*) FROM tags')->fetchColumn());
            $this->assertNotSame([], $this->tmpEntries());
        } finally {
            $snapshot->end();
        }
        unset($read);
        $this->assertSame([], $this->tmpEntries());

        $quoted = $this->dir."/it's";
        mkdir($quoted, 0700);
        $snapshot = new Snapshot();
        $read = $snapshot->begin($this->pdo, new TempFiles($quoted));
        $this->assertSame(3, (int) $read->query('SELECT COUNT(*) FROM tags')->fetchColumn());
        $snapshot->end();
    }

    public function testExecutableNamesAreSkippedAndReported(): void
    {
        // Kills: a stray .htaccess failing the whole backup (late, after the snapshot); skipped files not
        // reported; the rest of the files dropped with it.
        file_put_contents($this->dir.'/files/.htaccess', 'Deny from all');
        file_put_contents($this->dir.'/files/tasks/12/shell.php.jpg', '<?php');
        file_put_contents($this->dir.'/files/tasks/12/a1', 'first');

        $result = $this->exporter()->export($this->request($this->dir.'/files'));

        $this->assertSame(['tasks/12/a1'], array_column($result->manifest->files, 'path'));
        $this->assertSame([
            ['path' => '.htaccess', 'rule' => 'executable'],
            ['path' => 'tasks/12/shell.php.jpg', 'rule' => 'executable'],
        ], $result->skipped);
        $this->assertSame([], $this->exporter()->export($this->request(null))->skipped);
    }

    public static function badNames(): array
    {
        return [
            'non-ASCII' => [["tasks/12/caf\u{e9}"], 'non_ascii', 'tasks/12/caf%C3%A9'],
            'case collision' => [['tasks/12/Report', 'tasks/12/report'], 'collision', 'tasks/12/report'],
            'trailing dot' => [['tasks/12/x.'], 'segment', 'tasks/12/x.'],
        ];
    }

    /** @dataProvider badNames */
    public function testBadNamesFailBeforeTheSnapshot(array $names, string $rule, string $path): void
    {
        // Kills: names checked only in ArchiveWriter::addFile (after the whole database was streamed), without
        // a path; the case collision surfacing as a plain InvalidArgumentException.
        foreach ($names as $name) {
            file_put_contents($this->dir.'/files/'.$name, 'x');
        }
        $probed = false;
        try {
            $this->exporter(function () use (&$probed) {
                $probed = true;
                return false;
            })->export($this->request($this->dir.'/files'));
            $this->fail('expected archive_invalid');
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
            $this->assertSame(['rule' => $rule, 'path' => $path], $e->context());
        }
        $this->assertFalse($probed, 'names are checked before the pre-flight');
        $this->assertSame([], $this->tmpEntries());
        $this->assertSame([], $this->outEntries());
    }

    public function testExcludedDirsAreNeverWalked(): void
    {
        // Kills: excludeDirs ignored (the key and archives would back themselves up); compared by spelling
        // instead of realpath.
        mkdir($this->dir.'/files/lifeboat/archives', 0700, true);
        file_put_contents($this->dir.'/files/lifeboat/key', str_repeat('k', 32));
        file_put_contents($this->dir.'/files/lifeboat/archives/x.lbx', 'archive');
        file_put_contents($this->dir.'/files/tasks/12/a1', 'first');

        $result = $this->exporter()->export($this->request($this->dir.'/files', [$this->dir.'/files/tasks/../lifeboat']));

        $this->assertSame(['tasks/12/a1'], array_column($result->manifest->files, 'path'));
    }

    public function testTempDirParentUnderFilesDirIsExcluded(): void
    {
        // Kills: no auto-exclusion of Lifeboat's own directory when tmp/ lives under the walk root.
        mkdir($this->dir.'/files/lifeboat/tmp', 0700, true);
        file_put_contents($this->dir.'/files/lifeboat/key', str_repeat('k', 32));
        file_put_contents($this->dir.'/files/tasks/12/a1', 'first');

        $result = $this->exporter(null, $this->dir.'/files/lifeboat/tmp')->export($this->request($this->dir.'/files'));

        $this->assertSame(['tasks/12/a1'], array_column($result->manifest->files, 'path'));
    }

    public function testOutputDirOnAnotherDeviceNeedsTheEstimate(): void
    {
        // Kills: free space probed at tmp/ only. Same device: 2x at tmp/ covers both. /dev/shm is another
        // device than the test temp dir on Linux.
        if (!is_dir('/dev/shm') || !is_writable('/dev/shm') || stat('/dev/shm')['dev'] === stat($this->dir)['dev']) {
            $this->markTestSkipped('needs /dev/shm on another device');
        }
        $tmp = realpath($this->dir.'/tmp');
        $out = '/dev/shm/lifeboat-out-'.bin2hex(random_bytes(6));
        mkdir($out, 0700);
        try {
            $probes = [];
            $free = function (string $dir) use (&$probes, $tmp) {
                $probes[] = $dir;
                return $dir === $tmp ? PHP_INT_MAX : 0;
            };
            $request = new ExportRequest('1.2.47', [], null, $out.'/a.lbx', Key::instance(self::raw()));
            try {
                $this->exporter($free)->export($request);
                $this->fail('expected disk_space');
            } catch (LifeboatException $e) {
                $this->assertSame('disk_space', $e->code());
            }
            $this->assertSame([$tmp, $out], $probes);
            $this->assertSame([], array_values(array_diff(scandir($out), ['.', '..'])));

            // On the same device as tmp/ the out dir isn't probed separately.
            $probes = [];
            $this->exporter($free)->export($this->request(null));
            $this->assertSame([$tmp], $probes);
        } finally {
            foreach (glob($out.'/*') ?: [] as $f) {
                unlink($f);
            }
            rmdir($out);
        }
    }

    public function testPolicy(): void
    {
        $this->assertSame(['schema_version', 'plugin_schema_versions', 'sessions', 'remember_me'], Policy::NEVER_COPIED);
        $this->assertSame('lifeboat_lease', Policy::LEASE_TABLE);
        $this->assertTrue(Policy::isOwnTable('lifeboat_log'));
        $this->assertFalse(Policy::isOwnTable('tasks'));
        $this->assertFalse(Policy::isOwnTable('xlifeboat_log'));
    }
}
