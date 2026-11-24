<?php
namespace Kanboard\Plugin\Lifeboat\Core\Data;

use Generator;
use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use PDO;

/**
 * A table's raw rows in canonical order, the same on every engine.
 *
 * With an integer primary key (TableInfo::$intPrimaryKey) it pages by key: ORDER BY the key, then WHERE key > the
 * last one seen, $batch rows at a time, so a large table never sits in memory. Otherwise (a composite or text key,
 * or none) it loads the table and sorts in PHP by strcmp of the JSON-encoded normalised key tuple, or of the whole
 * normalised row when there is no key: byte order, so no engine's collation or case folding decides it.
 */
final class RowReader
{
    private readonly string $driver;

    public function __construct(private readonly PDO $pdo, private readonly TableInfo $t, private readonly int $batch = 1000)
    {
        if ($batch < 1) {
            throw new InvalidArgumentException('Batch must be at least 1');
        }
        $this->driver = Connection::driver($pdo);
    }

    /** @return Generator<int, array<string, mixed>> */
    public function rows(): Generator
    {
        return $this->t->intPrimaryKey ? $this->keyset() : $this->sorted();
    }

    private function keyset(): Generator
    {
        $table = $this->quote($this->t->name);
        $key = $this->t->primaryKey[0];
        $pk = $this->quote($key);
        $first = $this->pdo->prepare("SELECT * FROM $table ORDER BY $pk LIMIT $this->batch");
        $next = $this->pdo->prepare("SELECT * FROM $table WHERE $pk > ? ORDER BY $pk LIMIT $this->batch");

        $stmt = $first;
        $stmt->execute();
        while (true) {
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                yield $row;
            }
            if (count($rows) < $this->batch) {
                return;
            }
            $stmt = $next;
            $stmt->bindValue(1, self::pageKey(end($rows)[$key]), PDO::PARAM_INT);
            $stmt->execute();
        }
    }

    /**
     * The last key of a page as an int. A SQLite INT PRIMARY KEY that isn't a rowid alias holds whatever it was
     * given (NULL, text, a float, a value past PHP_INT_MAX stored as REAL); paging on (int) of that would loop or
     * skip rows, so it is refused.
     */
    private static function pageKey(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?(0|[1-9][0-9]*)$/', $value) && (string) (int) $value === $value) {
            return (int) $value;
        }

        throw new \UnexpectedValueException('Primary key value is not an integer');
    }

    private function sorted(): Generator
    {
        $rows = $this->pdo->query('SELECT * FROM '.$this->quote($this->t->name))->fetchAll(PDO::FETCH_ASSOC);
        $keys = [];
        foreach ($rows as $i => $row) {
            $normalised = Normaliser::row($row, $this->t);
            $keys[$i] = Normaliser::line($this->t->primaryKey === []
                ? array_values($normalised)
                : array_map(fn (string $c) => $normalised[$c], $this->t->primaryKey));
        }
        uksort($rows, fn (int $a, int $b) => strcmp($keys[$a], $keys[$b]) ?: $a <=> $b);

        yield from array_values($rows);
    }

    private function quote(string $identifier): string
    {
        return $this->driver === 'mysql'
            ? '`'.str_replace('`', '``', $identifier).'`'
            : '"'.str_replace('"', '""', $identifier).'"';
    }
}
