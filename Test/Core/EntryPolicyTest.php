<?php
use Kanboard\Plugin\Lifeboat\Core\Archive\EntryPolicy;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PHPUnit\Framework\TestCase;

/**
 * Which zip entries an import accepts: an allow-list of shapes (manifest.json, tables/<name>.jsonl.gz,
 * files/<normalised path>), then refusals by class. Each refused class names the rule it trips, so a test
 * fails if the class is let through or caught by the wrong rule.
 */
class EntryPolicyTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lifeboat-policy-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    private static function assertRefused(callable $fn, string $rule): void
    {
        try {
            $fn();
        } catch (LifeboatException $e) {
            self::assertSame('archive_invalid', $e->code());
            self::assertSame($rule, $e->context()['rule'] ?? null);
            return;
        }
        self::fail('Expected archive_invalid ('.$rule.')');
    }

    /** @param array<string, string> $entries name => bytes */
    private function zip(array $entries, ?callable $tweak = null): ZipArchive
    {
        $path = $this->dir.'/'.bin2hex(random_bytes(4)).'.zip';
        $z = new ZipArchive();
        $z->open($path, ZipArchive::CREATE);
        foreach ($entries as $name => $bytes) {
            str_ends_with($name, '/') ? $z->addEmptyDir(rtrim($name, '/')) : $z->addFromString($name, $bytes);
            if (str_starts_with($name, 'tables/') && !str_ends_with($name, '/')) {
                $z->setCompressionName($name, ZipArchive::CM_STORE);
            }
        }
        if ($tweak) {
            $tweak($z);
        }
        $z->close();
        $z = new ZipArchive();
        $z->open($path, ZipArchive::RDONLY);
        return $z;
    }

    public static function allowedNames(): array
    {
        return [
            ['manifest.json'],
            ['tables/users.jsonl.gz'],
            ['tables/task_has_links.jsonl.gz'],
            ['tables/'.str_repeat('a', 64).'.jsonl.gz'],
            ['files/tasks/12/0123456789abcdef0123456789abcdef01234567'],
            ['files/thumbnails/tasks/12/abc'],
            ['files/avatars/1/x y.png'],
            ['files/tasks/'],
            ['files/'],
            ['tables/'],
            ['files/'.str_repeat('a', 249)],
        ];
    }

    /** @dataProvider allowedNames */
    public function testAllowed(string $name): void
    {
        (new EntryPolicy())->check($name);
        $this->addToAssertionCount(1);
    }

    public static function refusedNames(): array
    {
        return [
            'parent segment' => ['files/../manifest.json', 'segment'],
            'parent segment deep' => ['files/tasks/../../x', 'segment'],
            'dot segment' => ['files/./x', 'segment'],
            'empty segment' => ['files//x', 'segment'],
            'bare files' => ['files', 'not_allowed'],
            'absolute' => ['/etc/passwd', 'absolute'],
            'absolute manifest' => ['/manifest.json', 'absolute'],
            'backslash' => ['files\\x', 'backslash'],
            'backslash traversal' => ['files/..\\..\\x', 'backslash'],
            'nul' => ["files/a\0.txt", 'control'],
            'newline' => ["files/a\nb", 'control'],
            'tab' => ["files/a\tb", 'control'],
            'del' => ["files/a\x7f", 'control'],
            'non-ascii (NFC/NFD forms could collide)' => ["files/cafe\u{301}", 'non_ascii'],
            'non-ascii composed' => ["files/caf\u{e9}", 'non_ascii'],
            'invalid utf-8' => ["files/\xff", 'non_ascii'],
            'too long' => ['files/'.str_repeat('a', 250), 'length'],
            'empty' => ['', 'length'],
            'unknown top level' => ['other/x', 'not_allowed'],
            'manifest variant' => ['manifest.json.bak', 'not_allowed'],
            'manifest dir' => ['manifest.json/', 'not_allowed'],
            'table not gz' => ['tables/users.jsonl', 'not_allowed'],
            'table upper case' => ['tables/Users.jsonl.gz', 'not_allowed'],
            'table dash' => ['tables/a-b.jsonl.gz', 'not_allowed'],
            'table name too long' => ['tables/'.str_repeat('a', 65).'.jsonl.gz', 'not_allowed'],
            'table nested' => ['tables/x/users.jsonl.gz', 'not_allowed'],
            'table dir nested' => ['tables/x/', 'not_allowed'],
            // Windows and some servers strip a trailing space or dot: "x.php " would become x.php.
            'trailing space' => ['files/x.php ', 'segment'],
            'trailing dot' => ['files/x.php.', 'segment'],
            'directory trailing dot' => ['files/dir./x', 'segment'],
            'directory trailing space' => ['files/dir /x', 'segment'],
        ];
    }

    /** @dataProvider refusedNames */
    public function testRefusedNameClass(string $name, string $rule): void
    {
        self::assertRefused(fn () => (new EntryPolicy())->check($name), $rule);
    }

    public function testExecutableExtensionsRefused(): void
    {
        $policy = new EntryPolicy();
        $names = [
            'files/x.php', 'files/x.phtml', 'files/x.phar', 'files/x.phps', 'files/x.cgi', 'files/x.pl', 'files/x.sh',
            'files/.htaccess', 'files/tasks/12/.htaccess', 'files/x.htaccess',
            'files/X.PHP', 'files/tasks/1/shell.Php',          // case
            'files/x.php.jpg', 'files/x.phtml.txt',             // a handler matching any extension segment
            'files/x.php5', 'files/x.pht', 'files/.user.ini',   // other PHP-run names
            'files/x.fcgi', 'files/x.py', 'files/x.jsp', 'files/x.jspx', 'files/x.asp', 'files/x.aspx', 'files/x.asa',
            'files/x.ashx', 'files/x.cfm', 'files/x.shtm', 'files/x.stm',   // other server handlers (codex review)
        ];
        foreach ($names as $name) {
            self::assertRefused(fn () => $policy->check($name), 'executable');
        }
        // Lookalikes that are not executable extensions stay allowed.
        foreach (['files/php', 'files/tasks/php/x', 'files/x.phpx', 'files/x.shx', 'files/xphp', 'files/a.pdf'] as $name) {
            $policy->check($name);
        }
        $this->addToAssertionCount(1);
    }

    public function testZipNamesValidatedInOrder(): void
    {
        $z = $this->zip(['manifest.json' => '{}', 'tables/t.jsonl.gz' => 'x', 'files/a/b' => 'y', 'files/a/' => '']);

        $this->assertSame(['manifest.json', 'tables/t.jsonl.gz', 'files/a/b', 'files/a/'], (new EntryPolicy())->checkZip($z));
    }

    public function testZipNameRefused(): void
    {
        $z = $this->zip(['manifest.json' => '{}', 'files/x.php' => '<?php']);
        self::assertRefused(fn () => (new EntryPolicy())->checkZip($z), 'executable');
    }

    public function testSymlinkEntryRefused(): void
    {
        $z = $this->zip(['files/link' => '/etc/passwd'], function (ZipArchive $z): void {
            $z->setExternalAttributesName('files/link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        });
        self::assertRefused(fn () => (new EntryPolicy())->checkZip($z), 'type');
    }

    public static function specialModes(): array
    {
        return [
            'char device' => [0020644],
            'block device' => [0060644],
            'fifo' => [0010644],
            'socket' => [0140644],
            'directory bits on a file name' => [0040755],
        ];
    }

    /** @dataProvider specialModes */
    public function testSpecialEntryTypesRefused(int $mode): void
    {
        $z = $this->zip(['files/dev' => ''], function (ZipArchive $z) use ($mode): void {
            $z->setExternalAttributesName('files/dev', ZipArchive::OPSYS_UNIX, $mode << 16);
        });
        self::assertRefused(fn () => (new EntryPolicy())->checkZip($z), 'type');
    }

    public function testRegularBitsOnADirectoryNameRefused(): void
    {
        $z = $this->zip(['files/d/' => ''], function (ZipArchive $z): void {
            $z->setExternalAttributesName('files/d/', ZipArchive::OPSYS_UNIX, 0100644 << 16);
        });
        self::assertRefused(fn () => (new EntryPolicy())->checkZip($z), 'type');
    }

    public function testNonUnixAttributesCarryNoTypeAndPass(): void
    {
        $z = $this->zip(['files/a' => 'x'], function (ZipArchive $z): void {
            $z->setExternalAttributesName('files/a', ZipArchive::OPSYS_DOS, 0x20);
        });
        $this->assertSame(['files/a'], (new EntryPolicy())->checkZip($z));
    }

    public function testCaseCollisionRefused(): void
    {
        $z = $this->zip(['files/tasks/1/ABC' => 'x', 'files/tasks/1/abc' => 'y']);
        self::assertRefused(fn () => (new EntryPolicy())->checkZip($z), 'collision');
    }

    public function testDirectoryAndFileCollisionRefused(): void
    {
        // "files/a" as a file and "files/A/" as a directory would land on one path on a case-folding disk.
        $z = $this->zip(['files/a' => 'x', 'files/A/' => '']);
        self::assertRefused(fn () => (new EntryPolicy())->checkZip($z), 'collision');
    }

    public function testFileThatIsAlsoADirectoryRefused(): void
    {
        // "files/a" as a file and "files/a/b" need "a" to be both a file and a directory.
        foreach ([['files/a' => 'x', 'files/a/b' => 'y'], ['files/A/b' => 'y', 'files/a' => 'x']] as $entries) {
            $z = $this->zip($entries);
            self::assertRefused(fn () => (new EntryPolicy())->checkZip($z), 'collision');
        }
        // A directory entry with its own children is fine.
        $this->assertSame(['files/a/', 'files/a/b'], (new EntryPolicy())->checkZip($this->zip(['files/a/' => '', 'files/a/b' => 'y'])));
    }

    public function testTableEntryMustBeStored(): void
    {
        $z = $this->zip(['tables/t.jsonl.gz' => str_repeat('x', 1000)], function (ZipArchive $z): void {
            $z->setCompressionName('tables/t.jsonl.gz', ZipArchive::CM_DEFLATE);
        });
        self::assertRefused(fn () => (new EntryPolicy())->checkZip($z), 'compression');

        $z = $this->zip(['tables/t.jsonl.gz' => str_repeat('x', 1000)], function (ZipArchive $z): void {
            $z->setCompressionName('tables/t.jsonl.gz', ZipArchive::CM_STORE);
        });
        $this->assertSame(['tables/t.jsonl.gz'], (new EntryPolicy())->checkZip($z));
    }

    public function testEntryCountCap(): void
    {
        $z = $this->zip(['files/a' => '1', 'files/b' => '2', 'files/c' => '3']);
        (new EntryPolicy(maxEntries: 3))->checkZip($z);
        self::assertRefused(fn () => (new EntryPolicy(maxEntries: 2))->checkZip($z), 'count');
    }

    public function testPathLengthCapOverridable(): void
    {
        (new EntryPolicy(maxPathBytes: 7))->check('files/a');
        self::assertRefused(fn () => (new EntryPolicy(maxPathBytes: 7))->check('files/ab'), 'length');
    }

    public function testEncryptedEntryRefused(): void
    {
        $z = $this->zip(['files/a' => 'x'], function (ZipArchive $z): void {
            $z->setEncryptionName('files/a', ZipArchive::EM_AES_256, 'pw');
        });
        self::assertRefused(fn () => (new EntryPolicy())->checkZip($z), 'encrypted');
    }

    public function testDefaults(): void
    {
        $p = new EntryPolicy();

        $this->assertSame(200000, $p->maxEntries);
        $this->assertSame(255, $p->maxPathBytes);
        $this->assertSame(50 * 1024 ** 3, $p->maxTotalBytes);
        $this->assertSame(10 * 1024 ** 3, $p->maxTableBytes);
        $this->assertSame(16 * 1024 ** 2, $p->maxLineBytes);
    }
}
