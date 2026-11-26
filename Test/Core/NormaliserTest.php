<?php
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use PHPUnit\Framework\TestCase;

/**
 * Row values as the archive and the per-table hash see them, whatever the engine's PDO driver handed back.
 */
class NormaliserTest extends TestCase
{
    private static function table(array $types): TableInfo
    {
        $columns = [];
        foreach ($types as $name => [$type, $float]) {
            // The Introspector's classification, for the types used here.
            $int = in_array($type, ['bigint', 'boolean', 'tinyint', 'integer', 'int', 'smallint', 'unsigned big int'], true);
            $columns[$name] = ['type' => $type, 'length' => null, 'nullable' => true, 'float' => $float, 'int' => $int,
                'fixed' => in_array($type, ['character', 'char'], true)];
        }

        return new TableInfo('t', $columns, ['id'], [], [], true, null);
    }

    public function testTypes(): void
    {
        $t = self::table([
            'id' => ['bigint', null],
            'is_active' => ['boolean', null],
            'is_open' => ['tinyint', null],
            'score' => ['integer', null],
            'big' => ['bigint', null],
            'note' => ['text', null],
            'title' => ['varchar', null],
            'time_spent' => ['real', 'single'],
            'rate' => ['double precision', 'double'],
            'missing' => ['integer', null],
        ]);

        $row = Normaliser::row([
            'title' => 'Emoji 🛟 and a ZWJ 👩‍💻',
            'id' => '12',
            'is_active' => true,
            'is_open' => false,
            'score' => 7,
            'big' => '9007199254740993',
            'note' => 42,
            'time_spent' => -0.0,
            'rate' => '1.5',
            'missing' => null,
        ], $t);

        $this->assertSame([
            'big' => 9007199254740993,
            'id' => 12,
            'is_active' => 1,
            'is_open' => 0,
            'missing' => null,
            'note' => '42',
            'rate' => '1.5',
            'score' => 7,
            'time_spent' => '0',
            'title' => 'Emoji 🛟 and a ZWJ 👩‍💻',
        ], $row);
        $this->assertSame(
            '{"big":9007199254740993,"id":12,"is_active":1,"is_open":0,"missing":null,"note":"42","rate":"1.5","score":7,"time_spent":"0","title":"Emoji 🛟 and a ZWJ 👩‍💻"}',
            Normaliser::line($row),
        );
    }

    public function testSqliteDeclaredTypesAndDriverStrings(): void
    {
        // SQLite declares INTEGER / INT / BIGINT; MySQL's emulated prepares hand back every value as a string.
        $t = self::table(['a' => ['int', null], 'b' => ['smallint', null], 'c' => ['numeric', 'double'], 'd' => ['float', 'single']]);

        $this->assertSame(['a' => -3, 'b' => 0, 'c' => '0', 'd' => '0.1'], Normaliser::row(['d' => '0.1', 'c' => 0, 'b' => '0', 'a' => '-3'], $t));
    }

    public function testIntFlagDecidesNotTheTypeName(): void
    {
        // Normaliser has no type rules of its own: a SQLite UNSIGNED BIG INT is an int because TableInfo says so,
        // and a column named like an int type but flagged otherwise stays text.
        $t = new TableInfo('t', [
            'a' => ['type' => 'unsigned big int', 'length' => null, 'nullable' => true, 'float' => null, 'int' => true],
            'b' => ['type' => 'interval', 'length' => null, 'nullable' => true, 'float' => null, 'int' => false],
        ], [], [], [], false, null);

        $this->assertSame(['a' => 5, 'b' => '5'], Normaliser::row(['a' => '5', 'b' => '5'], $t));
    }

    public function testValueThatDoesNotFitItsColumnStaysAString(): void
    {
        // SQLite stores whatever it is given; nothing is lost, so a cross-engine verify sees the difference.
        $t = self::table(['n' => ['integer', null], 'f' => ['numeric', 'double']]);

        $this->assertSame(['f' => 'abc', 'n' => '1.5'], Normaliser::row(['n' => 1.5, 'f' => 'abc'], $t));
        $this->assertSame(['f' => null, 'n' => '12a'], Normaliser::row(['n' => '12a', 'f' => null], $t));
    }

