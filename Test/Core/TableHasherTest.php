<?php
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use PHPUnit\Framework\TestCase;

/**
 * The per-table hash: SHA-256 over one normalised JSON line per row, in the order given.
 */
class TableHasherTest extends TestCase
{
    private const ROWS = [
        ['id' => 1, 'time_spent' => '0.100000001490116', 'title' => 'a'],
        ['id' => 2, 'time_spent' => '0.5', 'title' => 'b'],
    ];

    public function testDigestIsOverLinesInOrder(): void
    {
        $expected = hash('sha256', Normaliser::line(self::ROWS[0])."\n".Normaliser::line(self::ROWS[1])."\n");

        $this->assertSame($expected, TableHasher::hash(self::ROWS, ['id', 'time_spent', 'title'], []));
        $this->assertSame(hash('sha256', ''), TableHasher::hash([], ['id'], []));
    }

    public function testOrderMatters(): void
    {
        $columns = ['id', 'time_spent', 'title'];

        $this->assertNotSame(
            TableHasher::hash(self::ROWS, $columns, []),
            TableHasher::hash(array_reverse(self::ROWS), $columns, []),
        );
    }

    public function testProjectionIgnoresExtraColumns(): void
    {
        $extra = array_map(fn (array $row) => $row + ['is_admin' => 1], self::ROWS);

        $this->assertSame(TableHasher::hash(self::ROWS, ['id', 'title'], []), TableHasher::hash($extra, ['id', 'title'], []));
        $this->assertNotSame(TableHasher::hash(self::ROWS, ['id', 'title'], []), TableHasher::hash(self::ROWS, ['id', 'time_spent', 'title'], []));
    }

    public function testProjectionOrderIsByName(): void
    {
        $this->assertSame(TableHasher::hash(self::ROWS, ['title', 'id'], []), TableHasher::hash(self::ROWS, ['id', 'title'], []));
    }

    public function testFloatPrecisionOverride(): void
    {
        // The same value read from a MySQL FLOAT (single) and a SQLite REAL (double): equal once both are single.
        $mysql = [['id' => 1, 'time_spent' => '0.100000001490116']];
        $sqlite = [['id' => 1, 'time_spent' => '0.1']];
        $columns = ['id', 'time_spent'];

        $this->assertNotSame(TableHasher::hash($mysql, $columns, []), TableHasher::hash($sqlite, $columns, []));
        $this->assertSame(
            TableHasher::hash($mysql, $columns, ['time_spent' => 'single']),
            TableHasher::hash($sqlite, $columns, ['time_spent' => 'single']),
        );
        $this->assertSame(
            TableHasher::hash([['id' => 1, 'time_spent' => null]], $columns, ['time_spent' => 'single']),
            TableHasher::hash([['id' => 1, 'time_spent' => null]], $columns, []),
        );
    }

    public function testPaddedColumnsIgnoreTrailingSpaces(): void
    {
        // A fixed-length CHAR column on the target: an archive's 'US ' (SQLite TEXT, or Postgres padding kept by
        // an older archive) and the target's 'US' hash alike there, and only there.
        $columns = ['currency', 'id'];
        $archive = [['id' => 1, 'currency' => 'US ']];
        $target = [['id' => 1, 'currency' => 'US']];

        $this->assertNotSame(TableHasher::hash($archive, $columns, []), TableHasher::hash($target, $columns, []));
        $this->assertSame(TableHasher::hash($archive, $columns, [], ['currency']), TableHasher::hash($target, $columns, [], ['currency']));
        $this->assertNotSame(TableHasher::hash([['id' => 1, 'currency' => ' US']], $columns, [], ['currency']), TableHasher::hash($target, $columns, [], ['currency']));
        $this->assertSame('{"currency":"US","id":1}', (new TableHasher($columns, [], ['currency']))->add($archive[0]));
    }

    public function testOverrideLeavesNonNumericTextAlone(): void
    {
        // Normaliser keeps a value that isn't a number as text ('abc' in SQLite NUMERIC, Postgres 'Infinity');
        // the override must not turn it into "0" and make it hash like a real 0.
        $columns = ['id', 'time_spent'];
        $single = ['time_spent' => 'single'];

        foreach (['abc', 'Infinity', 'NaN', '-Infinity'] as $text) {
            $this->assertNotSame(
                TableHasher::hash([['id' => 1, 'time_spent' => '0']], $columns, $single),
                TableHasher::hash([['id' => 1, 'time_spent' => $text]], $columns, $single),
                $text,
            );
            $this->assertSame(
                TableHasher::hash([['id' => 1, 'time_spent' => $text]], $columns, []),
                TableHasher::hash([['id' => 1, 'time_spent' => $text]], $columns, $single),
                $text,
            );
        }
    }

    public function testIncrementalMatchesHashAndReturnsTheHashedLine(): void
    {
        // The archive writer streams each row through add() and stores the returned line, so the JSONL it
        // writes is exactly the bytes hashed (projected, columns by name, float precision re-applied).
        $columns = ['title', 'id', 'time_spent'];
        $single = ['time_spent' => 'single'];
        $h = new TableHasher($columns, $single);
        $lines = [];
        foreach (self::ROWS as $row) {
            $lines[] = $h->add($row + ['extra' => 1]);
        }

        $this->assertSame('{"id":1,"time_spent":"0.1","title":"a"}', $lines[0]);
        $this->assertSame(2, $h->rows());
        $this->assertSame(TableHasher::hash(self::ROWS, $columns, $single), $h->digest());
        $this->assertSame(hash('sha256', implode("\n", $lines)."\n"), $h->digest());
    }

    public function testMissingColumnThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TableHasher::hash(self::ROWS, ['id', 'nope'], []);
    }
}
