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
            foreach (self::CORE_FORBIDDEN_TEXT as $needle) {
                $this->assertStringNotContainsString($needle, $src, "$rel references $needle");
            }
        }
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
