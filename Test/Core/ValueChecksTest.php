<?php
use Kanboard\Plugin\Lifeboat\Core\Copy\ValueChecks;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use PHPUnit\Framework\TestCase;

/**
 * The cross-engine value scan (Decision 13): values the target would truncate, refuse or mangle, named by table,
 * column and integer id only.
 */
class ValueChecksTest extends TestCase
{
    /** @param array<string, array{0: string, 1: ?int}> $columns name => [type, length] */
    private static function table(array $columns, bool $intKey = true, array $pk = ['id']): TableInfo
    {
        $info = [];
        foreach ($columns as $name => [$type, $length]) {
            $info[$name] = ['type' => $type, 'length' => $length, 'nullable' => true, 'float' => null,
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

        $this->assertSame([$finding], ValueChecks::scan($t, [['id' => 1, 'currency' => 'US ']], 'mysql', 'sqlite'));
        $this->assertSame([$finding], ValueChecks::scan($t, [['id' => 1, 'currency' => 'U ']], 'mysql', 'postgres'), 'shorter than Postgres would pad');
        $this->assertSame([], ValueChecks::scan($t, [['id' => 1, 'currency' => 'USD'], ['id' => 2, 'currency' => ' US']], 'mysql', 'sqlite'));
        // A Postgres CHAR(3) value padded to its length (an archive made before the Normaliser trimmed it): padding.
        $this->assertSame([], ValueChecks::scan($t, [['id' => 1, 'currency' => 'U  ']], 'mysql', 'postgres'));
        // Postgres keeps CHAR semantics (padding is ignored there) and SQLite stores the value as given.
        $pg = self::table(['id' => ['integer', null], 'currency' => ['character', 3]]);
        $this->assertSame([], ValueChecks::scan($pg, [['id' => 1, 'currency' => 'US ']], 'postgres', 'sqlite'));
        // A MySQL VARCHAR keeps trailing spaces.
        $this->assertSame([], ValueChecks::scan(self::table(['id' => ['int', null], 'v' => ['varchar', 3]]), [['id' => 1, 'v' => 'US ']], 'mysql', 'sqlite'));
    }

    public function testLimitCanBeRaised(): void
    {
        $t = self::table(['id' => ['integer', null], 'b' => ['text', null]]);
        $rows = array_map(fn (int $i) => ['id' => $i, 'b' => "\0"], range(1, 60));

        $this->assertCount(51, ValueChecks::scan($t, $rows, 'postgres', 'sqlite', 51));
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
