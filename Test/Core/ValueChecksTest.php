<?php
use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Copy\ValueChecks;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use PHPUnit\Framework\TestCase;

/**
 * The cross-engine value scan (Decision 13): values the target would truncate, refuse or mangle, named by table,
 * column and integer id only.
 */
class ValueChecksTest extends TestCase
{
    /** @param array<string, array{0: string, 1: ?int, 2?: ?string}> $columns name => [type, length, float precision] */
    private static function table(array $columns, bool $intKey = true, array $pk = ['id']): TableInfo
    {
        $info = [];
        foreach ($columns as $name => $c) {
            [$type, $length] = $c;
            $info[$name] = ['type' => $type, 'length' => $length, 'nullable' => true, 'float' => $c[2] ?? null,
                'int' => in_array($type, ['int', 'integer', 'bigint'], true), 'fixed' => in_array($type, ['char', 'character'], true)];
        }

        return new TableInfo('t', $info, $pk, [], [], $intKey, null);
    }

    public function testVarcharCountsCharactersOnEveryEngine(): void
    {
        $t = self::table(['id' => ['int', null], 'name' => ['varchar', 5]]);
        $rows = [['id' => 1, 'name' => '🛟🛟🛟🛟🛟'], ['id' => 2, 'name' => 'abcdef'], ['id' => 3, 'name' => null]];

        foreach (['mysql', 'postgres'] as $engine) {
            $this->assertSame([['code' => 'length_exceeded', 'table' => 't', 'column' => 'name', 'id' => 2]], ValueChecks::scan($t, $rows, $engine), $engine);
        }
        $pg = self::table(['id' => ['integer', null], 'name' => ['character varying', 5], 'code' => ['character', 3]]);
        $this->assertSame([['code' => 'length_exceeded', 'table' => 't', 'column' => 'code', 'id' => 1]],
            ValueChecks::scan($pg, [['id' => 1, 'name' => 'ü', 'code' => 'EURO']], 'postgres'));
    }

    public function testMysqlTextTypesCountBytes(): void
    {
        // information_schema reports a TEXT type's limit in bytes (TINYTEXT 255, TEXT 65535).
        $t = self::table(['id' => ['int', null], 'note' => ['tinytext', 255]]);
        $fits = str_repeat('a', 255);
        $multibyte = str_repeat('ü', 128); // 128 characters, 256 bytes

        $this->assertSame([], ValueChecks::scan($t, [['id' => 1, 'note' => $fits]], 'mysql'));
        $this->assertSame([['code' => 'length_exceeded', 'table' => 't', 'column' => 'note', 'id' => 7]],
            ValueChecks::scan($t, [['id' => 7, 'note' => $multibyte]], 'mysql'));
    }

    public function testSqliteDoesNotEnforceLengths(): void
    {
        $t = self::table(['id' => ['integer', null], 'name' => ['varchar', 2]]);

        $this->assertSame([], ValueChecks::scan($t, [['id' => 1, 'name' => 'longer than two']], 'sqlite'));
    }

    public function testNulOnlyRefusedOnPostgres(): void
    {
        $t = self::table(['id' => ['integer', null], 'body' => ['text', null]]);
        $rows = [['id' => 4, 'body' => "before\0after"]];

        $this->assertSame([['code' => 'nul_in_text', 'table' => 't', 'column' => 'body', 'id' => 4]], ValueChecks::scan($t, $rows, 'postgres'));
        $this->assertSame([], ValueChecks::scan($t, $rows, 'mysql'));
        $this->assertSame([], ValueChecks::scan($t, $rows, 'sqlite'));
    }

    public function testInvalidUtf8OnEveryEngine(): void
    {
        $t = self::table(['id' => ['integer', null], 'body' => ['varchar', 3]]);
        $rows = [['id' => 9, 'body' => "\xC3\x28\xFF\xFE"]];

        foreach (['sqlite', 'mysql', 'postgres'] as $engine) {
            // Not also length_exceeded: a length of invalid UTF-8 means nothing.
            $this->assertSame([['code' => 'invalid_utf8', 'table' => 't', 'column' => 'body', 'id' => 9]], ValueChecks::scan($t, $rows, $engine), $engine);
        }
    }

