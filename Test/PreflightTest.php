<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\Preflight;
use Kanboard\Plugin\Lifeboat\Model\PreflightReport;

/**
 * Restore pre-flight against Kanboard's in-memory test database: the version gates, unowned tables, the
 * archive's admins and credential holders, the MySQL case-fold check, disk space and the web-root warning.
 */
class PreflightTest extends LifeboatTestCase
{
    private const USER_COLUMNS = ['id', 'username', 'password', 'role', 'is_ldap_user', 'is_active', 'api_access_token', 'twofactor_activated', 'twofactor_secret'];

    private function env(): LifeboatTestEnvironment
    {
        return $this->container['lifeboatEnv'];
    }

    /**
     * A manifest over $tables (name => columns), with the target's Kanboard version unless $version is given.
     *
     * @param array<string, list<string>> $tables
     */
    private function manifest(array $tables, array $plugins = [], ?string $version = null): Manifest
    {
        $list = [];
        foreach ($tables as $name => $columns) {
            $list[] = ['name' => $name, 'rows' => 0, 'sha256' => str_repeat('0', 64), 'columns' => $columns, 'float_precision' => []];
        }

        return new Manifest(str_repeat('a', 32), 1, $version ?? $this->env()->kanboardVersion(), 'sqlite', $plugins, $list, [], false);
    }

    /** @param array<string, list<array>> $rows */
    private function preflight(Manifest $m, array $rows = [], ?\Closure $exposed = null): PreflightReport
    {
        $preflight = new Preflight(fn (string $t): array => $rows[$t] ?? [], $exposed);

        return $preflight->run($m, new Introspector($this->container['db']->getConnection()), $this->env(), false);
    }

    private static function user(int $id, string $name, array $over = []): array
    {
        return $over + [
            'id' => $id, 'username' => $name, 'password' => '$2y$10$secrethashsecrethashsecrethashsecrethashsecrethashsecre',
            'role' => 'app-user', 'is_ldap_user' => 0, 'is_active' => 1, 'api_access_token' => null,
            'twofactor_activated' => 0, 'twofactor_secret' => null,
        ];
    }

    private static function assertCode(string $code, callable $fn): LifeboatException
    {
        try {
            $fn();
        } catch (LifeboatException $e) {
            self::assertSame($code, $e->code());

            return $e;
        }
        self::fail("expected $code");
    }

    public function testVersionGate(): void
    {
        $e = self::assertCode('version_mismatch', fn () => $this->preflight($this->manifest(['users' => self::USER_COLUMNS], [], '1.0.0')));
        $this->assertSame(['archive' => '1.0.0', 'target' => $this->env()->kanboardVersion()], $e->context());

        // A plugin with tables at another version refuses; without tables, or Lifeboat itself, it doesn't.
        $this->env()->pluginList = [
            ['name' => 'Lifeboat', 'version' => '0.1.0', 'has_tables' => true],
            ['name' => 'Notes', 'version' => '2.0.0', 'has_tables' => true],
            ['name' => 'Theme', 'version' => '5.0.0', 'has_tables' => false],
        ];
        $plugins = [
            ['name' => 'Lifeboat', 'version' => '0.0.9', 'has_tables' => true],
            ['name' => 'Notes', 'version' => '1.0.0', 'has_tables' => true],
            ['name' => 'Theme', 'version' => '4.0.0', 'has_tables' => false],
        ];
        $e = self::assertCode('plugin_version_mismatch', fn () => $this->preflight($this->manifest(['users' => self::USER_COLUMNS], $plugins)));
        $this->assertSame(['plugin' => 'Notes', 'archive' => '1.0.0', 'target' => '2.0.0'], $e->context());

        // Plugin names compare case-insensitively (Kanboard lower-cases them in places).
        $plugins[1] = ['name' => 'notes', 'version' => '2.0.0', 'has_tables' => true];
        $report = $this->preflight($this->manifest(['users' => self::USER_COLUMNS], $plugins));
        $this->assertTrue(self::check($report, 'version')['ok']);
        $this->assertTrue(self::check($report, 'plugin_versions')['ok']);
        $this->assertFalse($report->blocking([]));
    }

