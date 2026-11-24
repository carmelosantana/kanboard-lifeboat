<?php
namespace Kanboard\Plugin\Lifeboat;

use Kanboard\Core\Plugin\Base;

class Plugin extends Base
{
    public function initialize(): void
    {
        // Container keys, routes and hooks arrive with the tasks that use them.
    }

    public function getPluginName(): string        { return 'Lifeboat'; }
    public function getPluginDescription(): string { return t('Encrypted backup and restore of the Kanboard database and attachments, and moves between SQLite, MySQL/MariaDB and Postgres.'); }
    public function getPluginAuthor(): string      { return 'Carmelo Santana'; }
    public function getPluginHomepage(): string    { return 'https://github.com/carmelosantana/kanboard-lifeboat'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }

    // The version lives only in plugin.json; the release workflow checks the tag against it.
    public function getPluginVersion(): string
    {
        static $version;

        return $version ??= (string) (json_decode((string) file_get_contents(__DIR__.'/plugin.json'), true)['version'] ?? '');
    }
}