    public function testTrailingSpacesIntoMysqlCharRefused(): void
    {
        // Ruling R48 (Decision 13): MySQL CHAR strips trailing spaces, so a value that has them would change.
        $t = self::table(['id' => ['int', null], 'currency' => ['char', 3]]);
        $finding = ['code' => 'length_exceeded', 'table' => 't', 'column' => 'currency', 'id' => 1, 'reason' => 'trailing_space'];

        $this->assertSame([$finding], ValueChecks::scan($t, [['id' => 1, 'currency' => 'US ']], 'mysql'));
        $this->assertSame([$finding], ValueChecks::scan($t, [['id' => 1, 'currency' => 'U ']], 'mysql', true), 'shorter than Postgres would pad');
        $this->assertSame([], ValueChecks::scan($t, [['id' => 1, 'currency' => 'USD'], ['id' => 2, 'currency' => ' US']], 'mysql'));
        // A Postgres CHAR(3) value padded to its length, from an archive that may hold padding: let through.
        $this->assertSame([], ValueChecks::scan($t, [['id' => 1, 'currency' => 'U  ']], 'mysql', true));
        // Without that (a new archive, a move), a value exactly filling the column with trailing spaces is data.
        $this->assertSame([$finding], ValueChecks::scan($t, [['id' => 1, 'currency' => 'U  ']], 'mysql'));
        // Postgres keeps CHAR semantics (padding is ignored there) and SQLite stores the value as given.
        $pg = self::table(['id' => ['integer', null], 'currency' => ['character', 3]]);
        $this->assertSame([], ValueChecks::scan($pg, [['id' => 1, 'currency' => 'US ']], 'postgres'));
        // A MySQL VARCHAR keeps trailing spaces.
        $this->assertSame([], ValueChecks::scan(self::table(['id' => ['int', null], 'v' => ['varchar', 3]]), [['id' => 1, 'v' => 'US ']], 'mysql'));
    }

    public function testCharPaddingOnlyInPostgresArchivesBeforeLifeboat020(): void
    {
        // Task 17 re-review: Lifeboat 0.2.0 trims Postgres CHAR padding when it reads, so only older Postgres
        // archives can carry it. Anything else (a new archive, no Lifeboat entry) must not open the exception,
        // which would let a Postgres VARCHAR value with trailing spaces into a MySQL CHAR.
        $m = fn (string $engine, array $plugins) => new Manifest(str_repeat('a', 32), 1, '1.2.47', $engine, $plugins, [], [], false);
        $lifeboat = fn (string $v) => ['name' => 'Lifeboat', 'version' => $v, 'has_tables' => true];

        $this->assertTrue(ValueChecks::mayHoldCharPadding($m('postgres', [$lifeboat('0.1.0')])));
        $this->assertTrue(ValueChecks::mayHoldCharPadding($m('postgres', [$lifeboat('0.1.9')])));
        $this->assertFalse(ValueChecks::mayHoldCharPadding($m('postgres', [$lifeboat('0.2.0')])));
        $this->assertFalse(ValueChecks::mayHoldCharPadding($m('postgres', [$lifeboat('1.0.0')])));
        $this->assertFalse(ValueChecks::mayHoldCharPadding($m('sqlite', [$lifeboat('0.1.0')])));
        $this->assertFalse(ValueChecks::mayHoldCharPadding($m('mysql', [$lifeboat('0.1.0')])));
        $this->assertFalse(ValueChecks::mayHoldCharPadding($m('postgres', [])), 'no Lifeboat entry');
        $this->assertFalse(ValueChecks::mayHoldCharPadding($m('postgres', [['name' => 'SchedulerPlugin', 'version' => '0.1.0', 'has_tables' => true]])));
    }

