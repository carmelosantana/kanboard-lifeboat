<?php
use PHPUnit\Framework\TestCase;

// Core/ is vendored unchanged by the future triage tool, so it may depend on PDO and PHP extensions only.
// The glue passes paths, PDO handles and versions in.
class CoreIsolationTest extends TestCase
{
    private const ROOT = __DIR__.'/..';

    // A Kanboard\ name outside Lifeboat's own Core namespace, then the Kanboard-only symbols.
    private const CORE_FORBIDDEN_REGEX = '/\\\\?Kanboard\\\\(?!Plugin\\\\Lifeboat\\\\Core)/';
    private const CORE_FORBIDDEN_TEXT = ['PicoDb', '$this->container', 'DATA_DIR', 'FILES_DIR', 'DB_DRIVER', 'APP_VERSION'];

    // The one exception, matched as the exact line: TargetSchemaBuilder defines a namespaced driver constant inside
    // each cached schema copy's own namespace (Kanboard's Migration.php reads it unqualified, so the copy sees the
    // target's engine, not the process's). It defines a new constant there and never reads Kanboard's global one; any
    // other mention of the name in Core, that file included, still fails.
    private const CORE_ALLOWED_LINES = [
        'Core/Schema/TargetSchemaBuilder.php' => ["        defined(\$name.'\\\\DB_DRIVER') || define(\$name.'\\\\DB_DRIVER', \$engine);"],
        // ConfigLines prints the name for the admin's config.php (ruling R41); it never reads the constant.
        'Core/ConfigLines.php' => ["    private const DRIVER_NAME = 'DB_DRIVER';"],
    ];

    // Global functions the plugin never calls (spec Security rules; the plan's Global Constraints).
    private const FORBIDDEN_CALLS = ['unserialize', 'eval', 'exec', 'proc_open', 'shell_exec', 'system', 'passthru', 'pcntl_exec', 'popen'];

