<?php
namespace Kanboard\Plugin\Lifeboat;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Lifeboat\Model\ArchiveModel;
use Kanboard\Plugin\Lifeboat\Model\BackupService;
use Kanboard\Plugin\Lifeboat\Model\Environment;
use Kanboard\Plugin\Lifeboat\Model\LogModel;
use Kanboard\Plugin\Lifeboat\Model\Paths;
use Kanboard\Plugin\Lifeboat\Model\SettingsModel;

class Plugin extends Base
{
    public function initialize(): void
    {
        // Routes and hooks arrive with the tasks that use them.
        $this->container['lifeboatEnv'] = fn ($c) => new Environment($c);
        $this->container['lifeboatPaths'] = fn ($c) => new Paths($c['lifeboatEnv']->dataDir().'/lifeboat');
        $this->container['lifeboatArchives'] = fn ($c) => new ArchiveModel($c);
        $this->container['lifeboatLog'] = fn ($c) => new LogModel($c);
        $this->container['lifeboatSettings'] = fn ($c) => new SettingsModel($c);
        $this->container['lifeboatBackup'] = fn ($c) => new BackupService($c);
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