    public function testFloatOutsideSingleRangeRefused(): void
    {
        // Task 17 re-review: a double a 4-byte float cannot hold (|v| > FLT_MAX, an infinity, NaN) would fail or
        // turn into Infinity in a MySQL FLOAT or Postgres real. A double column takes a large one (an infinity in
        // a MySQL DOUBLE is testInfinityOrNanIntoMysqlDoubleRefused's); so does SQLite.
        $t = self::table(['id' => ['int', null], 'rate' => ['float', null, 'single'], 'big' => ['double', null, 'double']]);
        $finding = fn (int $id) => ['code' => 'length_exceeded', 'table' => 't', 'column' => 'rate', 'id' => $id, 'reason' => 'float_range'];
        $rows = [
            ['id' => 1, 'rate' => '3.4028234663852886e+38', 'big' => '1e300'],
            ['id' => 2, 'rate' => '-3.4028234663852886e+38', 'big' => '1e300'],
            ['id' => 3, 'rate' => '3.5e+38', 'big' => '0'],
            ['id' => 4, 'rate' => '-1e39', 'big' => '0'],
            ['id' => 5, 'rate' => 'INF', 'big' => '1.7976931348623157e+308'],
            ['id' => 6, 'rate' => '-INF', 'big' => '0'],
            ['id' => 7, 'rate' => 'NaN', 'big' => '0'],
            ['id' => 8, 'rate' => 'Infinity', 'big' => '0'],
            ['id' => 9, 'rate' => '1e999', 'big' => '0'],
            ['id' => 10, 'rate' => '0.1', 'big' => '0'],
            ['id' => 11, 'rate' => null, 'big' => null],
        ];

        foreach (['mysql', 'postgres'] as $engine) {
            $this->assertSame(array_map($finding, range(3, 9)), ValueChecks::scan($t, $rows, $engine), $engine);
        }
        $this->assertSame([], ValueChecks::scan(self::table(['id' => ['integer', null], 'rate' => ['real', null, 'double']]), $rows, 'sqlite'));
    }

    public function testInfinityOrNanIntoMysqlDoubleRefused(): void
    {
        // Task 18 review M6: MySQL's DOUBLE holds no infinity or NaN, so a Postgres double precision one would fail
        // the copy part-way. Postgres and SQLite take them; a finite double passes everywhere.
        $t = self::table(['id' => ['int', null], 'big' => ['double', null, 'double']]);
        $rows = [
            ['id' => 1, 'big' => '1.7976931348623157e+308'], ['id' => 2, 'big' => 'Infinity'], ['id' => 3, 'big' => '-Infinity'],
            ['id' => 4, 'big' => 'NaN'], ['id' => 5, 'big' => '1e999'], ['id' => 6, 'big' => '-INF'], ['id' => 7, 'big' => null],
        ];
        $finding = fn (int $id) => ['code' => 'length_exceeded', 'table' => 't', 'column' => 'big', 'id' => $id, 'reason' => 'float_range'];

        $this->assertSame(array_map($finding, range(2, 6)), ValueChecks::scan($t, $rows, 'mysql'));
        $this->assertSame([], ValueChecks::scan($t, $rows, 'postgres'));
        $this->assertSame([], ValueChecks::scan($t, $rows, 'sqlite'));
    }

    public function testTextInAnIntegerColumnRefusedOnServerTargets(): void
    {
        // Final review I3 / ruling R52: SQLite keeps '12a', '' or 1.5 in an INTEGER column as text (the Normaliser
        // leaves it a string); MySQL (strict) and Postgres refuse it at INSERT, so the pre-flight names it first.
        $t = self::table(['id' => ['int', null], 'position' => ['int', null], 'title' => ['varchar', 50]]);
        $rows = [
            ['id' => 1, 'position' => '12a', 'title' => 'x'], ['id' => 2, 'position' => '', 'title' => 'x'],
            ['id' => 3, 'position' => '1.5', 'title' => 'x'], ['id' => 4, 'position' => '99999999999999999999', 'title' => 'x'],
            ['id' => 5, 'position' => 12, 'title' => '12a'], ['id' => 6, 'position' => '7', 'title' => 'x'], ['id' => 7, 'position' => null, 'title' => 'x'],
        ];
        $finding = fn (int $id) => ['code' => 'length_exceeded', 'table' => 't', 'column' => 'position', 'id' => $id, 'reason' => 'not_integer'];

        foreach (['mysql', 'postgres'] as $engine) {
            $this->assertSame(array_map($finding, [1, 2, 3, 4]), ValueChecks::scan($t, $rows, $engine), $engine);
        }
        $this->assertSame([], ValueChecks::scan($t, $rows, 'sqlite'), 'SQLite stores it as it is');
    }