    public function testUnownedTableNeedsAck(): void
    {
        $this->env()->pluginList = [];
        $m = $this->manifest([
            'users' => self::USER_COLUMNS,
            'notes_entries' => ['id', 'body'],
            'orphan_thing' => ['id'],
            'lifeboat_log' => ['id'],          // Lifeboat's own: never unowned, never restored
            'plugin_schema_versions' => ['plugin', 'version'],
        ], [
            ['name' => 'Notes', 'version' => '1.0.0', 'has_tables' => true],
            ['name' => 'Gadget', 'version' => '1.0.0', 'has_tables' => true],
        ]);

        $report = $this->preflight($m);

        $this->assertSame(['notes_entries' => 'Notes', 'orphan_thing' => null], $report->unownedTables);
        $this->assertFalse(self::check($report, 'table_unowned')['ok']);
        $this->assertTrue($report->blocking());
        $this->assertTrue($report->blocking([]));
        $this->assertTrue($report->blocking(['notes_entries']), 'a partial acknowledgement');
        $this->assertTrue($report->blocking(['notes_entries', 'orphan_thing', 'users']), 'an extra table');
        $this->assertFalse($report->blocking(['orphan_thing', 'notes_entries']));
        $this->assertSame('table_unowned', $report->firstBlocking([])['id']);

        // Nothing unowned: any acknowledgement at all is a mismatch.
        $clean = $this->preflight($this->manifest(['users' => self::USER_COLUMNS]));
        $this->assertSame([], $clean->unownedTables);
        $this->assertFalse($clean->blocking([]));
        $this->assertTrue($clean->blocking(['users']));
    }

    public function testListsAdminsAndTokenUsers(): void
    {
        $m = $this->manifest(['users' => self::USER_COLUMNS, 'settings' => ['option', 'value', 'changed_by', 'changed_on']]);
        $report = $this->preflight($m, [
            'users' => [
                self::user(1, 'zed', ['role' => 'app-admin']),
                self::user(2, 'bob', ['api_access_token' => 'tok-secret-api']),
                self::user(3, 'carol', ['twofactor_activated' => 1, 'twofactor_secret' => 'TOTPSECRET']),
                self::user(4, 'amy', ['role' => 'app-admin', 'api_access_token' => 'tok-secret-admin']),
                self::user(5, 'dan'),
            ],
            'settings' => [
                ['option' => 'api_token', 'value' => 'tok-secret-global', 'changed_by' => 0, 'changed_on' => 0],
                ['option' => 'webhook_token', 'value' => '', 'changed_by' => 0, 'changed_on' => 0],
                ['option' => 'application_url', 'value' => 'https://example.test/', 'changed_by' => 0, 'changed_on' => 0],
            ],
        ]);

        $this->assertSame(['amy', 'zed'], $report->admins);
        $this->assertSame(['amy', 'bob', 'carol'], $report->tokenUsers);
        $this->assertSame(['api_token'], $report->credentialSettings);
        $this->assertFalse($report->noUsableAdmin);
        $json = json_encode($report->toArray());
        foreach (['tok-secret', 'TOTPSECRET', 'secrethash'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, 'names only: no token, secret or hash in the report');
        }
    }

    public function testWarnsWhenNoLocalPasswordAdmin(): void
    {
        $m = $this->manifest(['users' => self::USER_COLUMNS]);
        $report = $this->preflight($m, ['users' => [
            self::user(1, 'ldap', ['role' => 'app-admin', 'is_ldap_user' => 1]),
            self::user(2, 'gone', ['role' => 'app-admin', 'is_active' => 0]),
            self::user(3, 'nopass', ['role' => 'app-admin', 'password' => '']),
            self::user(4, 'plain'),
        ]]);

        $this->assertTrue($report->noUsableAdmin);
        $check = self::check($report, 'no_usable_admin');
        $this->assertFalse($check['ok']);
        $this->assertSame('warning', $check['detail']['level']);
        $this->assertFalse($report->blocking([]), 'a warning, not a refusal');

        $ok = $this->preflight($m, ['users' => [self::user(1, 'admin', ['role' => 'app-admin'])]]);
        $this->assertFalse($ok->noUsableAdmin);
        $this->assertTrue(self::check($ok, 'no_usable_admin')['ok']);
    }

