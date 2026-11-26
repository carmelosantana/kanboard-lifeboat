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
 * - fixed-length CHAR(n) columns on MySQL and Postgres (TableInfo's `fixed` flag): a string without its trailing
 *   spaces, which are padding there (Postgres pads 'en' to 'en   ', MySQL strips them). Never on SQLite, which
 *   keeps what it was given (ruling R48).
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
     * A float as text, with -0 written as 0. 'double': 15 significant digits. 'single' (a 4-byte float: MySQL
     * FLOAT, Postgres real): the value is rounded to a float32 first, once, and written as the shortest decimal that
     * names that same float32 (at most 9 digits), so the archive's double and the float32 the target stored from it
     * write alike. Rounding the double straight to 7 digits did not (review I1): 1.1234565 gave 1.123457, its
     * float32 1.123456. Re-applying it to its own output gives the same text. A finite value no float32 holds
     * (past FLT_MAX) is never written as INF: it keeps its double's own digits, and the pre-flight refuses it into a
     * 4-byte column (ValueChecks, float_range). A value that already is an infinity or NaN (pdo_pgsql reads a real
     * 'Infinity' as INF) is written as 'double' writes it, so both precisions and older archives agree.
     */
    public static function float(int|float|string $v, string $precision): string
    {
        $s = match ($precision) {
            'single' => self::single((float) $v),
            'double' => sprintf('%.15g', (float) $v),
            default => throw new InvalidArgumentException('Precision is single or double'),
        };

        return $s === '-0' ? '0' : $s;
    }

    /**
     * The fewest significant digits (up to 9, which always round-trips a float32) that read back as the same
     * float32, but never fewer than the integer part's digits, so 466880 stays 466880 rather than %g's 4.6688e+5.
     */
    private static function single(float $v): string
    {
        $f = self::float32($v);
        if (!is_finite($f)) {
            return self::outOfRange($v);
        }
        $intDigits = $f == 0.0 || !is_finite($f) ? 1 : max(1, (int) floor(log10(abs($f))) + 1);
        for ($digits = 1; $digits < 9; $digits++) {
            if (self::float32((float) sprintf('%.'.$digits.'g', $f)) === $f) {
                break;
            }
        }

        return sprintf('%.'.min(9, max($digits, $intDigits)).'g', $f);
    }

    /**
     * A value no float32 holds: an infinity or NaN as 'double' writes it, else the fewest digits from 15 up that
     * read back as the same double (so the text never rounds past DBL_MAX into INF on the next pass).
     */
    private static function outOfRange(float $v): string
    {
        if (!is_finite($v)) {
            return sprintf('%.15g', $v);
        }
        for ($digits = 15; $digits < 17; $digits++) {
            $s = sprintf('%.'.$digits.'g', $v);
            if ((float) $s === $v) {
                return $s;
            }
        }

        return sprintf('%.17g', $v);
    }

    private static function float32(float $v): float
    {
        return unpack('g', pack('g', $v))[1];
    }

    /** @param array{type: string, float: ?string, int: bool, fixed?: bool} $column */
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

        return ($column['fixed'] ?? false) ? rtrim($text, ' ') : $text;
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
