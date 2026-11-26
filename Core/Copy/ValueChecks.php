<?php
namespace Kanboard\Plugin\Lifeboat\Core\Copy;

use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;

/**
 * The cross-engine value scan (Decision 13: lossy values refuse, never truncate): archive values the target
 * engine would refuse, cut short or mangle, found before anything is written.
 *
 * - length_exceeded: longer than the target column's `length`. MySQL counts characters for CHAR and VARCHAR but
 *   reports a TEXT or BLOB type's limit in bytes (TINYTEXT 255, TEXT 65535 and up: Task 3 deferred item 6), so
 *   those compare bytes; Postgres counts characters. SQLite enforces no length, so a SQLite target is never
 *   checked.
 * - nul_in_text (Postgres target only): a value holding "\0". Postgres text cannot hold one, and pdo_pgsql would cut
 *   the value at it without an error.
 * - invalid_utf8 (any target): a value that fails mb_check_encoding. Its length means nothing, so it is not also
 *   length-checked.
 *
 * Only the target's columns are scanned (a dropped column is never copied). A finding is {code, table, column, id}
 * and never the value. `id` is the row's key only when the target's primary key is one integer column; a text key
 * may be a secret (password_reset.token, invites' token), so it is null then. At most LIMIT findings per code: the
 * scan stops once every code it can raise has reached it.
 */
final class ValueChecks
{
    public const LIMIT = 50;

    /** MySQL types whose information_schema length is in bytes. */
    private const MYSQL_BYTE_TYPES = ['tinytext', 'text', 'mediumtext', 'longtext', 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'];

    /**
     * @param iterable<array<string, int|string|null>> $rows the archive's normalised rows of the table
     * @param string $targetEngine Connection::driver() name: sqlite, mysql or postgres
     * @return list<array{code: string, table: string, column: string, id: ?int}>
     */
    public static function scan(TableInfo $target, iterable $rows, string $targetEngine): array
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
                foreach (self::problems($value, $target->columns[$column], $targetEngine) as $code) {
                    if ($count[$code] < self::LIMIT) {
                        $count[$code]++;
                        $findings[] = ['code' => $code, 'table' => $target->name, 'column' => $column, 'id' => $id];
                    }
                }
            }
            if (min($count) >= self::LIMIT) {
                break;
            }
        }

        return $findings;
    }

    /**
     * @param array{type: string, length: ?int} $column
     * @return list<string> codes
     */
    private static function problems(string $value, array $column, string $engine): array
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return ['invalid_utf8'];
        }
        $found = [];
        if ($engine === 'postgres' && $column['type'] !== 'bytea' && str_contains($value, "\0")) {
            $found[] = 'nul_in_text';
        }
        if ($column['length'] !== null && $engine !== 'sqlite') {
            $bytes = $engine === 'mysql' && in_array($column['type'], self::MYSQL_BYTE_TYPES, true);
            if (($bytes ? strlen($value) : mb_strlen($value, 'UTF-8')) > $column['length']) {
                $found[] = 'length_exceeded';
            }
        }

        return $found;
    }
}
