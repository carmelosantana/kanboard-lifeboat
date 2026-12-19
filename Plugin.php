<?php
namespace Kanboard\Plugin\Lifeboat;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lifeboat\Console\BackupCommand;
use Kanboard\Plugin\Lifeboat\Console\MigrateCommand;
use Kanboard\Plugin\Lifeboat\Console\RestoreCommand;
use Kanboard\Plugin\Lifeboat\Console\UnlockCommand;
use Kanboard\Plugin\Lifeboat\Model\ArchiveModel;
use Kanboard\Plugin\Lifeboat\Model\BackupService;
use Kanboard\Plugin\Lifeboat\Model\Environment;
use Kanboard\Plugin\Lifeboat\Model\ExposureCheck;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Model\LogModel;
use Kanboard\Plugin\Lifeboat\Model\McpBackups;
use Kanboard\Plugin\Lifeboat\Model\MoveService;
use Kanboard\Plugin\Lifeboat\Model\Paths;
use Kanboard\Plugin\Lifeboat\Model\Progress;
use Kanboard\Plugin\Lifeboat\Model\Reauth;
use Kanboard\Plugin\Lifeboat\Model\RestoreService;
use Kanboard\Plugin\Lifeboat\Model\RunStarter;
use Kanboard\Plugin\Lifeboat\Model\RunStatus;
use Kanboard\Plugin\Lifeboat\Model\SettingsModel;
use Kanboard\Plugin\Lifeboat\Subscriber\MaintenanceGate;

class Plugin extends Base
{
    public function initialize(): void
    {
        $this->container['lifeboatEnv'] = fn ($c) => new Environment($c);
        $this->container['lifeboatPaths'] = fn ($c) => new Paths($c['lifeboatEnv']->dataDir().'/lifeboat');
        $this->container['lifeboatArchives'] = fn ($c) => new ArchiveModel($c);
        $this->container['lifeboatLog'] = fn ($c) => new LogModel($c);
        $this->container['lifeboatSettings'] = fn ($c) => new SettingsModel($c);
        $this->container['lifeboatBackup'] = fn ($c) => new BackupService($c);
        $this->container['lifeboatLease'] = fn ($c) => new Lease($c);
        $this->container['lifeboatGate'] = fn ($c) => new MaintenanceGate($c);
        $this->container['lifeboatExposure'] = fn ($c) => new ExposureCheck($c);
        $this->container['lifeboatProgress'] = fn ($c) => new Progress($c['lifeboatPaths']);
        // Ruling R4: the pre-flight's files_in_webroot warning uses the (cached, R31) exposure check; a check that
        // could not get an answer is its own warning (null), never a pass.
        $this->container['lifeboatRestore'] = fn ($c) => new RestoreService(
            $c,
            static fn (): ?bool => match ($c['lifeboatExposure']->status()['state']) {
                ExposureCheck::SERVED => true,
                ExposureCheck::UNKNOWN => null,
                default => false,
            },
        );
        $this->container['lifeboatReauth'] = fn ($c) => new Reauth($c);
        $this->container['lifeboatMove'] = fn ($c) => new MoveService($c);
        $this->container['lifeboatRuns'] = fn ($c) => new RunStarter($c);
        $this->container['lifeboatRunStatus'] = fn ($c) => new RunStatus($c);

        // The 503 gate runs before every other app.bootstrap listener (other plugins' onStartup included), on
        // index.php, jsonrpc.php, ./cli and the queue worker alike. The gate is looked up per dispatch.
        $container = $this->container;
        $this->dispatcher->addListener('app.bootstrap', static fn () => $container['lifeboatGate']->onBootstrap(), PHP_INT_MAX);

        // Exempt from the gate while a lease is held (served by the gate itself, without a session); otherwise
        // ordinary admin-only routes.
        $this->route->addRoute('lifeboat/status', 'LifeboatStatusController', 'status', 'Lifeboat');
        $this->route->addRoute('lifeboat/cancel', 'LifeboatStatusController', 'cancel', 'Lifeboat');
        $this->route->addRoute('lifeboat/unlock', 'LifeboatStatusController', 'unlock', 'Lifeboat');
        $this->applicationAccessMap->add('LifeboatStatusController', MaintenanceGate::EXEMPT_ACTIONS, Role::APP_ADMIN);

        // Settings → Lifeboat: app admin only (each action checks it again), CSRF on every route, POST for changes.
        $this->route->addRoute('lifeboat/backups', 'LifeboatController', 'backups', 'Lifeboat');
        $this->route->addRoute('lifeboat/backups/create', 'LifeboatController', 'create', 'Lifeboat');
        $this->route->addRoute('lifeboat/backups/download', 'LifeboatController', 'download', 'Lifeboat');
        $this->route->addRoute('lifeboat/backups/confirm-delete', 'LifeboatController', 'confirmDelete', 'Lifeboat');
        $this->route->addRoute('lifeboat/backups/delete', 'LifeboatController', 'delete', 'Lifeboat');
        $this->route->addRoute('lifeboat/backups/exposure', 'LifeboatController', 'exposure', 'Lifeboat');
        $this->route->addRoute('lifeboat/restore', 'LifeboatController', 'restore', 'Lifeboat');
        $this->route->addRoute('lifeboat/restore/upload', 'LifeboatController', 'upload', 'Lifeboat');
        $this->route->addRoute('lifeboat/restore/preflight', 'LifeboatController', 'preflight', 'Lifeboat');
        $this->route->addRoute('lifeboat/restore/run', 'LifeboatController', 'run', 'Lifeboat');
        $this->route->addRoute('lifeboat/move', 'LifeboatController', 'move', 'Lifeboat');
        $this->route->addRoute('lifeboat/move/check', 'LifeboatController', 'moveCheck', 'Lifeboat');
        $this->route->addRoute('lifeboat/move/run', 'LifeboatController', 'moveRun', 'Lifeboat');
        $this->route->addRoute('lifeboat/key', 'LifeboatController', 'key', 'Lifeboat');
        $this->applicationAccessMap->add('LifeboatController', '*', Role::APP_ADMIN);
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            $controller === 'LifeboatController' && $plugin === 'Lifeboat' ? ['settings'] : []
        );
        $this->hook->on('template:config:sidebar', ['template' => 'Lifeboat:config/sidebar']);

        $this->container['cli']->add(new BackupCommand($this->container));
        $this->container['cli']->add(new RestoreCommand($this->container));
        $this->container['cli']->add(new UnlockCommand($this->container));
        $this->container['cli']->add(new MigrateCommand($this->container));
    }

    /** The handlers mcp-tools.json names, for McpServer. Called only when that plugin is installed. */
    public function getMcpHandlers(): array
    {
        $backups = new McpBackups($this->container);

        return [
            'backupStats' => $backups->backupStats(...),
            'listBackups' => $backups->listBackups(...),
            'runStatus' => $backups->runStatus(...),
            'restoreLink' => $backups->restoreLink(...),
            'createBackup' => $backups->createBackup(...),
            'checkRestore' => $backups->checkRestore(...),
        ];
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
