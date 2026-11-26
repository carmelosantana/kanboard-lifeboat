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
 *
 * MariaDB hands a FLOAT column back as text rounded to 6 significant digits (10.11: 0.123456789 stored as the
 * float32 0.12345679 reads 0.123457), less than a float32 holds; MySQL 8 sends the shortest text that round-trips.
 * So on either a FLOAT column is read as (col + 0E0), a DOUBLE expression holding the stored float32 exactly, which
 * every MySQL and MariaDB version accepts (CAST(… AS DOUBLE) needs MySQL 8.0.17). Every other column is read as is.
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
        $select = $this->select();
        $first = $this->pdo->prepare("SELECT $select FROM $table ORDER BY $pk LIMIT $this->batch");
        $next = $this->pdo->prepare("SELECT $select FROM $table WHERE $pk > ? ORDER BY $pk LIMIT $this->batch");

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
        $rows = $this->pdo->query('SELECT '.$this->select().' FROM '.$this->quote($this->t->name))->fetchAll(PDO::FETCH_ASSOC);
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

    /** The select list: `*`, except on MySQL with a FLOAT column, which is read as (col + 0E0). */
    private function select(): string
    {
        $singles = $this->driver === 'mysql' ? array_filter($this->t->columns, fn (array $c) => $c['float'] === 'single') : [];
        if ($singles === []) {
            return '*';
        }
        $list = [];
        foreach ($this->t->columns as $name => $column) {
            $q = $this->quote((string) $name);
            $list[] = isset($singles[$name]) ? "($q + 0E0) AS $q" : $q;
        }

        return implode(', ', $list);
    }

    private function quote(string $identifier): string
    {
        return Connection::quoteIdentifier($this->driver, $identifier);
    }
}
