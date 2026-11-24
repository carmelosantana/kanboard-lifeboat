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
 * 1. Orphans: for each foreign key of a planned table whose parent table exists on the target, no row whose key
 *    columns are all non-NULL may miss its parent (LEFT JOIN … WHERE parent IS NULL). Needed because MySQL copies
 *    with foreign key checks off and SQLite defers them.
 * 2. Per planned table, in insert order: the row count, then the SHA-256 over the plan's columns at the plan's
 *    float precision. Against the manifest's own count and hash when the plan copies exactly the manifest's
 *    columns at its precision; otherwise (a dropped column, a single-precision side) against the same hash of
 *    the archive's rows, which then needs $rowsFor.
 *
 * Failures are verify_failed {table, id, check: orphan|count|hash}. id is the first bad row's primary key (a list
 * for a composite key), never other values: for an orphan the orphaned row; for a count or hash mismatch the first
 * row, in canonical order, where the archive and the target differ, which needs $rowsFor (without it id is null).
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
        $pk = $child->primaryKey;
        $select = $pk === [] ? '1 AS orphan' : implode(', ', array_map(fn (string $c) => 'c.'.$q($c), $pk));
        $order = $pk === [] ? '' : ' ORDER BY '.implode(', ', array_map(fn (string $c) => 'c.'.$q($c), $pk));
        $row = $pdo->query('SELECT '.$select.' FROM '.$q($child->name).' c LEFT JOIN '.$q($fk['refTable']).' p ON '.implode(' AND ', $on)
            .' WHERE '.implode(' AND ', $where).$order.' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            $id = $pk === [] ? null : self::id(Normaliser::row($row, $child), $pk);
            throw new LifeboatException('verify_failed', ['table' => $child->name, 'id' => $id, 'check' => 'orphan']);
        }
    }

    private function table(PDO $pdo, CopyPlan $plan, Manifest $m, string $table, ?callable $rowsFor): void
    {
        $columns = $plan->columns[$table];
        $precision = $plan->floatPrecision[$table];
        $info = $plan->info[$table];
        $actual = new TableHasher($columns, $precision);
        foreach (self::targetRows($pdo, $info) as $row) {
            $actual->add($row);
        }

        $meta = $m->table($table);
        if (self::sameAsManifest($columns, $precision, $meta)) {
            [$rows, $sha] = [$meta['rows'], $meta['sha256']];
        } elseif ($rowsFor !== null) {
            $expected = new TableHasher($columns, $precision);
            foreach ($rowsFor($table) as $row) {
                $expected->add($row);
            }
            [$rows, $sha] = [$expected->rows(), $expected->digest()];
        } else {
            throw new LogicException('Verifying a table whose columns differ from the manifest needs the archive rows');
        }

        $check = $actual->rows() !== $rows ? 'count' : ($actual->digest() !== $sha ? 'hash' : null);
        if ($check !== null) {
            $id = $rowsFor === null ? null : $this->firstDifference($pdo, $info, $columns, $precision, $rowsFor($table));
            throw new LifeboatException('verify_failed', ['table' => $table, 'id' => $id, 'check' => $check]);
        }
    }

    /**
     * The primary key of the first row, in canonical order, whose line differs between the archive and the target:
     * the archive row's key, or the target's when the archive has run out.
     *
     * @return int|string|list<int|string|null>|null
     */
    private function firstDifference(PDO $pdo, TableInfo $info, array $columns, array $precision, iterable $expectedRows): int|string|array|null
    {
        $expectedHasher = new TableHasher($columns, $precision);
        $actualHasher = new TableHasher($columns, $precision);
        $expected = (fn () => yield from $expectedRows)();
        $actual = self::targetRows($pdo, $info);
        while ($expected->valid() || $actual->valid()) {
            $e = $expected->valid() ? $expected->current() : null;
            $a = $actual->valid() ? $actual->current() : null;
            if ($e === null || $a === null || $expectedHasher->add($e) !== $actualHasher->add($a)) {
                return $info->primaryKey === [] ? null : self::id($e ?? $a, $info->primaryKey);
            }
            $expected->next();
            $actual->next();
        }

        return null;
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

    /** @return int|string|list<int|string|null>|null */
    private static function id(array $row, array $primaryKey): int|string|array|null
    {
        $values = array_map(fn (string $c) => $row[$c] ?? null, $primaryKey);

        return count($values) === 1 ? $values[0] : $values;
    }
}
