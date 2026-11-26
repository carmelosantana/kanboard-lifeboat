<?php
namespace Kanboard\Plugin\Lifeboat\Core\Copy;

use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;

/**
 * The cross-engine value scan (Decision 13: lossy values refuse, never truncate): archive values the target
 * engine would refuse, cut short or mangle, found before anything is written.
 *
 * - length_exceeded: longer than the target column's `length`. MySQL counts characters for CHAR and VARCHAR but
 *   reports a TEXT or BLOB type's limit in bytes (TINYTEXT 255, TEXT 65535 and up: Task 3 deferred item 6), so
 *   those compare bytes; Postgres counts characters. SQLite enforces no length, so a SQLite target is never
 *   checked. Also length_exceeded with `reason: trailing_space` (ruling R48): a value ending in spaces going into a
 *   MySQL fixed-length CHAR column, which strips them. The exception is padding: a value exactly the column's
 *   length, and only when $charPadding says the rows may hold Postgres CHAR(n) padding (mayHoldCharPadding(): a
 *   Postgres archive made by Lifeboat before 0.2.0, whose Normaliser did not trim it). Anywhere else the exception
 *   would only let a Postgres VARCHAR value with trailing spaces into a MySQL CHAR, so it is off.
 *   Also length_exceeded with `reason: float_range`: a value a 4-byte float column (the target's `float` is
 *   single: MySQL FLOAT, Postgres real) cannot hold: a number past FLT_MAX in size, an infinity or NaN. A MySQL
 *   DOUBLE holds no infinity or NaN either (a Postgres double precision can), so those refuse there too.
 *   Also length_exceeded with `reason: not_integer` or `not_number` (final review I3, ruling R52), on a MySQL or
 *   Postgres target: text in an integer column that is not a whole number it holds ('12a', '', '1.5', past the
 *   64-bit range), or text in a float column that is not a number ('abc', ''; an infinity or NaN is float_range's).
 *   SQLite keeps such text in any column; MySQL (strict) and Postgres refuse it at INSERT.
 * - nul_in_text (Postgres target only): a value holding "\0". Postgres text cannot hold one, and pdo_pgsql would cut
 *   the value at it without an error.
 * - invalid_utf8 (any target): a value that fails mb_check_encoding. Its length means nothing, so it is not also
 *   length-checked.
 *
 * Only the target's columns are scanned (a dropped column is never copied). A finding is {code, table, column, id}
 * (plus `reason`: trailing_space, float_range, not_integer, not_number) and never the value. `id` is the row's key
 * only when the target's primary key is one integer column; a text key may be a secret (password_reset.token,
 * invites' token), so it is null then. At most $limit (LIMIT by default) findings per code: the scan stops once
 * every code it can raise has reached it.
 */
final class ValueChecks
{
    public const LIMIT = 50;

    /** The largest finite 4-byte float. */
    public const FLT_MAX = 3.4028234663852886e38;

    /** The first Lifeboat version whose Normaliser trims Postgres CHAR(n) padding (Task 17). */
    private const TRIMS_CHAR_PADDING = '0.2.0';

