<?php
require_once __DIR__.'/support/LifeboatControllerCase.php';

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lifeboat\Controller\LifeboatStatusController;
use Kanboard\Plugin\Lifeboat\Plugin;

/**
 * Every Lifeboat route (plan Tasks 13 and 19; constraints: app admin plus CSRF everywhere, POST for state changes). The
 * access map is what Kanboard's middleware enforces; each action also checks app admin itself, so removing that
 * check from any one action fails testEveryRouteRequiresAdmin.
 */
class ControllerAccessTest extends LifeboatControllerCase
{
    /** path => [controller, action, method] */
    private const ROUTES = [
        'lifeboat/backups' => ['LifeboatController', 'backups', 'GET'],
        'lifeboat/backups/create' => ['LifeboatController', 'create', 'POST'],
        'lifeboat/backups/download' => ['LifeboatController', 'download', 'GET'],
        'lifeboat/backups/delete' => ['LifeboatController', 'delete', 'POST'],
        'lifeboat/backups/exposure' => ['LifeboatController', 'exposure', 'POST'],
        'lifeboat/restore' => ['LifeboatController', 'restore', 'GET'],
        'lifeboat/restore/upload' => ['LifeboatController', 'upload', 'POST'],
        'lifeboat/restore/preflight' => ['LifeboatController', 'preflight', 'POST'],
        'lifeboat/restore/run' => ['LifeboatController', 'run', 'POST'],
        'lifeboat/move' => ['LifeboatController', 'move', 'GET'],
        'lifeboat/move/check' => ['LifeboatController', 'moveCheck', 'POST'],
        'lifeboat/move/run' => ['LifeboatController', 'moveRun', 'POST'],
        'lifeboat/key' => ['LifeboatController', 'key', 'GET'],
        'lifeboat/status' => ['LifeboatStatusController', 'status', 'GET'],
        'lifeboat/cancel' => ['LifeboatStatusController', 'cancel', 'POST'],
        'lifeboat/unlock' => ['LifeboatStatusController', 'unlock', 'POST'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // A move's SQLite target is created in DATA_DIR (ruling R42): this test's own directory.
        $this->container['lifeboatEnv']->data = $this->base;
        $this->container['lifeboatEnv']->pluginList = [];
    }

    private const MOVE_TARGET = ['driver' => 'sqlite', 'filename' => 'moved.sqlite'];

    private function moveIdentity(string $name = 'moved.sqlite'): string
    {
        return 'sqlite:'.realpath($this->base).'/'.$name;
    }

    public function testWizardRequiresReauth(): void
    {
        $post = self::MOVE_TARGET + ['identity' => $this->moveIdentity(), 'lease' => '1'];
        foreach (['wrong' => ['secret' => 'not the password'], 'missing' => []] as $case => $secret) {
            [, , $out] = $this->ui('moveRun', [], $post + $secret + ['csrf_token' => $this->csrf()]);
            $this->assertStringContainsString('could not be confirmed', $out, $case);
            $this->assertSame([], LifeboatTestController::$finished, $case);
            $this->assertFileDoesNotExist($this->base.'/moved.sqlite', $case);
            $this->assertFalse($this->container['lifeboatLease']->held(), $case);
        }
        $this->assertSame(['reauth fail', 'reauth fail'], array_map(fn ($r) => $r['action'].' '.$r['outcome'], $this->logRows()), 'no move was tried');

        // An admin with neither a local password nor 2FA moves from the command line only (Decision 15).
        $this->container['db']->table('users')->eq('id', $this->adminId)->update(['is_ldap_user' => 1]);
        [, , $out] = $this->ui('moveRun', [], $post + ['secret' => self::PASSWORD, 'csrf_token' => $this->csrf()]);
        $this->assertStringContainsString('command line only', $out);
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');

        $this->container['db']->table('users')->eq('id', $this->adminId)->update(['is_ldap_user' => 0]);
        $this->ui('moveRun', [], $post + ['secret' => self::PASSWORD, 'csrf_token' => $this->csrf()]);
        $this->assertCount(1, LifeboatTestController::$finished, 'with re-auth the move runs');
        $this->assertSame('done', $this->container['lifeboatProgress']->read('move')['state']);
    }

    public function testTargetNotPersisted(): void
    {
        // Ruling R45 and the brief: the target's settings live in the request only. The host has no pdo_mysql, so
        // the MySQL target fails to connect, at the check and again in a run; the SQLite one moves.
        $mysql = ['driver' => 'mysql', 'hostname' => 'db.lb-secret-host.test', 'port' => '3306', 'database' => 'lbsecretdb', 'username' => 'lbsecretuser', 'password' => 'Pa55-lb-secret'];
        $sqlite = ['driver' => 'sqlite', 'filename' => 'lb-secret-target.sqlite'];
        $secrets = ['db.lb-secret-host.test', 'Pa55-lb-secret', 'lbsecretdb', 'lbsecretuser', 'lb-secret-target', $this->moveIdentity('lb-secret-target.sqlite')];

        $this->ui('moveCheck', [], $mysql + ['csrf_token' => $this->csrf()]);
        $this->ui('moveRun', [], $mysql + ['identity' => 'mysql:lb-secret-identity', 'lease' => '1', 'secret' => self::PASSWORD, 'csrf_token' => $this->csrf()]);
        [, , $out] = $this->ui('moveCheck', [], $sqlite + ['csrf_token' => $this->csrf()]);
        $this->assertStringContainsString($secrets[5], $out, 'the identity is shown to the admin');
        $this->ui('moveRun', [], $sqlite + ['identity' => $secrets[5], 'lease' => '1', 'secret' => self::PASSWORD, 'csrf_token' => $this->csrf()]);

        $this->assertSame('done', $this->container['lifeboatProgress']->read('move')['state'], 'the SQLite move ran');
        $actions = array_map(fn ($r) => $r['action'].' '.$r['outcome'], $this->logRows());
        $this->assertContains('migrate fail', $actions);
        $this->assertContains('migrate ok', $actions);

        $stored = json_encode($this->container['db']->table('lifeboat_settings')->findAll())
            .json_encode($this->logRows())
            .json_encode($this->log->lines)
            .json_encode($_SESSION);
        foreach ($this->filesUnderRoot() as $file) {
            $stored .= (string) file_get_contents($file);
        }
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->assertStringNotContainsString('lb-secret-identity', $stored);
    }

    public static function routes(): array
    {
        $out = [];
        foreach (self::ROUTES as $path => $route) {
            $out[$path] = [$path, ...$route];
        }

        return $out;
    }

    /** The POST routes, plus the key page's POST (which shows the key). */
    public static function stateChanges(): array
    {
        $out = [];
        foreach (self::ROUTES as $path => [$controller, $action, $method]) {
            // unlock is POST but CSRF-free by ruling R23 (the session may be gone mid-restore); LeaseTest covers it.
            if ($method === 'POST' && $action !== 'unlock') {
                $out[$path] = [$controller, $action];
            }
        }
        $out['lifeboat/key (POST)'] = ['LifeboatController', 'key'];

        return $out;
    }

    private function class(string $controller): string
    {
        return $controller === 'LifeboatController' ? LifeboatTestController::class : LifeboatStatusController::class;
    }

    /** What any action may have done: archives, import files, log rows, the lease, the key file. */
    private function state(): array
    {
        return [
            'archives' => count($this->archiveRows()),
            'log' => count($this->logRows()),
            'files' => array_map(fn ($f) => substr($f, strlen($this->root)), $this->filesUnderRoot()),
            'lease' => $this->container['lifeboatLease']->held(),
            'move target' => file_exists($this->base.'/moved.sqlite'),
        ];
    }

    /** Valid inputs for each action, so a refusal can only come from the check under test. */
    private function inputs(string $action, int $archive): array
    {
        return match ($action) {
            'download' => ['get' => ['id' => $archive, 'csrf_token' => $this->reusableCsrf()]],
            'delete' => ['post' => ['id' => (string) $archive]],
            'create' => ['post' => ['include_files' => '0']],
            'preflight' => ['post' => ['source' => 'a'.$archive]],
            'run' => ['post' => ['source' => 'a'.$archive, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD]],
            'key' => ['post' => ['secret' => self::PASSWORD]],
            'moveCheck' => ['post' => self::MOVE_TARGET],
            'moveRun' => ['post' => self::MOVE_TARGET + ['identity' => $this->moveIdentity(), 'lease' => '1', 'secret' => self::PASSWORD]],
            'unlock' => ['post' => ['code' => str_repeat('Z', 20)]],
            default => ['post' => []],
        };
    }

    public function testRoutesAreRegistered(): void
    {
        $route = $this->container['route'];
        $route->enable();
        (new Plugin($this->container))->initialize();
        foreach (self::ROUTES as $path => [$controller, $action]) {
            $this->assertSame(['controller' => $controller, 'action' => $action, 'plugin' => 'Lifeboat'], $route->findRoute($path), $path);
        }
    }

    /** @dataProvider routes */
    public function testEveryRouteRequiresAdmin(string $path, string $controller, string $action, string $method): void
    {
        $authz = $this->container['applicationAuthorization'];
        $this->assertTrue($authz->isAllowed($controller, $action, Role::APP_ADMIN), $path);
        foreach ([Role::APP_USER, Role::APP_MANAGER, Role::APP_PUBLIC] as $role) {
            $this->assertFalse($authz->isAllowed($controller, $action, $role), "$path as $role");
        }

        if ($action === 'unlock') {
            // Ruling R23: while a lease is held the gate serves unlock anonymously (the one-time code is the
            // credential); without a lease the access map above is the check.
            return;
        }

        $archive = $this->backup();
        $before = $this->state();
        $this->loginAs($this->userId);
        $in = $this->inputs($action, $archive);
        $post = ($in['post'] ?? []) + ['csrf_token' => $this->csrf()];
        [$status, , $out] = $this->call($this->class($controller), $action, $in['get'] ?? [], $method === 'POST' ? $post : null);
        $this->assertSame(403, $status, "$path as a non-admin");
        $this->assertSame($before, $this->state(), "$path changed nothing");
        $this->assertStringNotContainsString($this->instanceKeyHex(), $out, 'no key shown');

        if ($action === 'key') {
            // The key page's POST (which shows the key) too.
            [$status, , $out] = $this->call($this->class($controller), $action, [], $post);
            $this->assertSame(403, $status, "$path POST as a non-admin");
            $this->assertStringNotContainsString($this->instanceKeyHex(), $out);
        }
    }

    /** @dataProvider stateChanges */
    public function testStateChangesRequirePostAndCsrf(string $controller, string $action): void
    {
        $archive = $this->backup();
        $before = $this->state();
        $in = $this->inputs($action, $archive);

        if ($action !== 'key') {
            // A GET (with the right inputs as query parameters) is refused.
            [$status] = $this->call($this->class($controller), $action, ($in['post'] ?? []) + ['csrf_token' => $this->csrf()]);
            $this->assertSame(405, $status, "GET $action");
            $this->assertSame($before, $this->state(), "GET $action changed nothing");
        }

        // A POST with a missing or bad token is refused.
        foreach (['missing' => [], 'bad' => ['csrf_token' => str_repeat('a', 60)]] as $case => $token) {
            [$status, , $out] = $this->call($this->class($controller), $action, [], ($in['post'] ?? []) + $token);
            $this->assertSame(403, $status, "$action, $case token");
            $this->assertSame($before, $this->state(), "$action, $case token changed nothing");
            $this->assertStringNotContainsString($this->instanceKeyHex(), $out);
        }
    }

    public function testDownloadNeedsItsToken(): void
    {
        $id = $this->backup();
        foreach (['missing' => [], 'bad' => ['csrf_token' => 'x']] as $case => $token) {
            [$status, , $out] = $this->ui('download', ['id' => $id] + $token);
            $this->assertSame(403, $status, $case);
            $this->assertSame('', $out, $case);
        }
    }
}
