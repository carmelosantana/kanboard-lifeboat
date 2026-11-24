<?php
namespace Kanboard\Plugin\Lifeboat\Core\Data;

use InvalidArgumentException;

/**
 * The per-table hash in the manifest: SHA-256 over Normaliser::line() . "\n" per row, rows in canonical order
 * (RowReader). Comparable across engines once both sides use the same columns (the intersection: a SQLite-only
 * legacy column is left out) and the same float precision (Decision 13: a column that is single precision on
 * either side is compared at single precision).
 */
final class TableHasher
{
    /**
     * @param iterable<array<string, int|string|null>> $normalisedRows Normaliser::row() output, in canonical order
     * @param string[] $columns the columns to hash; their order doesn't matter (rows are projected by name)
     * @param array<string, string> $floatPrecision column => 'single'|'double', re-applied to that column's value
     * @return string lowercase hex digest
     */
    public static function hash(iterable $normalisedRows, array $columns, array $floatPrecision): string
    {
        sort($columns, SORT_STRING);
        $ctx = hash_init('sha256');
        foreach ($normalisedRows as $row) {
            $projected = [];
            foreach ($columns as $column) {
                if (!array_key_exists($column, $row)) {
                    throw new InvalidArgumentException('Row lacks a hashed column');
                }
                $value = $row[$column];
                // Only numbers: text the Normaliser kept ('abc', Postgres 'Infinity') must not become "0".
                if (is_string($value) && is_numeric($value) && isset($floatPrecision[$column])) {
                    $value = Normaliser::float($value, $floatPrecision[$column]);
                }
                $projected[$column] = $value;
            }
            hash_update($ctx, Normaliser::line($projected)."\n");
        }

        return hash_final($ctx);
    }
}
