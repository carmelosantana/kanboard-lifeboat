<?php
namespace Kanboard\Plugin\Lifeboat\Core\Copy;

use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use LogicException;
use PDO;

/**
 * Checks a copy before it commits (spec: Flows → Restore, step 5); run it from RowCopier::replace()'s
 * $beforeCommit so a failure rolls the copy back.
 *
 * 1. Orphans: for each foreign key of a planned table whose parent table exists on the target, and of a guarded
 *    table (CopyPlan::$guarded) into a planned table, no row whose key columns are all non-NULL may miss its parent
 *    (LEFT JOIN … WHERE parent IS NULL). Needed because MySQL copies with foreign key checks off and SQLite defers
 *    them.
 * 2. Per planned table, in insert order: the row count, then the SHA-256 over the plan's columns at the plan's
 *    float precision (single for a column that is single on either side, Decision 13), fixed-length CHAR columns
 *    of the target without trailing spaces (CopyPlan::$padded). Against the manifest's own count and hash when the
 *    plan copies exactly the manifest's columns at its precision with no padded and no single-precision column;
 *    otherwise (a dropped column, a single-precision column, a CHAR column) against the same hash of the archive's
 *    rows, which then needs $rowsFor. A single column is never checked against the manifest's hash: archives made
 *    before review I1 wrote single values at %.7g, so their hash may differ from today's formatting (single values
 *    from ~1e7 up), while the archive's rows re-formatted now always match. A cross-engine restore takes the second path for most tables.
 *
 * Failures are verify_failed {table, id, row, check: orphan|count|hash}, naming the first bad row without any of its
 * values. A primary key can be a secret (password_reset.token, invites' token), so `id` is the key only when it is
 * one integer column (TableInfo::$intPrimaryKey), else null. `row` is the 1-based position in canonical order of
 * the first row where the archive and the target differ (count, hash; needs $rowsFor), else null; an orphan has
 * only `id`.
 */
final class Verifier
{
    /** @param ?callable(string): iterable<array<string, int|string|null>> $rowsFor the archive's rows, as for RowCopier */
    public function verify(PDO $target, CopyPlan $plan, Manifest $m, ?callable $rowsFor = null): void
    {
        $driver = Connection::driver($target);
        $targetTables = array_flip((new Introspector($target))->tables());
        foreach ($plan->tables as $table) {
            foreach ($plan->info[$table]->foreignKeys as $fk) {
                if (isset($targetTables[$fk['refTable']])) {
                    $this->orphans($target, $driver, $plan->info[$table], $fk);
                }
            }
        }
        foreach ($plan->guarded as $info) {
            foreach ($info->foreignKeys as $fk) {
                if (isset($plan->info[$fk['refTable']])) {
                    $this->orphans($target, $driver, $info, $fk);
                }
            }
        }
        foreach ($plan->tables as $table) {
            $this->table($target, $plan, $m, $table, $rowsFor);
        }
    }

    /** @param array{columns: string[], refTable: string, refColumns: string[]} $fk */
    private function orphans(PDO $pdo, string $driver, TableInfo $child, array $fk): void
    {
        $q = fn (string $id) => Connection::quoteIdentifier($driver, $id);
        $on = [];
        $where = [];
        foreach ($fk['columns'] as $i => $column) {
            $on[] = 'p.'.$q($fk['refColumns'][$i]).' = c.'.$q($column);
            $where[] = 'c.'.$q($column).' IS NOT NULL';
        }
        $where[] = 'p.'.$q($fk['refColumns'][0]).' IS NULL';
        // Only an integer key is selected: any other key may be a secret.
        $pk = $child->intPrimaryKey ? $q($child->primaryKey[0]) : null;
        $select = $pk === null ? '1 AS orphan' : 'c.'.$pk;
        $order = $pk === null ? '' : ' ORDER BY c.'.$pk;
        $row = $pdo->query('SELECT '.$select.' FROM '.$q($child->name).' c LEFT JOIN '.$q($fk['refTable']).' p ON '.implode(' AND ', $on)
            .' WHERE '.implode(' AND ', $where).$order.' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            $id = $pk === null ? null : self::id(Normaliser::row($row, $child), $child);
            throw new LifeboatException('verify_failed', ['table' => $child->name, 'id' => $id, 'row' => null, 'check' => 'orphan']);
        }
    }

