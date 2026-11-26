<?php
namespace Kanboard\Plugin\Lifeboat\Core\Data;

use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;

/**
 * One row as the archive stores it and the per-table hash reads it, the same whichever engine and PDO driver
 * produced it: pdo_mysql hands back strings, pdo_pgsql native ints and bools, pdo_sqlite whatever was stored.
 *
 * - integer and boolean columns (TableInfo's `int` flag; the Introspector holds the one type rule): int
 *   (true/false → 1/0, '12' → 12; BIGINT fits PHP's 64-bit int, so ids past 2^53 stay exact, and json_encode
 *   writes them as digits)
 * - NULL: null
 * - float columns: a string, Normaliser::float() at the column's precision
 * - fixed-length CHAR(n) columns (isFixedChar()): a string without its trailing spaces, which are padding there
 *   (Postgres pads 'en' to 'en   ', MySQL strips them, SQLite keeps what it was given)
 * - everything else: a string
 *
 * A value that doesn't fit its column (SQLite stores what it is given: 1.5 or '12a' in an INTEGER column, 'abc'
 * in NUMERIC) is kept as a string rather than coerced, so nothing is lost and a cross-engine check sees it.
 */
final class Normaliser
{
    /**
     * @param array<string, mixed> $row as PDO::FETCH_ASSOC returned it
     * @return array<string, int|string|null> sorted by column name
     */
    public static function row(array $row, TableInfo $t): array
    {
        $out = [];
        foreach ($row as $name => $value) {
            $name = (string) $name;
            if (!isset($t->columns[$name])) {
                throw new InvalidArgumentException('Column not in table');
            }
            $out[$name] = self::value($value, $t->columns[$name]);
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /** The row as one JSON line (no trailing newline). Invalid UTF-8 throws JsonException. */
    public static function line(array $normalisedRow): string
    {
        return json_encode($normalisedRow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * A float at 7 significant digits ('single', a 4-byte float: MySQL FLOAT, Postgres real) or 15 ('double'),
     * with -0 written as 0.
     */
    public static function float(int|float|string $v, string $precision): string
    {
        $format = match ($precision) {
            'single' => '%.7g',
            'double' => '%.15g',
            default => throw new InvalidArgumentException('Precision is single or double'),
        };
        $s = sprintf($format, (float) $v);

        return $s === '-0' ? '0' : $s;
    }

    /**
     * True for a fixed-length character type as the Introspector names it: Postgres `character` (bpchar), MySQL
     * and SQLite `char`. Not VARCHAR, whose trailing spaces are data.
     */
    public static function isFixedChar(string $type): bool
    {
        return in_array($type, ['character', 'char', 'bpchar', 'nchar'], true);
    }

    /** @param array{type: string, float: ?string, int: bool} $column */
    private static function value(mixed $v, array $column): int|string|null
    {
        if ($v === null) {
            return null;
        }
        if ($column['float'] !== null) {
            return is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? self::float($v, $column['float']) : self::text($v);
        }
        if ($column['int']) {
            if (is_int($v) || is_bool($v)) {
                return (int) $v;
            }
            if (is_string($v) && preg_match('/^-?(0|[1-9][0-9]*)$/', $v) && (string) (int) $v === $v) {
                return (int) $v;
            }
        }

        $text = self::text($v);

        return self::isFixedChar($column['type']) ? rtrim($text, ' ') : $text;
    }

    private static function text(mixed $v): string
    {
        return match (true) {
            is_string($v) => $v,
            is_bool($v) => $v ? '1' : '0',
            is_resource($v) => (string) stream_get_contents($v),
            default => (string) $v,
        };
    }
}
