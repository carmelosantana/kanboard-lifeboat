<?php

use PHPUnit\Framework\TestCase;

class HarborTokensTest extends TestCase
{
    private const KIT_TOKENS = ['destructive', 'success', 'warning', 'muted-foreground'];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokensFile = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokensFile)) {
            $tokens = $this->stripComments(file_get_contents($tokensFile));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~--'.$token.'\s*:~', $tokens);
            }
        }
        $css = $this->stripComments(file_get_contents(__DIR__.'/../Assets/css/lifeboat.css'));
        $this->assertDoesNotMatchRegularExpression('~var\(\s*--[\w-]+\s*\)~', $css);
        $outsideVar = preg_replace('~var\(--(?:'.implode('|', self::KIT_TOKENS).')\s*,[^()]*(?:\([^()]*\)[^()]*)*\)~', 'var()', $css);
        $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i', $outsideVar);
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $root = __DIR__.'/../Template';
        $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        foreach ($templates as $template) {
            if ($template->getExtension() !== 'php') {
                continue;
            }
            $path = $template->getPathname();
            $source = file_get_contents($path);
            $this->assertDoesNotMatchRegularExpression('~\sstyle\s*=\s*(?!"--[\w-]+:\s*<\?=)~i', $source, $path);
            if ($path !== $root.'/maintenance.php') {
                $this->assertDoesNotMatchRegularExpression('~<style\b~i', $source, $path);
            }
        }
    }

    public function testMaintenancePageKeepsItsOwnStyles(): void
    {
        // The maintenance gate serves this standalone while Kanboard's database is being replaced.
        $source = file_get_contents(__DIR__.'/../Template/maintenance.php');
        $this->assertSame(1, preg_match_all('~<style\b~i', $source));
        $this->assertMatchesRegularExpression('~<style>\s*body\s*\{[^}]+\}.*</style>~s', $source);
    }

    private function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
