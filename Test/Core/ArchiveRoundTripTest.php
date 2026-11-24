<?php
use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveReader;
use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveWriter;
use Kanboard\Plugin\Lifeboat\Core\Archive\EntryPolicy;
use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PHPUnit\Framework\TestCase;

/**
 * The decrypted archive: manifest.json (written last), tables/<name>.jsonl.gz, files/<path>. The writer's
 * per-table sha256 is TableHasher's digest; the reader streams rows and files back under the policy's caps.
 */
class ArchiveRoundTripTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lifeboat-archive-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        mkdir($this->dir.'/tmp', 0700);
        mkdir($this->dir.'/src/tasks/12', 0700, true);
        mkdir($this->dir.'/stage', 0700);
        mkdir($this->dir.'/outside', 0700);
    }

    protected function tearDown(): void
    {
        self::rmTree($this->dir);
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

    private static function col(bool $int = false, ?string $float = null): array
    {
        return ['type' => 'x', 'length' => null, 'nullable' => true, 'float' => $float, 'int' => $int];
    }

    private static function tasks(): TableInfo
    {
        return new TableInfo('tasks', [
            'id' => self::col(int: true),
            'title' => self::col(),
            'time_spent' => self::col(float: 'double'),
            'score' => self::col(float: 'single'),
        ], ['id'], [], [], true, null);
    }

    private static function empty(): TableInfo
    {
        return new TableInfo('links', ['id' => self::col(int: true)], ['id'], [], [], true, null);
    }

    /** @return list<array<string, int|string|null>> */
    private static function taskRows(): array
    {
        $raw = [
            ['id' => 1, 'title' => 'Ünïcode / "quoted"', 'time_spent' => 0.1, 'score' => 0.1],
            ['id' => 2, 'title' => null, 'time_spent' => '2.5', 'score' => null],
            ['id' => PHP_INT_MAX, 'title' => "line\nbreak", 'time_spent' => 0, 'score' => -0.0],
        ];
        return array_map(fn (array $r) => Normaliser::row($r, self::tasks()), $raw);
    }

    private function writeArchive(): array
    {
        file_put_contents($this->dir.'/src/tasks/12/abc', 'attachment bytes');
        file_put_contents($this->dir.'/src/top', str_repeat('z', 100000));
        $zip = $this->dir.'/tmp/plain.zip';
        $w = ArchiveWriter::open($zip);
        $tasks = $w->addTable('tasks', self::tasks(), self::taskRows());
        $links = $w->addTable('links', self::empty(), []);
        $w->addFile('tasks/12/abc', $this->dir.'/src/tasks/12/abc');
        $w->addFile('top', $this->dir.'/src/top');
        $m = new Manifest(
            archiveId: '0123456789abcdef0123456789abcdef',
            createdAt: 1763600000,
            kanboardVersion: '1.2.47',
            sourceEngine: 'sqlite',
            plugins: [['name' => 'Lifeboat', 'version' => '0.1.0', 'has_tables' => true]],
            tables: [
                ['name' => 'tasks', 'rows' => $tasks['rows'], 'sha256' => $tasks['sha256'], 'columns' => ['id', 'title', 'time_spent', 'score'], 'float_precision' => ['time_spent' => 'double', 'score' => 'single']],
                ['name' => 'links', 'rows' => 0, 'sha256' => $links['sha256'], 'columns' => ['id'], 'float_precision' => []],
            ],
            files: $w->files(),
            includesFiles: true,
        );
        $w->finish($m);

        return [$zip, $m, $tasks, $links];
    }

    private static function assertCode(string $code, callable $fn, ?string $rule = null): void
    {
        try {
            $fn();
        } catch (LifeboatException $e) {
            self::assertSame($code, $e->code(), json_encode($e->context()));
            if ($rule !== null) {
                self::assertSame($rule, $e->context()['rule'] ?? null);
            }
            return;
        }
        self::fail('Expected '.$code.($rule ? ' ('.$rule.')' : ''));
    }

    private static function manifestArray(array $tables = [], array $files = []): array
    {
        return [
            'format' => 1, 'archive_id' => '0123456789abcdef0123456789abcdef', 'created_at' => 1, 'kanboard_version' => '1.2.47',
            'source_engine' => 'mysql', 'plugins' => [], 'tables' => $tables, 'files' => $files,
            'includes_files' => $files !== [],
        ];
    }

    private static function tableEntry(string $name, int $rows, string $plain): array
    {
        return ['name' => $name, 'rows' => $rows, 'sha256' => hash('sha256', $plain), 'columns' => ['a'], 'float_precision' => []];
    }

    /** A hand-built zip: $entries name => bytes, manifest.json added last unless it is in $entries. */
    private function craft(array $entries, ?array $manifest = null): string
    {
        $path = $this->dir.'/tmp/'.bin2hex(random_bytes(4)).'.zip';
        $z = new ZipArchive();
        $z->open($path, ZipArchive::CREATE);
        foreach ($entries as $name => $bytes) {
            $z->addFromString($name, $bytes);
            if (str_starts_with($name, 'tables/')) {
                $z->setCompressionName($name, ZipArchive::CM_STORE);
            }
        }
        if ($manifest !== null) {
            $z->addFromString('manifest.json', json_encode($manifest));
        }
        $z->close();
        return $path;
    }

    private function oneTable(string $plain, int $rows = 1, ?string $gz = null): string
    {
        return $this->craft(['tables/t.jsonl.gz' => $gz ?? gzencode($plain)], self::manifestArray([self::tableEntry('t', $rows, $plain)]));
    }

    public function testRoundTripManifestTablesFiles(): void
    {
        [$zip, $m, $tasks, $links] = $this->writeArchive();

        // The writer's digest is TableHasher's, over the manifest's columns and float precision.
        $this->assertSame(3, $tasks['rows']);
        $this->assertSame(TableHasher::hash(self::taskRows(), ['id', 'title', 'time_spent', 'score'], ['time_spent' => 'double', 'score' => 'single']), $tasks['sha256']);
        $this->assertSame(['rows' => 0, 'sha256' => hash('sha256', '')], $links);
        $this->assertSame([
            ['path' => 'tasks/12/abc', 'size' => 16, 'sha256' => hash('sha256', 'attachment bytes')],
            ['path' => 'top', 'size' => 100000, 'sha256' => hash('sha256', str_repeat('z', 100000))],
        ], $m->files);

        // Plaintext zip is private; table temp files are gone; manifest is the last entry.
        $this->assertSame(0600, fileperms($zip) & 0777);
        $this->assertSame(['.', '..', 'plain.zip'], scandir($this->dir.'/tmp'));
        $z = new ZipArchive();
        $z->open($zip, ZipArchive::RDONLY);
        $this->assertSame('manifest.json', $z->getNameIndex($z->numFiles - 1));
        $z->close();

        $r = ArchiveReader::open($zip, new EntryPolicy());
        $this->assertEquals($m, $r->manifest());
        $this->assertSame($m->toArray(), $r->manifest()->toArray());
        $this->assertSame(self::taskRows(), iterator_to_array($r->rows('tasks'), false));
        $this->assertSame([], iterator_to_array($r->rows('links'), false));

        $r->extractFile('tasks/12/abc', $this->dir.'/stage');
        $r->extractFile('top', $this->dir.'/stage');
        $this->assertSame('attachment bytes', file_get_contents($this->dir.'/stage/tasks/12/abc'));
        $this->assertSame(str_repeat('z', 100000), file_get_contents($this->dir.'/stage/top'));
        $this->assertSame(0600, fileperms($this->dir.'/stage/top') & 0777);
        $this->assertSame(0700, fileperms($this->dir.'/stage/tasks/12') & 0777);
        $this->assertSame(['.', '..', 'abc'], scandir($this->dir.'/stage/tasks/12'));
        $r->close();
    }

    public function testManifestRoundTripsThroughArray(): void
    {
        [, $m] = $this->writeArchive();
        $this->assertEquals($m, Manifest::fromArray($m->toArray()));
        $this->assertSame(['format', 'archive_id', 'created_at', 'kanboard_version', 'source_engine', 'plugins', 'tables', 'files', 'includes_files'], array_keys($m->toArray()));
        $this->assertSame(1, $m->toArray()['format']);
    }

    public function testUnknownManifestKeyRejected(): void
    {
        $valid = self::manifestArray([self::tableEntry('t', 1, "x\n")], [['path' => 'a', 'size' => 1, 'sha256' => hash('sha256', 'a')]]);
        Manifest::fromArray($valid);

        $bad = [
            'unknown top key' => $valid + ['extra' => 1],
            'missing top key' => array_diff_key($valid, ['source_engine' => 1]),
            'unknown table key' => array_replace($valid, ['tables' => [$valid['tables'][0] + ['x' => 1]]]),
            'missing table key' => array_replace($valid, ['tables' => [array_diff_key($valid['tables'][0], ['sha256' => 1])]]),
            'unknown file key' => array_replace($valid, ['files' => [$valid['files'][0] + ['mode' => 0777]]]),
            'unknown plugin key' => array_replace($valid, ['plugins' => [['name' => 'A', 'version' => '1', 'has_tables' => false, 'x' => 1]]]),
            'format 2' => array_replace($valid, ['format' => 2]),
            'format string' => array_replace($valid, ['format' => '1']),
            'created_at string' => array_replace($valid, ['created_at' => '1']),
            'engine' => array_replace($valid, ['source_engine' => 'oracle']),
            'table name' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['name' => '../x'])]]),
            'duplicate table' => array_replace($valid, ['tables' => [$valid['tables'][0], $valid['tables'][0]]]),
            'negative rows' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['rows' => -1])]]),
            'sha256' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['sha256' => 'XYZ'])]]),
            'precision' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['float_precision' => ['a' => 'half']])]]),
            'precision column' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['float_precision' => ['b' => 'single']])]]),
            'columns not a list' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['columns' => ['x' => 'a']])]]),
            'duplicate file' => array_replace($valid, ['files' => [$valid['files'][0], $valid['files'][0]]]),
            'files without includes_files' => array_replace($valid, ['includes_files' => false]),
            'tables not a list' => array_replace($valid, ['tables' => ['t' => $valid['tables'][0]]]),
            'archive_id 16 hex' => array_replace($valid, ['archive_id' => 'abcdef0123456789']),
            'archive_id 64 hex' => array_replace($valid, ['archive_id' => str_repeat('a', 64)]),
            'archive_id upper' => array_replace($valid, ['archive_id' => str_repeat('A', 32)]),
            'column injection' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['columns' => ['id"; DROP TABLE users; --']])]]),
            'column newline' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['columns' => ["a\nb"]])]]),
            'column space' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['columns' => ['a b']])]]),
            'column too long' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['columns' => [str_repeat('a', 65)]])]]),
            'plugin name' => array_replace($valid, ['plugins' => [['name' => '../A', 'version' => '1', 'has_tables' => false]]]),
            'plugin name too long' => array_replace($valid, ['plugins' => [['name' => str_repeat('A', 65), 'version' => '1', 'has_tables' => false]]]),
            'plugin version control' => array_replace($valid, ['plugins' => [['name' => 'A', 'version' => "1\n", 'has_tables' => false]]]),
            'duplicate plugin' => array_replace($valid, ['plugins' => [['name' => 'A', 'version' => '1', 'has_tables' => false], ['name' => 'A', 'version' => '2', 'has_tables' => false]]]),
            'kanboard_version control' => array_replace($valid, ['kanboard_version' => "1.2.47\0"]),
            'kanboard_version too long' => array_replace($valid, ['kanboard_version' => str_repeat('1', 33)]),
            'sha256 trailing newline' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['sha256' => hash('sha256', 'x')."\n"])]]),
            'column trailing newline' => array_replace($valid, ['tables' => [array_replace($valid['tables'][0], ['columns' => ["a\n"]])]]),
            'archive_id trailing newline' => array_replace($valid, ['archive_id' => str_repeat('a', 32)."\n"]),
            'kanboard_version non-ascii' => array_replace($valid, ['kanboard_version' => "1.2.\u{e9}"]),
        ];
        // Mixed-case identifiers are fine (plugin tables, Postgres quoted names): only the character set is fixed.
        Manifest::fromArray(array_replace($valid, [
            'tables' => [array_replace($valid['tables'][0], ['columns' => ['Id_2', str_repeat('a', 64)]])],
            'plugins' => [['name' => 'TimeReport', 'version' => '1.7.1', 'has_tables' => true], ['name' => 'Ai_Connector2', 'version' => '1.2.0-rc.1', 'has_tables' => false]],
        ]));
        foreach ($bad as $label => $array) {
            try {
                Manifest::fromArray($array);
                $this->fail('Accepted: '.$label);
            } catch (LifeboatException $e) {
                $this->assertSame('archive_invalid', $e->code(), $label);
            }
        }
    }

    public function testReaderRejectsUnknownManifestKey(): void
    {
        $path = $this->craft([], self::manifestArray() + ['comment' => 'hi']);
        self::assertCode('archive_invalid', fn () => ArchiveReader::open($path, new EntryPolicy()));
    }

    public function testZipBombLineCap(): void
    {
        // 17 MiB on one line compresses to a few KiB; the 16 MiB line cap stops it before it is decoded.
        $plain = '{"a":"'.str_repeat('a', 17 * 1024 * 1024).'"}'."\n";
        $path = $this->oneTable($plain);
        $r = ArchiveReader::open($path, new EntryPolicy());

        self::assertCode('archive_invalid', fn () => iterator_to_array($r->rows('t')), 'line');
    }

    public function testLineCapOverridableAndExact(): void
    {
        $plain = '{"a":"bcd"}'."\n";   // 11 bytes before the newline
        (fn () => iterator_to_array(ArchiveReader::open($this->oneTable($plain), new EntryPolicy(maxLineBytes: 11))->rows('t')))();
        $r = ArchiveReader::open($this->oneTable($plain), new EntryPolicy(maxLineBytes: 10));
        self::assertCode('archive_invalid', fn () => iterator_to_array($r->rows('t')), 'line');
    }

    public function testTableDecompressedCap(): void
    {
        $plain = str_repeat('{"a":1}'."\n", 20);   // 160 bytes
        $r = ArchiveReader::open($this->oneTable($plain, 20), new EntryPolicy(maxTableBytes: 159));
        self::assertCode('archive_invalid', fn () => iterator_to_array($r->rows('t')), 'table_size');
        $this->assertCount(20, iterator_to_array(ArchiveReader::open($this->oneTable($plain, 20), new EntryPolicy(maxTableBytes: 160))->rows('t')));
    }

    public function testTotalDecompressedCap(): void
    {
        // The total counts every byte the reader inflates: manifest, rows and files together.
        [$zip] = $this->writeArchive();
        $r = ArchiveReader::open($zip, new EntryPolicy(maxTotalBytes: 2000));
        iterator_to_array($r->rows('tasks'));
        self::assertCode('archive_invalid', fn () => $r->extractFile('top', $this->dir.'/stage'), 'total_size');
        $this->assertFileDoesNotExist($this->dir.'/stage/top');
    }

    public static function badRows(): array
    {
        return [
            'bad json' => ['{"a":1'],
            'list' => ['[1,2]'],
            'scalar' => ['1'],
            'empty line' => [''],
            'nested' => ['{"a":{"b":1}}'],
            'float value' => ['{"a":1.5}'],
            'bool value' => ['{"a":true}'],
            'int overflow becomes float' => ['{"a":99999999999999999999}'],
        ];
    }

    /** @dataProvider badRows */
    public function testRowMustBeAFlatObjectOfNormalisedValues(string $line): void
    {
        $r = ArchiveReader::open($this->oneTable($line."\n"), new EntryPolicy());
        self::assertCode('archive_invalid', fn () => iterator_to_array($r->rows('t')));
    }

    public function testRowKeysMustBeExactlyTheManifestColumns(): void
    {
        // Rows feed prepared INSERTs keyed by column name: a key the manifest doesn't list never gets through.
        $cases = [
            'foreign key' => '{"evil; DROP TABLE x":1,"zzz":"q"}',
            'extra key' => '{"a":1,"b":2}',
            'missing key' => '{}',
            'other key' => '{"b":1}',
        ];
        foreach ($cases as $label => $line) {
            $r = ArchiveReader::open($this->oneTable($line."\n"), new EntryPolicy());
            try {
                iterator_to_array($r->rows('t'));
                $this->fail('Accepted: '.$label);
            } catch (LifeboatException $e) {
                $this->assertSame('archive_invalid', $e->code(), $label);
                $this->assertSame('columns', $e->context()['rule'] ?? null, $label);
            }
        }
    }

    /** A gzip body of $n empty stored deflate blocks (5 bytes each) that inflates to nothing. */
    private static function emptyBlockGzip(int $n): string
    {
        return "\x1f\x8b\x08\x00\x00\x00\x00\x00\x00\x03".str_repeat("\x00\x00\x00\xff\xff", $n)."\x03\x00".pack('V', 0).pack('V', 0);
    }

    public function testZipDeflatedTableEntryRefused(): void
    {
        // The writer stores tables (they are gzip already); a zip-deflated one would let a tiny zip feed an
        // unbounded gzip stream to inflate.
        $path = $this->craft(['tables/t.jsonl.gz' => self::emptyBlockGzip(200000)], self::manifestArray([self::tableEntry('t', 0, '')]));
        $z = new ZipArchive();
        $z->open($path);
        $z->setCompressionName('tables/t.jsonl.gz', ZipArchive::CM_DEFLATE);
        $z->close();
        $this->assertLessThan(100000, filesize($path));

        self::assertCode('archive_invalid', fn () => ArchiveReader::open($path, new EntryPolicy()), 'compression');
    }

    public function testCompressedTableBytesAreCounted(): void
    {
        // 1 MB of empty deflate blocks inflates to 0 bytes: the bytes fed to inflate count against the caps too.
        $gz = self::emptyBlockGzip(200000);
        $path = $this->craft(['tables/t.jsonl.gz' => $gz], self::manifestArray([self::tableEntry('t', 0, '')]));
        $z = new ZipArchive();
        $z->open($path);
        $z->setCompressionName('tables/t.jsonl.gz', ZipArchive::CM_STORE);
        $z->close();

        $this->assertSame([], iterator_to_array(ArchiveReader::open($path, new EntryPolicy())->rows('t')));
        $r = ArchiveReader::open($path, new EntryPolicy(maxTableBytes: 1024));
        self::assertCode('archive_invalid', fn () => iterator_to_array($r->rows('t')), 'table_size');
        $r = ArchiveReader::open($path, new EntryPolicy(maxTotalBytes: 4096));
        self::assertCode('archive_invalid', fn () => iterator_to_array($r->rows('t')), 'total_size');
    }

    public function testTruncatedGzipRejected(): void
    {
        $plain = str_repeat('{"a":"'.bin2hex(random_bytes(50)).'"}'."\n", 50);
        $gz = gzencode($plain);
        $r = ArchiveReader::open($this->oneTable($plain, 50, substr($gz, 0, -12)), new EntryPolicy());
        self::assertCode('archive_invalid', fn () => iterator_to_array($r->rows('t')), 'gzip');
    }

    public function testTrailingBytesAfterGzipRejected(): void
    {
        $plain = '{"a":1}'."\n";
        $r = ArchiveReader::open($this->oneTable($plain, 1, gzencode($plain).gzencode('{"a":2}'."\n")), new EntryPolicy());
        self::assertCode('archive_invalid', fn () => iterator_to_array($r->rows('t')), 'gzip');
    }

    public function testRowsDisagreeingWithManifestFailVerify(): void
    {
        $plain = '{"a":1}'."\n";
        $r = ArchiveReader::open($this->oneTable($plain, 2), new EntryPolicy());
        self::assertCode('verify_failed', fn () => iterator_to_array($r->rows('t')));

        $path = $this->craft(['tables/t.jsonl.gz' => gzencode($plain)], self::manifestArray([self::tableEntry('t', 1, '{"a":2}'."\n")]));
        self::assertCode('verify_failed', fn () => iterator_to_array(ArchiveReader::open($path, new EntryPolicy())->rows('t')));
    }

    public function testUnknownTableRefused(): void
    {
        $r = ArchiveReader::open($this->oneTable('{"a":1}'."\n"), new EntryPolicy());
        self::assertCode('archive_invalid', fn () => iterator_to_array($r->rows('users')));
        self::assertCode('archive_invalid', fn () => iterator_to_array($r->rows('../t')));
    }

    public function testEntriesMustMatchManifest(): void
    {
        $plain = '{"a":1}'."\n";
        $cases = [
            'no manifest' => $this->craft(['tables/t.jsonl.gz' => gzencode($plain)]),
            'unlisted table' => $this->craft(['tables/t.jsonl.gz' => gzencode($plain)], self::manifestArray()),
            'missing table' => $this->craft([], self::manifestArray([self::tableEntry('t', 1, $plain)])),
            'unlisted file' => $this->craft(['files/a' => 'a'], self::manifestArray()),
            'missing file' => $this->craft([], self::manifestArray([], [['path' => 'a', 'size' => 1, 'sha256' => hash('sha256', 'a')]])),
            'manifest not json' => $this->craft(['manifest.json' => '{']),
            'manifest not an object' => $this->craft(['manifest.json' => '[]']),
            'not a zip' => (function () {
                file_put_contents($this->dir.'/tmp/junk', 'not a zip');
                return $this->dir.'/tmp/junk';
            })(),
        ];
        foreach ($cases as $label => $path) {
            try {
                ArchiveReader::open($path, new EntryPolicy());
                $this->fail('Accepted: '.$label);
            } catch (LifeboatException $e) {
                $this->assertSame('archive_invalid', $e->code(), $label);
            }
        }
    }

    public function testNamesCheckedBeforeAnythingIsRead(): void
    {
        // A refused entry anywhere fails open() before the manifest is parsed, even when the manifest is broken.
        $path = $this->craft(['manifest.json' => '{', 'files/x.php' => '<?php']);
        self::assertCode('archive_invalid', fn () => ArchiveReader::open($path, new EntryPolicy()), 'executable');
    }

    public function testSymlinkEntryRefusedOnOpen(): void
    {
        $path = $this->craft(['files/a' => '/etc/passwd'], self::manifestArray([], [['path' => 'a', 'size' => 11, 'sha256' => hash('sha256', '/etc/passwd')]]));
        $z = new ZipArchive();
        $z->open($path);
        $z->setExternalAttributesName('files/a', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $z->close();
        self::assertCode('archive_invalid', fn () => ArchiveReader::open($path, new EntryPolicy()), 'type');
    }

    public function testExtractVerifiesSha256(): void
    {
        $path = $this->craft(['files/a' => 'evil'], self::manifestArray([], [['path' => 'a', 'size' => 4, 'sha256' => hash('sha256', 'good')]]));
        file_put_contents($this->dir.'/stage/a', 'old');
        $r = ArchiveReader::open($path, new EntryPolicy());

        self::assertCode('archive_invalid', fn () => $r->extractFile('a', $this->dir.'/stage'), 'sha256');
        $this->assertSame('old', file_get_contents($this->dir.'/stage/a'));
        $this->assertSame(['.', '..', 'a'], scandir($this->dir.'/stage'));
    }

    public function testExtractVerifiesSize(): void
    {
        // Longer than the manifest says: stopped at the declared size, never written past it.
        $path = $this->craft(['files/a' => 'goodbye'], self::manifestArray([], [['path' => 'a', 'size' => 4, 'sha256' => hash('sha256', 'good')]]));
        $r = ArchiveReader::open($path, new EntryPolicy());
        self::assertCode('archive_invalid', fn () => $r->extractFile('a', $this->dir.'/stage'), 'size');

        $path = $this->craft(['files/a' => 'go'], self::manifestArray([], [['path' => 'a', 'size' => 4, 'sha256' => hash('sha256', 'go')]]));
        $r = ArchiveReader::open($path, new EntryPolicy());
        self::assertCode('archive_invalid', fn () => $r->extractFile('a', $this->dir.'/stage'), 'size');
        $this->assertSame(['.', '..'], scandir($this->dir.'/stage'));
    }

    public function testExtractRefusesDestinationOutsideTheDirectory(): void
    {
        [$zip] = $this->writeArchive();
        // A symlink inside the staging directory pointing out of it.
        symlink($this->dir.'/outside', $this->dir.'/stage/tasks');
        $r = ArchiveReader::open($zip, new EntryPolicy());

        self::assertCode('archive_invalid', fn () => $r->extractFile('tasks/12/abc', $this->dir.'/stage'), 'destination');
        $this->assertSame(['.', '..'], scandir($this->dir.'/outside'));
    }

    public function testExtractRefusesAPathNotInTheManifest(): void
    {
        [$zip] = $this->writeArchive();
        $r = ArchiveReader::open($zip, new EntryPolicy());

        self::assertCode('archive_invalid', fn () => $r->extractFile('../outside/x', $this->dir.'/stage'), 'segment');
        self::assertCode('archive_invalid', fn () => $r->extractFile('tasks/12/other', $this->dir.'/stage'), 'unlisted');
    }

    public function testExtractReplacesAnExistingFileWhole(): void
    {
        // The staged file is a hardlink to a file outside; extraction renames a new inode into place, so the
        // outside file keeps its bytes.
        [$zip] = $this->writeArchive();
        file_put_contents($this->dir.'/outside/victim', 'precious');
        mkdir($this->dir.'/stage/tasks/12', 0700, true);
        link($this->dir.'/outside/victim', $this->dir.'/stage/tasks/12/abc');
        $r = ArchiveReader::open($zip, new EntryPolicy());
        $r->extractFile('tasks/12/abc', $this->dir.'/stage');

        $this->assertSame('attachment bytes', file_get_contents($this->dir.'/stage/tasks/12/abc'));
        $this->assertSame('precious', file_get_contents($this->dir.'/outside/victim'));
    }

    public function testExtractChecksFreeDisk(): void
    {
        [$zip] = $this->writeArchive();
        $seen = [];
        $r = ArchiveReader::open($zip, new EntryPolicy(freeBytes: function (string $dir) use (&$seen) {
            $seen[] = $dir;
            return 99999;
        }));

        self::assertCode('disk_space', fn () => $r->extractFile('top', $this->dir.'/stage'));
        $this->assertFileDoesNotExist($this->dir.'/stage/top');
        $this->assertSame([realpath($this->dir.'/stage')], $seen);
        $r->extractFile('tasks/12/abc', $this->dir.'/stage');
        $this->assertFileExists($this->dir.'/stage/tasks/12/abc');
    }

    public function testWriterRefusesExecutableAndSymlinkedFiles(): void
    {
        file_put_contents($this->dir.'/src/x.php', '<?php');
        symlink('/etc/passwd', $this->dir.'/src/link');
        $w = ArchiveWriter::open($this->dir.'/tmp/w.zip');

        self::assertCode('archive_invalid', fn () => $w->addFile('x.php', $this->dir.'/src/x.php'), 'executable');
        $this->expectException(InvalidArgumentException::class);
        $w->addFile('link', $this->dir.'/src/link');
    }

    public function testWriterRefusesAManifestThatDisagreesWithTheEntries(): void
    {
        $w = ArchiveWriter::open($this->dir.'/tmp/w.zip');
        $got = $w->addTable('links', self::empty(), [['id' => 1]]);
        $m = Manifest::fromArray(self::manifestArray([['name' => 'links', 'rows' => 2, 'sha256' => $got['sha256'], 'columns' => ['id'], 'float_precision' => []]]));

        try {
            $w->finish($m);
            $this->fail('finish accepted a manifest that disagrees');
        } catch (InvalidArgumentException) {
        }
        // An unfinished writer leaves nothing behind in tmp/: no table temp file, no partial plaintext zip.
        unset($w);
        $this->assertSame(['.', '..'], scandir($this->dir.'/tmp'));
    }

    public function testAttachmentChangedBeforeFinishIsCaught(): void
    {
        // ZipArchive reads the file at close(), after addFile() recorded its size and hash: a change in between
        // must not produce an archive whose bytes disagree with its manifest.
        file_put_contents($this->dir.'/src/tasks/12/abc', 'attachment bytes');
        $zip = $this->dir.'/tmp/w.zip';
        $w = ArchiveWriter::open($zip);
        $w->addFile('tasks/12/abc', $this->dir.'/src/tasks/12/abc');
        file_put_contents($this->dir.'/src/tasks/12/abc', 'ATTACHMENT BYTES');
        $m = Manifest::fromArray(self::manifestArray([], $w->files()));

        try {
            $w->finish($m);
            $this->fail('finish accepted a changed attachment');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(LifeboatException::class, $e);
        }
        unset($w);
        $this->assertSame(['.', '..'], scandir($this->dir.'/tmp'));
    }

    public function testWriterRefusesCaseFoldDuplicateFile(): void
    {
        file_put_contents($this->dir.'/src/top', 'x');
        $w = ArchiveWriter::open($this->dir.'/tmp/w.zip');
        $w->addFile('a/B', $this->dir.'/src/top');
        $this->expectException(InvalidArgumentException::class);
        $w->addFile('A/b', $this->dir.'/src/top');
    }

    public function testAbortRemovesEverything(): void
    {
        $w = ArchiveWriter::open($this->dir.'/tmp/w.zip');
        $w->addTable('tasks', self::tasks(), self::taskRows());
        $w->abort();
        $this->assertSame(['.', '..'], scandir($this->dir.'/tmp'));
    }

    public function testInvalidUtf8InARowIsReportedByTable(): void
    {
        $w = ArchiveWriter::open($this->dir.'/tmp/w.zip');
        try {
            $w->addTable('links', self::empty(), [['id' => "\xff"]]);
            $this->fail('accepted invalid UTF-8');
        } catch (LifeboatException $e) {
            $this->assertSame('invalid_utf8', $e->code());
            $this->assertSame(['table' => 'links', 'row' => 1], $e->context());
        }
        $w->abort();
        $this->assertSame(['.', '..'], scandir($this->dir.'/tmp'));
    }
}