    public function testTextInAFloatColumnRefusedOnServerTargets(): void
    {
        // Final review I3: 'abc' in a REAL column; an infinity or NaN as text is float_range's, not this check's.
        $t = self::table(['id' => ['int', null], 'rate' => ['float', null, 'single'], 'big' => ['double', null, 'double']]);
        $rows = [
            ['id' => 1, 'rate' => 'abc', 'big' => '0'], ['id' => 2, 'rate' => '0.5', 'big' => ''],
            ['id' => 3, 'rate' => '1e3', 'big' => 'Infinity'], ['id' => 4, 'rate' => null, 'big' => '2.5'],
        ];
        $notNumber = fn (int $id, string $column) => ['code' => 'length_exceeded', 'table' => 't', 'column' => $column, 'id' => $id, 'reason' => 'not_number'];

        $this->assertSame([$notNumber(1, 'rate'), $notNumber(2, 'big')], ValueChecks::scan($t, $rows, 'postgres'));
        $this->assertSame([$notNumber(1, 'rate'), $notNumber(2, 'big'),
            ['code' => 'length_exceeded', 'table' => 't', 'column' => 'big', 'id' => 3, 'reason' => 'float_range']], ValueChecks::scan($t, $rows, 'mysql'));
        $this->assertSame([], ValueChecks::scan($t, $rows, 'sqlite'));
    }

    public function testLimitCanBeRaised(): void
    {
        $t = self::table(['id' => ['integer', null], 'b' => ['text', null]]);
        $rows = array_map(fn (int $i) => ['id' => $i, 'b' => "\0"], range(1, 60));

        $this->assertCount(51, ValueChecks::scan($t, $rows, 'postgres', false, 51));
        $this->assertCount(50, ValueChecks::scan($t, $rows, 'postgres'));
    }

    public function testColumnsTheTargetLacksAreNotScanned(): void
    {
        $t = self::table(['id' => ['integer', null]]);

        $this->assertSame([], ValueChecks::scan($t, [['id' => 1, 'is_admin' => "\0\xFF"]], 'postgres'));
    }

    public function testTextKeysAreNeverNamed(): void
    {
        // password_reset.token and invites' token are keys: a finding never carries them.
        $t = self::table(['token' => ['character varying', 80], 'note' => ['character varying', 2]], false, ['token']);
        $findings = ValueChecks::scan($t, [['token' => 'secret-token-value', 'note' => 'too long']], 'postgres');

        $this->assertSame([['code' => 'length_exceeded', 'table' => 't', 'column' => 'note', 'id' => null]], $findings);
        $this->assertStringNotContainsString('secret-token-value', json_encode($findings));
    }

    public function testFindingsCarryNoValueAndStopAtTheLimitPerCode(): void
    {
        $t = self::table(['id' => ['integer', null], 'a' => ['character varying', 1], 'b' => ['text', null]]);
        $rows = (function () {
            for ($i = 1; $i <= 200; $i++) {
                yield ['id' => $i, 'a' => 'leaked-value', 'b' => "nul\0leaked"];
            }
        })();
        $findings = ValueChecks::scan($t, $rows, 'postgres');

        $counts = array_count_values(array_column($findings, 'code'));
        $this->assertSame(['length_exceeded' => ValueChecks::LIMIT, 'nul_in_text' => ValueChecks::LIMIT], $counts);
        $this->assertSame(50, ValueChecks::LIMIT);
        $this->assertSame(range(1, 50), array_column(array_values(array_filter($findings, fn ($f) => $f['code'] === 'nul_in_text')), 'id'));
        $this->assertStringNotContainsString('leaked', json_encode($findings));
    }
}