    public function testUnknownColumnThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Normaliser::row(['nope' => 1], self::table(['id' => ['integer', null]]));
    }

    public function testSinglePrecisionCollapses(): void
    {
        $this->assertSame(Normaliser::float(0.3, 'single'), Normaliser::float(0.1 + 0.2, 'single'));
        // %.15g already rounds 0.1 + 0.2 to 0.3, so the double pair that differs is MySQL's case: FLOAT 0.1 read
        // back through the binary protocol as the double 0.10000000149011612.
        $this->assertSame(Normaliser::float(0.1, 'single'), Normaliser::float(0.10000000149011612, 'single'));
        $this->assertSame('0.1', Normaliser::float(0.10000000149011612, 'single'));
        $this->assertNotSame(Normaliser::float(0.1, 'double'), Normaliser::float(0.10000000149011612, 'double'));
        $this->assertSame('0.100000001490116', Normaliser::float(0.10000000149011612, 'double'));
    }

    public function testFloatFormats(): void
    {
        $this->assertSame('0', Normaliser::float(-0.0, 'double'));
        $this->assertSame('0', Normaliser::float('-0', 'single'));
        $this->assertSame('-1.5', Normaliser::float('-1.5', 'single'));
        $this->assertSame('3', Normaliser::float(3, 'double'));
        // The shortest decimal naming the same 4-byte float: 1234567.89 is stored as 1234567.875.
        $this->assertSame('1234567.9', Normaliser::float(1234567.89, 'single'));
    }

    public function testSingleRoundsOnceThroughFloat32(): void
    {
        // Review I1: %.7g on the archive's double and %.7g on the stored float32 differ when the value sits across
        // a 7-digit midpoint: 1.1234565 printed 1.123457 from the double and 1.123456 from its float32.
        $stored = unpack('g', pack('g', 1.1234565))[1];
        $this->assertSame(1.1234564781188965, $stored);
        $this->assertSame(Normaliser::float(1.1234565, 'single'), Normaliser::float($stored, 'single'));
        $this->assertSame('1.1234565', Normaliser::float('1.1234565', 'single'));
        $this->assertSame('0.12345679', Normaliser::float(0.123456789, 'single'));
        $this->assertSame('0.12345679', Normaliser::float(0.12345679104328156, 'single'));
        // Idempotent: the hasher re-applies it to a value already formatted.
        $this->assertSame('0.12345679', Normaliser::float(Normaliser::float(0.123456789, 'single'), 'single'));
        // An archive made before the fix holds %.7g text; restored, the target stores that text's float32.
        $this->assertSame(Normaliser::float('1.123457', 'single'), Normaliser::float(unpack('g', pack('g', 1.123457))[1], 'single'));
        // Never fewer digits than the integer part: no exponent where the plain number is as short.
        $this->assertSame('466880', Normaliser::float(466880, 'single'));
        $this->assertSame('8600280', Normaliser::float(8600280, 'single'));
        // Every value in a sweep agrees with its float32.
        mt_srand(17);
        for ($i = 0; $i < 20000; $i++) {
            $v = round(mt_rand(0, 10 ** 9) / 10 ** 7, 8);
            $this->assertSame(Normaliser::float($v, 'single'), Normaliser::float(unpack('g', pack('g', $v))[1], 'single'), (string) $v);
        }
    }

    public function testSingleNeverTurnsAFiniteValueIntoInfinity(): void
    {
        // Task 17 re-review: past FLT_MAX the float32 is INF, which wrote 'INF' (and every such value alike). No
        // float32 holds the value, so it keeps its double text; the pre-flight refuses it into a 4-byte column.
        $this->assertSame('1.0e+39', Normaliser::float(1e39, 'single'));
        $this->assertSame('-3.5e+38', Normaliser::float('-3.5e38', 'single'));
        $this->assertNotSame(Normaliser::float(1e39, 'single'), Normaliser::float(2e39, 'single'));
        $this->assertSame('3.40282347e+38', Normaliser::float(3.4028234663852886e38, 'single'), 'FLT_MAX itself still fits');
        foreach ([1e39, -1e39, 3.5e38, '1e300', PHP_FLOAT_MAX] as $v) {
            $text = Normaliser::float($v, 'single');
            $this->assertDoesNotMatchRegularExpression('/inf|nan/i', $text, (string) $v);
            $this->assertSame($text, Normaliser::float($text, 'single'), 'idempotent');
        }
        // A value that already is an infinity or NaN (pdo_pgsql reads a real 'Infinity' as INF) is written as the
        // double path writes it, so the two precisions and older archives agree.
        $this->assertSame(Normaliser::float(INF, 'double'), Normaliser::float(INF, 'single'));
        $this->assertSame(Normaliser::float(-INF, 'double'), Normaliser::float(-INF, 'single'));
        $this->assertSame(Normaliser::float(NAN, 'double'), Normaliser::float(NAN, 'single'));
    }

    public function testUnknownPrecisionThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Normaliser::float(1.0, 'half');
    }

    public function testFixedLengthCharDropsItsPadding(): void
    {
        // Postgres pads CHAR(n) with spaces ('en' in a CHAR(5) reads 'en   ') and MySQL strips them: on those two a
        // fixed-length column's trailing spaces are padding (the Introspector's `fixed` flag).
        $t = self::table(['id' => ['integer', null], 'language' => ['character', null], 'currency' => ['char', null],
            'name' => ['character varying', null], 'body' => ['text', null]]);

        $this->assertSame(['body' => 'b  ', 'currency' => 'US', 'id' => 1, 'language' => '', 'name' => 'n  '],
            Normaliser::row(['id' => 1, 'language' => '     ', 'currency' => 'US ', 'name' => 'n  ', 'body' => 'b  '], $t));
        $this->assertSame(' x', Normaliser::row(['language' => ' x   '], $t)['language'], 'leading spaces are data');
    }

    public function testSqliteCharKeepsTrailingSpaces(): void
    {
        // Ruling R48: SQLite stores a CHAR(n) value as given, so its trailing spaces are data, never trimmed.
        $sqlite = new TableInfo('t', ['code' => ['type' => 'char', 'length' => 3, 'nullable' => true, 'float' => null, 'int' => false, 'fixed' => false]], [], [], [], false, null);

        $this->assertSame(['code' => 'US '], Normaliser::row(['code' => 'US '], $sqlite));
    }

    public function testLineRefusesInvalidUtf8(): void
    {
        $this->expectException(JsonException::class);
        Normaliser::line(['t' => "\xC3\x28"]);
    }
}
