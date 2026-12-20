<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\Lifeboat\Plugin;

// plugin.json is the only place the version lives; getPluginVersion() reads it, the release tag must match it.
class PluginVersionTest extends Base
{
    public function testVersionsAgree(): void
    {
        $json = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        $plugin = new Plugin($this->container);

        $this->assertSame('0.4.1', $json['version']);
        $this->assertSame($json['version'], $plugin->getPluginVersion());
        $this->assertSame('Lifeboat', $json['name']);
        $this->assertSame($json['name'], $plugin->getPluginName());
        $this->assertSame('>=1.2.47', $json['kanboard_version']);
        $this->assertSame($json['kanboard_version'], $plugin->getCompatibleVersion());
        $this->assertSame('>=8.4', $json['php_version']);
        $this->assertSame('MIT', $json['license']);
        $this->assertSame('https://github.com/carmelosantana/kanboard-lifeboat', $json['homepage']);
        $this->assertSame($json['homepage'], $plugin->getPluginHomepage());
        $this->assertSame([], $json['requires']);
        $this->assertSame([
            [
                'plugin' => 'Harbor',
                'min_version' => '2.3.0',
                'reason' => 'Styles the Lifeboat admin tools with the settings kit and theme tokens.',
            ],
            [
                'plugin' => 'McpServer',
                'min_version' => '0.7.0',
                'reason' => 'Lets agents create and check backups. Restoring stays with a person.',
            ],
        ], $json['recommends']);
    }

    // Kills: a release with no changelog entry for its version, or a release workflow that skips the harness's
    // shared one (it checks the tag against plugin.json and keeps .git, .github, Test and docs out of the zip).
    public function testReleasePackaging(): void
    {
        $root = __DIR__.'/..';
        $version = json_decode(file_get_contents($root.'/plugin.json'), true)['version'];
        $this->assertMatchesRegularExpression('/^## '.preg_quote($version, '/').' — /m', (string) @file_get_contents($root.'/CHANGELOG.md'));
        $workflow = (string) @file_get_contents($root.'/.github/workflows/release.yml');
        $this->assertMatchesRegularExpression('#uses: carmelosantana/kanboard-plugin-ci/\.github/workflows/plugin-release\.yml@[0-9a-f]{40}#', $workflow);
        $this->assertStringContainsString('ship-docs: false', $workflow);
    }
}