    /** @return list<string> every *.php under $dir, recursively. */
    private static function phpFiles(string $dir): array
    {
        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $path = $file->getPathname();
            if (str_ends_with($path, '.php') && !str_contains($path, DIRECTORY_SEPARATOR.'.git'.DIRECTORY_SEPARATOR)) {
                $files[] = $path;
            }
        }
        sort($files);
        return $files;
    }

    /**
     * Calls to FORBIDDEN_CALLS in PHP source, found with the tokenizer rather than a text grep: a name is a call
     * when the next significant token is "(" and the previous one is not "->", "?->", "::", "function", "new"
     * or "const". So `exec(` and `\exec(` count, while `$pdo->exec(` (PDO::exec), `curl_exec(` (a different
     * name), and the words in comments or strings (this file's own needles) do not. eval is a language
     * construct (T_EVAL) and the backtick operator is shell_exec, so both always count.
     *
     * @return list<string> "name:line" per hit
     */
    public static function forbiddenCalls(string $source): array
    {
        $hits = [];
        $tokens = array_values(array_filter(
            PhpToken::tokenize($source),
            fn (PhpToken $t) => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])
        ));
        foreach ($tokens as $i => $t) {
            if ($t->is(T_EVAL)) {
                $hits[] = 'eval:'.$t->line;
                continue;
            }
            if ($t->text === '`') {
                $hits[] = 'backtick:'.$t->line;
                continue;
            }
            if (!$t->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $name = strtolower(ltrim($t->text, '\\'));
            if (!in_array($name, self::FORBIDDEN_CALLS, true) || ($tokens[$i + 1]->text ?? '') !== '(') {
                continue;
            }
            $prev = $tokens[$i - 1] ?? null;
            if ($prev !== null && $prev->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST])) {
                continue;
            }
            $hits[] = $name.':'.$t->line;
        }
        return $hits;
    }

    public function testCoreHasNoKanboardReferences(): void
    {
        $files = self::phpFiles(self::ROOT.'/Core');
        $this->assertNotEmpty($files, 'Core/ has PHP files to check');
        foreach ($files as $file) {
            $src = file_get_contents($file);
            $rel = substr($file, strlen(self::ROOT) + 1);
            $this->assertDoesNotMatchRegularExpression(self::CORE_FORBIDDEN_REGEX, $src, "$rel references Kanboard");
            $this->assertSame([], self::forbiddenText($rel, $src), "$rel references a Kanboard-only symbol");
        }
    }

    /**
     * CORE_FORBIDDEN_TEXT needles in $src, after dropping the exact lines CORE_ALLOWED_LINES grants $rel.
     *
     * @return list<string>
     */
    public static function forbiddenText(string $rel, string $src): array
    {
        $lines = array_filter(explode("\n", $src), fn (string $line) => !in_array($line, self::CORE_ALLOWED_LINES[$rel] ?? [], true));
        $kept = implode("\n", $lines);

        return array_values(array_filter(self::CORE_FORBIDDEN_TEXT, fn (string $needle) => str_contains($kept, $needle)));
    }

    public function testDriverConstantAllowanceIsNarrow(): void
    {
        $rel = 'Core/Schema/TargetSchemaBuilder.php';
        $allowed = self::CORE_ALLOWED_LINES[$rel][0];
        $this->assertSame([], self::forbiddenText($rel, "<?php\n$allowed\n"));
        // A read of the global constant, the same define elsewhere, or the line in another file all still fail.
        $this->assertSame(['DB_DRIVER'], self::forbiddenText($rel, "<?php\n$allowed\n        if (DB_DRIVER === 'mysql') {}\n"));
        $this->assertSame(['DB_DRIVER'], self::forbiddenText($rel, "<?php\n        define(\$name.'\\\\DB_DRIVER', DB_DRIVER);\n"));
        $this->assertSame(['DB_DRIVER'], self::forbiddenText($rel, "<?php\n// see DB_DRIVER\n$allowed\n"));
        $this->assertSame(['DB_DRIVER'], self::forbiddenText('Core/Copy/RowCopier.php', "<?php\n$allowed\n"));
        $this->assertStringContainsString('DB_DRIVER', file_get_contents(self::ROOT.'/'.$rel), 'the allowance is in use');
    }

    public function testCoreRuleAllowsOwnNamespace(): void
    {
        $this->assertDoesNotMatchRegularExpression(self::CORE_FORBIDDEN_REGEX, "namespace Kanboard\\Plugin\\Lifeboat\\Core;\nuse Kanboard\\Plugin\\Lifeboat\\Core\\Archive\\Manifest;");
        $this->assertMatchesRegularExpression(self::CORE_FORBIDDEN_REGEX, 'use Kanboard\\Core\\Base;');
        $this->assertMatchesRegularExpression(self::CORE_FORBIDDEN_REGEX, 'new \\Kanboard\\Plugin\\Lifeboat\\Model\\Archives()');
    }

    public function testNoForbiddenCalls(): void
    {
        $files = self::phpFiles(self::ROOT);
        $this->assertContains(realpath(__FILE__), array_map('realpath', $files), 'the scan covers Test/ too');
        foreach ($files as $file) {
            $rel = substr($file, strlen(self::ROOT) + 1);
            $this->assertSame([], self::forbiddenCalls(file_get_contents($file)), "$rel calls a forbidden function");
        }
    }

    public function testScannerTellsCallsFromLookalikes(): void
    {
        $flagged = [
            '<?php exec("ls");' => ['exec:1'],
            '<?php \\exec("ls");' => ['exec:1'],
            '<?php SYSTEM ("ls");' => ['system:1'],
            '<?php $x = unserialize($s);' => ['unserialize:1'],
            '<?php eval($code);' => ['eval:1'],
            '<?php shell_exec("ls"); passthru("ls"); proc_open("ls", [], $p);' => ['shell_exec:1', 'passthru:1', 'proc_open:1'],
            '<?php $out = `ls`;' => ['backtick:1', 'backtick:1'],
            '<?php pcntl_exec("/bin/sh", []); $h = popen("ls", "r");' => ['pcntl_exec:1', 'popen:1'],
        ];
        foreach ($flagged as $src => $expected) {
            $this->assertSame($expected, self::forbiddenCalls($src), $src);
        }

        $clean = [
            '<?php $pdo->exec("CREATE TABLE t (id INT)");',
            '<?php $pdo?->exec("x");',
            '<?php curl_exec($ch);',
            '<?php Foo::exec("x");',
            '<?php class A { public function exec($s) {} }',
            '<?php // exec("ls") in a comment',
            '<?php $s = "exec(\'ls\')";',
            '<?php $systemInfo = php_uname();',
        ];
        foreach ($clean as $src) {
            $this->assertSame([], self::forbiddenCalls($src), $src);
        }
    }
}