    /** MySQL types whose information_schema length is in bytes. */
    private const MYSQL_BYTE_TYPES = ['tinytext', 'text', 'mediumtext', 'longtext', 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'];

    /**
     * @param iterable<array<string, int|string|null>> $rows the archive's normalised rows of the table
     * @param string $targetEngine Connection::driver() name: sqlite, mysql or postgres
     * @param bool $charPadding the rows may hold Postgres CHAR(n) padding (mayHoldCharPadding()), for the
     *     trailing_space exception
     * @param int $limit findings kept per code (the pre-flight asks for one more, to tell a cut-off list)
     * @return list<array{code: string, table: string, column: string, id: ?int, reason?: string}>
     */
    public static function scan(TableInfo $target, iterable $rows, string $targetEngine, bool $charPadding = false, int $limit = self::LIMIT): array
    {
        $codes = $targetEngine === 'postgres' ? ['length_exceeded', 'nul_in_text', 'invalid_utf8'] : ['length_exceeded', 'invalid_utf8'];
        $count = array_fill_keys($codes, 0);
        $findings = [];
        $key = $target->intPrimaryKey ? $target->primaryKey[0] : null;
        foreach ($rows as $row) {
            $id = $key !== null && is_int($row[$key] ?? null) ? $row[$key] : null;
            foreach ($row as $column => $value) {
                $column = (string) $column;
                if (!is_string($value) || !isset($target->columns[$column])) {
                    continue;
                }
                foreach (self::problems($value, $target->columns[$column], $targetEngine, $charPadding) as [$code, $reason]) {
                    if ($count[$code] < $limit) {
                        $count[$code]++;
                        $findings[] = ['code' => $code, 'table' => $target->name, 'column' => $column, 'id' => $id]
                            + ($reason === null ? [] : ['reason' => $reason]);
                    }
                }
            }
            if (min($count) >= $limit) {
                break;
            }
        }

        return $findings;
    }

    /**
     * True when the archive's rows may hold Postgres CHAR(n) padding: a Postgres archive whose manifest lists
     * Lifeboat below 0.2.0. No Lifeboat entry, another engine or a newer Lifeboat: false.
     */
    public static function mayHoldCharPadding(Manifest $m): bool
    {
        if ($m->sourceEngine !== 'postgres') {
            return false;
        }
        foreach ($m->plugins as $p) {
            if (strtolower($p['name']) === 'lifeboat') {
                return version_compare($p['version'], self::TRIMS_CHAR_PADDING, '<');
            }
        }

        return false;
    }

    /**
     * @param array{type: string, length: ?int, float?: ?string, fixed?: bool} $column
     * @return list<array{0: string, 1: ?string}> code and reason
     */
    private static function problems(string $value, array $column, string $engine, bool $charPadding): array
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return [['invalid_utf8', null]];
        }
        $float = $column['float'] ?? null;
        if (($float === 'single' && !self::fitsSingle($value))
            || ($float === 'double' && $engine === 'mysql' && !self::isFinite($value))) {
            return [['length_exceeded', 'float_range']];
        }
        if ($engine !== 'sqlite') {
            if ($float !== null && !is_numeric($value) && self::isFinite($value)) {
                return [['length_exceeded', 'not_number']];
            }
            if ($float === null && ($column['int'] ?? false) && !self::isInteger($value)) {
                return [['length_exceeded', 'not_integer']];
            }
        }
        $found = [];
        if ($engine === 'postgres' && $column['type'] !== 'bytea' && str_contains($value, "\0")) {
            $found[] = ['nul_in_text', null];
        }
        if ($column['length'] !== null && $engine !== 'sqlite') {
            $bytes = $engine === 'mysql' && in_array($column['type'], self::MYSQL_BYTE_TYPES, true);
            $length = $bytes ? strlen($value) : mb_strlen($value, 'UTF-8');
            if ($length > $column['length']) {
                $found[] = ['length_exceeded', null];
            } elseif ($engine === 'mysql' && ($column['fixed'] ?? false) && str_ends_with($value, ' ')
                && !($charPadding && $length === $column['length'])) {
                $found[] = ['length_exceeded', 'trailing_space'];
            }
        }

        return $found;
    }

    /** Text an integer column holds as the same number: canonical digits within PHP's (64-bit) integer range. */
    private static function isInteger(string $value): bool
    {
        return preg_match('/^-?(0|[1-9][0-9]*)$/D', $value) === 1 && (string) (int) $value === $value;
    }

    /**
     * A numeric value a 4-byte float holds: |v| at most FLT_MAX. An infinity or NaN, as a number ('1e999') or as
     * text ('INF', '-Infinity', 'NaN'), does not. Other text is not a number at all, and not this check's to judge.
     */
    private static function fitsSingle(string $value): bool
    {
        return self::isFinite($value) && (!is_numeric($value) || abs((float) $value) <= self::FLT_MAX);
    }

    /**
     * Not an infinity or NaN, as a number ('1e999') or as text ('INF', '-Infinity', 'NaN'). Other text is not a
     * number at all, and not this check's to judge.
     */
    private static function isFinite(string $value): bool
    {
        if (preg_match('/^\s*[+-]?(inf|infinity|nan)\s*$/iD', $value) === 1) {
            return false;
        }

        return !is_numeric($value) || is_finite((float) $value);
    }
}
