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
            $columns[$name] = ['type' => $type, 'length' => null, 'nullable' => true, 'float' => $float, 'int' => $int];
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
        $this->assertSame('1234568', Normaliser::float(1234567.89, 'single'));
    }

    public function testUnknownPrecisionThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Normaliser::float(1.0, 'half');
    }

    public function testFixedLengthCharDropsItsPadding(): void
    {
        // Postgres pads CHAR(n) with spaces ('en' in users.language CHAR(5) reads 'en   '), MySQL strips them and
        // SQLite keeps what it was given: trailing spaces in a fixed-length column are padding on every engine.
        $t = self::table(['id' => ['integer', null], 'language' => ['character', null], 'currency' => ['char', null],
            'name' => ['character varying', null], 'body' => ['text', null]]);

        $this->assertSame(['body' => 'b  ', 'currency' => 'US', 'id' => 1, 'language' => '', 'name' => 'n  '],
            Normaliser::row(['id' => 1, 'language' => '     ', 'currency' => 'US ', 'name' => 'n  ', 'body' => 'b  '], $t));
        $this->assertSame(' x', Normaliser::row(['language' => ' x   '], $t)['language'], 'leading spaces are data');
        $this->assertTrue(Normaliser::isFixedChar('character') && Normaliser::isFixedChar('char') && Normaliser::isFixedChar('bpchar'));
        $this->assertFalse(Normaliser::isFixedChar('character varying') || Normaliser::isFixedChar('varchar') || Normaliser::isFixedChar('text'));
    }

    public function testLineRefusesInvalidUtf8(): void
    {
        $this->expectException(JsonException::class);
        Normaliser::line(['t' => "\xC3\x28"]);
    }
}
