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
    private function manifest(array $tables, array $plugins = [], ?string $version = null, array $precision = []): Manifest
    {
        $list = [];
        foreach ($tables as $name => $columns) {
            $list[] = ['name' => $name, 'rows' => 0, 'sha256' => str_repeat('0', 64), 'columns' => $columns, 'float_precision' => $precision[$name] ?? []];
        }

        return new Manifest(str_repeat('a', 32), 1, $version ?? $this->env()->kanboardVersion(), 'sqlite', $plugins, $list, [], false);
    }

    /** @param array<string, list<array>> $rows */
    private function preflight(Manifest $m, array $rows = [], ?\Closure $exposed = null): PreflightReport
    {
        $preflight = new Preflight(fn (string $t): array => $rows[$t] ?? [], $exposed);

        // As RestoreService decides it: the archive's engine against the target's.
        return $preflight->run($m, new Introspector($this->container['db']->getConnection()), $this->env(), $m->sourceEngine !== $this->env()->driver());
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

    public function testCrossEngineKeepsTheVersionGates(): void
    {
        // Task 17 lifts the engine refusal; the Kanboard and plugin version gates stay (Decision 6).
        $this->env()->driverName = 'postgres';
        $e = self::assertCode('version_mismatch', fn () => $this->preflight($this->manifest(['users' => self::USER_COLUMNS], [], '1.0.0')));
        $this->assertSame(['archive' => '1.0.0', 'target' => $this->env()->kanboardVersion()], $e->context());

        $this->env()->pluginList = [['name' => 'Notes', 'version' => '2.0.0', 'has_tables' => true]];
        self::assertCode('plugin_version_mismatch', fn () => $this->preflight($this->manifest(['users' => self::USER_COLUMNS], [['name' => 'Notes', 'version' => '1.0.0', 'has_tables' => true]])));

        $report = $this->preflight($this->manifest(['users' => self::USER_COLUMNS]), ['users' => [self::user(1, 'admin', ['role' => 'app-admin'])]]);
        $this->assertFalse($report->blocking([]), 'a SQLite archive restores into a Postgres target');
        $this->assertSame('sqlite', $report->archive['source_engine']);
    }

    public function testNulToPostgresRefused(): void
    {
        $m = $this->manifest(['users' => self::USER_COLUMNS]);
        $rows = ['users' => [self::user(1, 'admin', ['role' => 'app-admin']), self::user(2, "ad\0min-leak")]];

        // Same engine (SQLite into SQLite): no value scan.
        $this->assertNull(self::check($this->preflight($m, $rows), 'nul_in_text'));
        // MySQL keeps a NUL byte: only a Postgres target refuses it.
        $this->env()->driverName = 'mysql';
        $this->assertNull(self::check($this->preflight($m, $rows), 'nul_in_text'));

        $this->env()->driverName = 'postgres';
        $report = $this->preflight($m, $rows);
        $check = self::check($report, 'nul_in_text');
        $this->assertSame(['id' => 'nul_in_text', 'ok' => false, 'detail' => ['findings' => [
            ['code' => 'nul_in_text', 'table' => 'users', 'column' => 'username', 'id' => 2],
        ], 'truncated' => false]], $check);
        $this->assertTrue($report->blocking([]));
        $this->assertSame('nul_in_text', $report->firstBlocking([])['id']);
        $this->assertStringNotContainsString('leak', json_encode($report->toArray()), 'the value is never shown');
        $this->assertSame("ad\0min-leak", $rows['users'][1]['username'], 'never stripped');
    }

    public function testInvalidUtf8Refused(): void
    {
        $this->env()->driverName = 'postgres';
        $m = $this->manifest(['users' => self::USER_COLUMNS]);
        $report = $this->preflight($m, ['users' => [self::user(1, 'admin', ['role' => 'app-admin']), self::user(5, "bad-\xC3\x28-leak")]]);

        $check = self::check($report, 'invalid_utf8');
        $this->assertFalse($check['ok']);
        $this->assertSame([['code' => 'invalid_utf8', 'table' => 'users', 'column' => 'username', 'id' => 5]], $check['detail']['findings']);
        $this->assertTrue(self::check($report, 'length_exceeded')['ok']);
        $this->assertSame('invalid_utf8', $report->firstBlocking([])['id']);
        $this->assertStringNotContainsString('leak', json_encode($report->toArray(), JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function testLongStringToMysqlRefusedNamesRow(): void
    {
        // users.api_access_token is VARCHAR(255): MySQL counts characters there, so 255 emoji (1020 bytes) fit
        // and 256 ASCII characters do not. The token itself never reaches the report.
        $this->env()->driverName = 'mysql';
        $m = $this->manifest(['users' => self::USER_COLUMNS]);
        $report = $this->preflight($m, ['users' => [
            self::user(1, 'admin', ['role' => 'app-admin']),
            self::user(3, 'long', ['api_access_token' => 'tok-leak'.str_repeat('a', 248)]),
            self::user(4, 'emoji', ['api_access_token' => str_repeat('🛟', 255)]),
        ]]);

        $check = self::check($report, 'length_exceeded');
        $this->assertSame(['id' => 'length_exceeded', 'ok' => false, 'detail' => ['findings' => [
            ['code' => 'length_exceeded', 'table' => 'users', 'column' => 'api_access_token', 'id' => 3],
        ], 'truncated' => false]], $check);
        $this->assertTrue(self::check($report, 'invalid_utf8')['ok']);
        $this->assertNull(self::check($report, 'nul_in_text'), 'a MySQL target keeps NUL bytes');
        $this->assertSame('length_exceeded', $report->firstBlocking([])['id']);
        $this->assertStringNotContainsString('tok-leak', json_encode($report->toArray()));
    }

    public function testValueFindingsStopAtFiftyPerCode(): void
    {
        $this->env()->driverName = 'postgres';
        $users = [self::user(1, 'admin', ['role' => 'app-admin'])];
        for ($id = 2; $id <= 80; $id++) {
            $users[] = self::user($id, "nul\0$id");
        }
        $report = $this->preflight($this->manifest(['users' => self::USER_COLUMNS]), ['users' => $users]);

        $check = self::check($report, 'nul_in_text');
        $this->assertSame(range(2, 51), array_column($check['detail']['findings'], 'id'));
        $this->assertTrue($check['detail']['truncated']);
        $lines = PreflightReport::findingLines($check);
        $this->assertCount(51, $lines);
        $this->assertSame('(the first 50)', end($lines));

        // Exactly 50: nothing was cut off, so no "(the first 50)" (review M3).
        $exact = self::check($this->preflight($this->manifest(['users' => self::USER_COLUMNS]), ['users' => array_slice($users, 0, 51)]), 'nul_in_text');
        $this->assertCount(50, $exact['detail']['findings']);
        $this->assertFalse($exact['detail']['truncated']);
        $this->assertCount(50, PreflightReport::findingLines($exact));
        $this->assertNotContains('(the first 50)', PreflightReport::findingLines($exact));
    }

    public function testFindingLinesSayWhyAValueDoesNotFit(): void
    {
        $check = ['id' => 'length_exceeded', 'ok' => false, 'detail' => ['truncated' => false, 'findings' => [
            ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'reference', 'id' => 2],
            ['code' => 'length_exceeded', 'table' => 'currencies', 'column' => 'currency', 'id' => null, 'reason' => 'trailing_space'],
            ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'time_spent', 'id' => 7, 'reason' => 'float_range'],
        ]]];

        $this->assertSame([
            'tasks.reference, row id 2',
            'currencies.currency, a row whose key is not shown (ends in spaces this database would drop)',
            'tasks.time_spent, row id 7 (a number too large for this column, or not a number)',
        ], PreflightReport::findingLines($check));
    }

    public function testSinglePrecisionColumnsListed(): void
    {
        // Decision 13, last clause: the report lists the columns compared at single precision. Here the archive's
        // side is single (a MySQL FLOAT) and the target's a double.
        $this->env()->driverName = 'postgres';
        $m = $this->manifest(['users' => self::USER_COLUMNS, 'tasks' => ['id', 'title', 'time_spent', 'time_estimated']], [], null,
            ['tasks' => ['time_spent' => 'single', 'time_estimated' => 'single']]);

        $report = $this->preflight($m);

        $this->assertSame(['tasks' => ['time_spent', 'time_estimated']], $report->singleColumns);
        $this->assertSame(['tasks' => ['time_spent', 'time_estimated']], $report->toArray()['single_precision_columns']);
        $this->assertSame([], $this->preflight($this->manifest(['users' => self::USER_COLUMNS]))->singleColumns);
    }

    public function testLegacyColumnsDroppedAndReported(): void
    {
        // A SQLite archive still carries users.is_admin and is_project_admin; a MySQL or Postgres Kanboard never
        // had them. Ruling R35: listed in the pre-flight, not a refusal.
        $pdo = $this->container['db']->getConnection();
        $pdo->exec('DROP INDEX users_admin_idx');
        $pdo->exec('ALTER TABLE users DROP COLUMN is_admin');
        $pdo->exec('ALTER TABLE users DROP COLUMN is_project_admin');
        $this->env()->driverName = 'postgres';
        $m = $this->manifest(['users' => [...self::USER_COLUMNS, 'is_admin', 'is_project_admin']]);

        $report = $this->preflight($m, ['users' => [self::user(1, 'admin', ['role' => 'app-admin', 'is_admin' => "\0", 'is_project_admin' => 0])]]);

        $this->assertSame(['users' => ['is_admin', 'is_project_admin']], $report->droppedColumns);
        $this->assertSame(['users' => ['is_admin', 'is_project_admin']], $report->toArray()['dropped_columns']);
        $this->assertTrue(self::check($report, 'nul_in_text')['ok'], 'a dropped column is never copied, so never scanned');
        $this->assertFalse($report->blocking([]));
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
