<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Plugin;

/** mcp-tools.json against the suite's description rules, the handlers and plugin.json. */
class McpManifestTest extends LifeboatTestCase
{
    private function manifest(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    // Kills: a release that forgets the manifest, a handler renamed on one side only, or one nothing calls.
    public function testVersionAndHandlers(): void
    {
        $manifest = $this->manifest();
        $this->assertSame('Lifeboat', $manifest['plugin']);
        $this->assertSame(json_decode((string) file_get_contents(__DIR__.'/../plugin.json'), true)['version'], $manifest['version']);
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        $this->assertContainsOnlyInstancesOf(\Closure::class, $handlers);
        $used = array_merge(...array_map(fn (array $tool) => array_column($tool['actions'], 'handler'), $manifest['tools']));
        $this->assertSame(array_keys($handlers), $used);
        $this->assertArrayNotHasKey('mcpServerAfterResponse', array_flip($this->container->keys()), 'the plugin loads without McpServer');
    }

    // Kills: a name, title or description outside the limits MCP clients keep, or a tool a client cannot find by words.
    public function testDescriptionRules(): void
    {
        $words = [
            'lifeboat_backups' => ['Lifeboat', 'backup', 'stats', 'list', 'status', 'restor', 'link', 'App admins only', 'person'],
            'lifeboat_run' => ['Lifeboat', 'backup', 'Create', 'check', 'restor', 'app admins only', 'person'],
        ];
        $tools = $this->manifest()['tools'];
        $this->assertSame(array_keys($words), array_column($tools, 'name'));
        foreach ($tools as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/^lifeboat_[a-z_]{1,23}$/D', $name);
            $this->assertMatchesRegularExpression('/^[^\n_]{1,64}$/D', $tool['title']);
            $text = $tool['description'];
            $this->assertGreaterThanOrEqual(200, strlen($text), $name);
            $this->assertLessThanOrEqual(600, strlen($text), $name);
            $sentences = preg_split('/(?<=[.!?])\s+/', $text);
            $this->assertContains(count($sentences), [2, 3, 4, 5], $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertStringNotContainsString("\u{2014}", $text);
            foreach ($words[$name] as $word) {
                $this->assertStringContainsString($word, $text, $name);
            }
            $this->assertLessThanOrEqual(8, count($tool['actions']));
            $this->assertSame(['admin'], $tool['profiles']);
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), "$name.$argument");
            }
            // McpServer adds an action enum and a "Used by" sentence per argument: well under its own 5,000 bytes.
            $this->assertLessThan(3000, strlen(json_encode($tool['argumentSchemas'])), $name);
        }
    }

    // Kills: an argument declared but never described, or one no action takes.
    public function testEveryArgumentIsUsedAndDescribed(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $used = [];
            foreach ($tool['actions'] as $action) {
                $used = [...$used, ...$action['params']['required'], ...$action['params']['optional']];
            }
            $this->assertEqualsCanonicalizing(array_keys($tool['argumentSchemas']), array_unique($used), $tool['name']);
        }
    }

    // Kills: read tokens reaching the tool that starts runs, or a tool mislabelled for a host's approval rules.
    public function testOnlyTheReadsAreOpenToReadTokens(): void
    {
        [$read, $run] = $this->manifest()['tools'];
        $this->assertTrue($read['readTokens'] && $read['annotations']['readOnlyHint']);
        $this->assertArrayNotHasKey('readTokens', $run);
        $this->assertFalse($run['annotations']['readOnlyHint']);
    }
}
