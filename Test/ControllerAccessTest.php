<?php
require_once __DIR__.'/support/LifeboatControllerCase.php';

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lifeboat\Controller\LifeboatStatusController;
use Kanboard\Plugin\Lifeboat\Plugin;

/**
 * Every Lifeboat route (plan Task 13; constraints: app admin plus CSRF everywhere, POST for state changes). The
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
        'lifeboat/key' => ['LifeboatController', 'key', 'GET'],
        'lifeboat/status' => ['LifeboatStatusController', 'status', 'GET'],
        'lifeboat/cancel' => ['LifeboatStatusController', 'cancel', 'POST'],
        'lifeboat/unlock' => ['LifeboatStatusController', 'unlock', 'POST'],
    ];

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
