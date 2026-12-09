<?php
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use PHPUnit\Framework\TestCase;

/**
 * Raw rows in canonical order: keyset pages on an integer primary key, a PHP sort otherwise.
 */
class RowReaderTest extends TestCase
{
    private static function memory(string ...$sql): PDO
    {
        $pdo = Connection::open(['driver' => 'sqlite', 'filename' => ':memory:']);
        foreach ($sql as $statement) {
            $pdo->exec($statement);
        }

        return $pdo;
    }

    private static function read(PDO $pdo, string $table, int $batch = 1000): array
    {
        return iterator_to_array((new RowReader($pdo, (new Introspector($pdo))->table($table), $batch))->rows(), false);
    }

    public function testKeysetCoversAllRowsAcrossBatches(): void
    {
        $pdo = self::memory(
            'CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)',
            // Out of key order, negative ids included.
            "INSERT INTO t (id, name) VALUES (5, 'e'), (-2, 'a'), (3, 'c'), (4, 'd'), (1, 'b')",
        );

        $this->assertSame([-2, 1, 3, 4, 5], array_column(self::read($pdo, 't', 2), 'id'));
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], array_column(self::read($pdo, 't', 2), 'name'));
        $this->assertSame([-2, 1, 3, 4, 5], array_column(self::read($pdo, 't', 5), 'id'));
        $this->assertSame([-2, 1, 3, 4, 5], array_column(self::read($pdo, 't', 1), 'id'));
    }

    public function testKeysetOrderIsNumericNotPhysical(): void
    {
        // INT PRIMARY KEY (not INTEGER) is no rowid alias: rows sit in insertion order, the key in an index. A
        // scan without ORDER BY would answer 10, 9, 100.
        $pdo = self::memory(
            'CREATE TABLE t (n INT PRIMARY KEY NOT NULL, label TEXT)',
            "INSERT INTO t VALUES (10, 'x'), (9, 'y'), (100, 'z')",
        );

        $this->assertSame([9, 10, 100], array_column(self::read($pdo, 't', 2), 'n'));
    }

    public function testCompositeKeySortsByNormalisedKeyTuple(): void
    {
        $pdo = self::memory(
            'CREATE TABLE j (a INTEGER NOT NULL, b TEXT NOT NULL, PRIMARY KEY (a, b))',
            "INSERT INTO j VALUES (2, 'b'), (10, 'a'), (2, 'B'), (1, 'z')",
        );

        // strcmp of the JSON tuple: [1,…] < [10,…] < [2,…]; byte order puts 'B' before 'b'. Engine-independent.
        $this->assertSame([[1, 'z'], [10, 'a'], [2, 'B'], [2, 'b']], array_map(fn (array $r) => [$r['a'], $r['b']], self::read($pdo, 'j', 2)));
    }

    public function testNoKeySortsByAllColumns(): void
    {
        $pdo = self::memory(
            'CREATE TABLE n (x TEXT, y INTEGER)',
            "INSERT INTO n VALUES ('b', 1), ('a', 2), ('a', 1), ('a', 1)",
        );

        $this->assertSame([['a', 1], ['a', 1], ['a', 2], ['b', 1]], array_map(fn (array $r) => [$r['x'], $r['y']], self::read($pdo, 'n')));
    }

    /**
     * 0.3.2: a production backup died at PHP's 128 MB limit here. A page of 1000 wide rows (comments, artifacts) was
     * held whole, with the previous page still referenced while the next was fetched. Pages now shrink to about
     * RowReader::PAGE_BYTES of row data, so 200 rows of 1 MB each stream in far less than one page's worth.
     */
    public function testWideRowsStreamInBoundedMemory(): void
    {
        $pdo = self::memory(
            'CREATE TABLE t (id INTEGER PRIMARY KEY, body TEXT)',
            'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 200) INSERT INTO t (id, body) SELECT i, hex(randomblob(512 * 1024)) FROM n',
        );
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $count = 0;
        $last = 0;
        foreach ((new RowReader($pdo, (new Introspector($pdo))->table('t')))->rows() as $row) {
            $this->assertSame(1024 * 1024, strlen($row['body']));
            $this->assertSame($last + 1, (int) $row['id']);
            $last = (int) $row['id'];
            $count++;
        }
        $this->assertSame(200, $count);
        $this->assertLessThan(48 * 1024 * 1024, memory_get_peak_usage() - $base, 'about PAGE_BYTES of rows at a time, not 200 MB');
    }

    public function testEmptyTable(): void
    {
        $pdo = self::memory('CREATE TABLE t (id INTEGER PRIMARY KEY)', 'CREATE TABLE j (a INTEGER, b INTEGER, PRIMARY KEY (a, b))');

        $this->assertSame([], self::read($pdo, 't', 2));
        $this->assertSame([], self::read($pdo, 'j', 2));
    }

    /** @dataProvider unpageableKeys */
    public function testKeysetThrowsOnKeyThatIsNoInt(string $insert): void
    {
        // A SQLite INT PRIMARY KEY that isn't a rowid alias stores what it's given: NULL, text, a float, or a value
        // past PHP_INT_MAX (as REAL). Paging on (int) of it would loop or skip rows, so the reader refuses.
        $pdo = self::memory('CREATE TABLE t (n INT PRIMARY KEY, label TEXT)', "INSERT INTO t VALUES (1, 'a'), (2, 'b')", $insert);

        $this->expectException(UnexpectedValueException::class);
        self::read($pdo, 't', 1);
    }

    public static function unpageableKeys(): array
    {
        return [
            'null' => ["INSERT INTO t VALUES (NULL, 'n')"],
            'text' => ["INSERT INTO t VALUES ('zz', 't')"],
            'float' => ["INSERT INTO t VALUES (3.5, 'f')"],
            'past PHP_INT_MAX' => ["INSERT INTO t VALUES (99999999999999999999, 'big')"],
        ];
    }

    public function testBatchMustBePositive(): void
    {
        $pdo = self::memory('CREATE TABLE t (id INTEGER PRIMARY KEY)');

        $this->expectException(InvalidArgumentException::class);
        new RowReader($pdo, (new Introspector($pdo))->table('t'), 0);
    }
}