    private function table(PDO $pdo, CopyPlan $plan, Manifest $m, string $table, ?callable $rowsFor): void
    {
        $columns = $plan->columns[$table];
        $precision = $plan->floatPrecision[$table];
        $padded = $plan->padded[$table] ?? [];
        $info = $plan->info[$table];
        $actual = new TableHasher($columns, $precision, $padded);
        foreach (self::targetRows($pdo, $info) as $row) {
            $actual->add($row);
        }

        $meta = $m->table($table);
        if ($padded === [] && !in_array('single', $precision, true) && self::sameAsManifest($columns, $precision, $meta)) {
            [$rows, $sha] = [$meta['rows'], $meta['sha256']];
        } elseif ($rowsFor !== null) {
            $expected = new TableHasher($columns, $precision, $padded);
            foreach ($rowsFor($table) as $row) {
                $expected->add($row);
            }
            [$rows, $sha] = [$expected->rows(), $expected->digest()];
        } else {
            throw new LogicException('Verifying a table whose columns differ from the manifest needs the archive rows');
        }

        $check = $actual->rows() !== $rows ? 'count' : ($actual->digest() !== $sha ? 'hash' : null);
        if ($check !== null) {
            [$id, $row] = $rowsFor === null ? [null, null] : $this->firstDifference($pdo, $info, $columns, $precision, $padded, $rowsFor($table));
            throw new LifeboatException('verify_failed', ['table' => $table, 'id' => $id, 'row' => $row, 'check' => $check]);
        }
    }

    /**
     * The first row, in canonical order, whose line differs between the archive and the target: its integer key (the
     * archive row's, or the target's when the archive has run out; null for any other key) and its 1-based position.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function firstDifference(PDO $pdo, TableInfo $info, array $columns, array $precision, array $padded, iterable $expectedRows): array
    {
        $position = 0;
        $expectedHasher = new TableHasher($columns, $precision, $padded);
        $actualHasher = new TableHasher($columns, $precision, $padded);
        $expected = (fn () => yield from $expectedRows)();
        $actual = self::targetRows($pdo, $info);
        while ($expected->valid() || $actual->valid()) {
            $position++;
            $e = $expected->valid() ? $expected->current() : null;
            $a = $actual->valid() ? $actual->current() : null;
            if ($e === null || $a === null || $expectedHasher->add($e) !== $actualHasher->add($a)) {
                return [self::id($e ?? $a, $info), $position];
            }
            $expected->next();
            $actual->next();
        }

        return [null, null];
    }

    /** @return \Generator<int, array<string, int|string|null>> */
    private static function targetRows(PDO $pdo, TableInfo $info): \Generator
    {
        foreach ((new RowReader($pdo, $info))->rows() as $row) {
            yield Normaliser::row($row, $info);
        }
    }

    /** @param ?array{rows: int, sha256: string, columns: list<string>, float_precision: array<string, string>} $meta */
    private static function sameAsManifest(array $columns, array $precision, ?array $meta): bool
    {
        if ($meta === null) {
            return false;
        }
        $mine = $columns;
        $theirs = $meta['columns'];
        sort($mine, SORT_STRING);
        sort($theirs, SORT_STRING);
        $theirPrecision = $meta['float_precision'];
        ksort($precision, SORT_STRING);
        ksort($theirPrecision, SORT_STRING);

        return $mine === $theirs && $precision === $theirPrecision;
    }

    /** The row's key when it is one integer column (never a text key, which may be a secret), else null. */
    private static function id(array $normalisedRow, TableInfo $info): ?int
    {
        if (!$info->intPrimaryKey) {
            return null;
        }
        $value = $normalisedRow[$info->primaryKey[0]] ?? null;

        return is_int($value) ? $value : null;
    }
}