    public function testMysqlCaseFoldDuplicates(): void
    {
        $m = $this->manifest(['users' => self::USER_COLUMNS]);
        $rows = ['users' => [self::user(1, 'Bob'), self::user(2, 'alice'), self::user(3, 'bob ')]];

        // Not a MySQL target: no case-fold check.
        $this->assertNull(self::check($this->preflight($m, $rows), 'duplicate_casefold'));

        $this->env()->driverName = 'mysql';
        $report = $this->preflight($m, $rows);
        $check = self::check($report, 'duplicate_casefold');
        $this->assertFalse($check['ok']);
        $this->assertSame(['table' => 'users', 'columns' => ['username'], 'row' => 3], $check['detail']);
        $this->assertTrue($report->blocking([]));

        $this->assertTrue(self::check($this->preflight($m, ['users' => [self::user(1, 'Bob'), self::user(2, 'alice')]]), 'duplicate_casefold')['ok']);
    }

    public function testDiskSpaceIsTwiceTheArchive(): void
    {
        $e = self::assertCode('disk_space', fn () => Preflight::diskSpace(1000, $this->base, fn () => 1999));
        $this->assertSame(['where' => 'tmp', 'need' => 2000], $e->context());

        $check = Preflight::diskSpace(1000, $this->base, fn () => 2000);
        $this->assertSame(['id' => 'disk_space', 'ok' => true, 'detail' => ['need' => 2000]], $check);
        $this->assertTrue(Preflight::diskSpace(1000, $this->base, fn () => false)['ok'], 'unknown free space does not refuse');
    }

    public function testFilesInWebrootWarning(): void
    {
        $m = $this->manifest(['users' => self::USER_COLUMNS]);
        $this->env()->root = $this->base;
        $this->env()->files = $this->base.'/data/files';
        mkdir($this->env()->files, 0700, true);

        $this->assertNull(self::check($this->preflight($m), 'files_in_webroot'), 'no probe (until Task 13): no check');
        $warn = self::check($this->preflight($m, [], fn () => true), 'files_in_webroot');
        $this->assertSame(['id' => 'files_in_webroot', 'ok' => false, 'detail' => ['level' => 'warning']], $warn);
        $this->assertTrue(self::check($this->preflight($m, [], fn () => false), 'files_in_webroot')['ok']);

        // Carry from Task 13: a probe that could not tell (null) is a distinct warning, never "not served".
        $unknown = $this->preflight($m, [], fn () => null);
        $this->assertNull(self::check($unknown, 'files_in_webroot'));
        $this->assertSame(['id' => 'files_in_webroot_unknown', 'ok' => false, 'detail' => ['level' => 'warning']], self::check($unknown, 'files_in_webroot_unknown'));
        $this->assertFalse($unknown->blocking(), 'a warning never blocks');
        $this->assertNull(self::check($this->preflight($m, [], fn () => false), 'files_in_webroot_unknown'));

        $calls = 0;
        $this->env()->files = $this->base.'-outside';
        mkdir($this->env()->files, 0700);
        try {
            $this->assertNull(self::check($this->preflight($m, [], function () use (&$calls) {
                $calls++;

                return true;
            }), 'files_in_webroot'));
            $this->assertSame(0, $calls, 'files outside the Kanboard root are never probed');
        } finally {
            rmdir($this->env()->files);
        }
    }

    private static function check(PreflightReport $r, string $id): ?array
    {
        foreach ($r->checks as $check) {
            if ($check['id'] === $id) {
                return $check;
            }
        }

        return null;
    }
}
