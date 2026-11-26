<?php
namespace Kanboard\Plugin\Lifeboat\Core\Data;

use InvalidArgumentException;

/**
 * The per-table hash in the manifest: SHA-256 over Normaliser::line() . "\n" per row, rows in canonical order
 * (RowReader). Comparable across engines once both sides use the same columns (the intersection: a SQLite-only
 * legacy column is left out) and the same float precision (Decision 13: a column that is single precision on
 * either side is compared at single precision). A restore also compares a column that is fixed-length CHAR on the
 * target without trailing spaces ($padded).
 */
final class TableHasher
{
    /** @var string[] sorted */
    private array $columns;
    private \HashContext $ctx;
    private int $rows = 0;
    private ?string $digest = null;
    /** @var array<string, int> */
    private array $padded;

    /**
     * Incremental form of hash(): add() each row in canonical order, then digest(). The archive writer stores
     * the line add() returns, so the JSONL it writes is exactly the bytes hashed.
     *
     * @param string[] $columns the columns to hash; their order doesn't matter (rows are projected by name)
     * @param array<string, string> $floatPrecision column => 'single'|'double', re-applied to that column's value
     * @param list<string> $padded columns compared without trailing spaces: fixed-length CHAR(n) on the target
     *     (Normaliser::isFixedChar()), where the engine pads or strips them
     */
    public function __construct(array $columns, private readonly array $floatPrecision, array $padded = [])
    {
        $this->padded = array_flip($padded);
        sort($columns, SORT_STRING);
        $this->columns = $columns;
        $this->ctx = hash_init('sha256');
    }

    /**
     * @param iterable<array<string, int|string|null>> $normalisedRows Normaliser::row() output, in canonical order
     * @param string[] $columns
     * @param array<string, string> $floatPrecision
     * @param list<string> $padded
     * @return string lowercase hex digest
     */
    public static function hash(iterable $normalisedRows, array $columns, array $floatPrecision, array $padded = []): string
    {
        $h = new self($columns, $floatPrecision, $padded);
        foreach ($normalisedRows as $row) {
            $h->add($row);
        }

        return $h->digest();
    }

    /**
     * Hashes one row and returns its line (no trailing newline): the row projected onto the columns, sorted by
     * name, float precision re-applied. Invalid UTF-8 throws JsonException.
     *
     * @param array<string, int|string|null> $row
     */
    public function add(array $row): string
    {
        if ($this->digest !== null) {
            throw new \LogicException('Hash already finished');
        }
        $projected = [];
        foreach ($this->columns as $column) {
            if (!array_key_exists($column, $row)) {
                throw new InvalidArgumentException('Row lacks a hashed column');
            }
            $value = $row[$column];
            // Only numbers: text the Normaliser kept ('abc', Postgres 'Infinity') must not become "0".
            if (is_string($value) && is_numeric($value) && isset($this->floatPrecision[$column])) {
                $value = Normaliser::float($value, $this->floatPrecision[$column]);
            } elseif (is_string($value) && isset($this->padded[$column])) {
                $value = rtrim($value, ' ');
            }
            $projected[$column] = $value;
        }
        $line = Normaliser::line($projected);
        hash_update($this->ctx, $line."\n");
        $this->rows++;

        return $line;
    }

    public function rows(): int
    {
        return $this->rows;
    }

    /** Lowercase hex digest; later calls return the same value. */
    public function digest(): string
    {
        return $this->digest ??= hash_final($this->ctx);
    }
}
