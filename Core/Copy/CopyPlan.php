<?php
namespace Kanboard\Plugin\Lifeboat\Core\Copy;

use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Core\Policy;

/**
 * Which archive tables a restore fills on the target, in insert order, and which columns of each (spec: Flows →
 * Restore, step 4). A planned table's rows are all replaced. A target table outside the plan isn't written by the
 * copy itself, but deleting a planned parent would cascade into it (SQLite, Postgres) or orphan its rows (MySQL),
 * so those with a foreign key into a planned table are listed in $guarded: RowCopier refuses while one holds rows
 * and the Verifier checks them for orphans (ruling R20). `sessions` and `remember_me` aren't guarded: the restore
 * wipes them anyway (step 7).
 */
final readonly class CopyPlan
{
    /** Target tables the restore empties itself (step 7), so rows there never block it. */
    public const WIPED_BY_RESTORE = ['sessions', 'remember_me'];

    /**
     * @param list<string> $tables in insert order (each after the tables its foreign keys reference)
     * @param array<string, list<string>> $columns table => the manifest's columns that the target has, manifest order
     * @param array<string, array<string, string>> $floatPrecision table => column => 'single'|'double' for the
     *     planned columns: single when either side holds a 4-byte float (Decision 13)
     * @param array<string, list<string>> $droppedColumns table => manifest columns the target lacks (only tables with any)
     * @param array<string, TableInfo> $info table => the target's TableInfo
     * @param array<string, TableInfo> $guarded target tables outside the plan with a foreign key into it, sorted
     * @param array<string, list<string>> $padded table => planned columns that are fixed-length CHAR on the target
     *     (TableInfo's `fixed` flag): the engine pads or strips their trailing spaces, so the Verifier compares
     *     them without (only tables with any)
     */
    public function __construct(
        public array $tables,
        public array $columns,
        public array $floatPrecision,
        public array $droppedColumns,
        public array $info,
        public array $guarded = [],
        public array $padded = [],
    ) {
    }

    /**
     * The restore plan: every manifest table except Policy::NEVER_COPIED, Lifeboat's own tables (a restore keeps
     * the target's) and $skipTables.
     *
     * @param list<string> $skipTables tables the admin acknowledged as skipped (their plugin isn't installed)
     * @throws LifeboatException table_unowned {table}: a manifest table the target lacks and $skipTables doesn't name;
     *     table_unowned {table, side: skip_exists}: a $skipTables entry the target has (skipping is for tables whose
     *     plugin is missing); archive_invalid {table, reason: no_columns}: a planned table sharing no column with the
     *     target; fk_cycle from the insert order
     */
    public static function forTarget(Introspector $target, Manifest $m, array $skipTables): self
    {
        return self::build($target, $m, $skipTables, false);
    }

    /**
     * The move plan (spec: Flows → Move, step 3): every manifest table except Policy::NEVER_COPIED and the lease,
     * Lifeboat's own tables included, so the trail, archive list and settings carry over.
     *
     * @throws LifeboatException as forTarget()
     */
    public static function forMove(Introspector $target, Manifest $m): self
    {
        return self::build($target, $m, [], true);
    }

    private static function build(Introspector $target, Manifest $m, array $skipTables, bool $ownTables): self
    {
        $targetTables = array_flip($target->tables());
        foreach ($skipTables as $t) {
            if (isset($targetTables[$t])) {
                throw new LifeboatException('table_unowned', ['table' => $t, 'side' => 'skip_exists']);
            }
        }
        $skip = array_flip($skipTables);
        $columns = [];
        $precision = [];
        $dropped = [];
        $info = [];
        $padded = [];
        foreach ($m->tables as $t) {
            $name = $t['name'];
            if (in_array($name, Policy::NEVER_COPIED, true) || $name === Policy::LEASE_TABLE || (!$ownTables && Policy::isOwnTable($name)) || isset($skip[$name])) {
                continue;
            }
            if (!isset($targetTables[$name])) {
                throw new LifeboatException('table_unowned', ['table' => $name]);
            }
            $info[$name] = $target->table($name);
            $have = $info[$name]->columns;
            $columns[$name] = array_values(array_filter($t['columns'], fn (string $c) => isset($have[$c])));
            if ($columns[$name] === []) {
                throw new LifeboatException('archive_invalid', ['table' => $name, 'reason' => 'no_columns']);
            }
            $missing = array_values(array_diff($t['columns'], $columns[$name]));
            if ($missing !== []) {
                $dropped[$name] = $missing;
            }
            $fixed = array_values(array_filter($columns[$name], fn (string $c) => $have[$c]['fixed'] ?? false));
            if ($fixed !== []) {
                $padded[$name] = $fixed;
            }
            $precision[$name] = [];
            foreach ($columns[$name] as $c) {
                $sides = [$t['float_precision'][$c] ?? null, $have[$c]['float']];
                if (in_array('single', $sides, true)) {
                    $precision[$name][$c] = 'single';
                } elseif (in_array('double', $sides, true)) {
                    $precision[$name][$c] = 'double';
                }
            }
        }
        $order = $target->insertOrder(array_keys($info));
        $guarded = [];
        foreach (array_keys($targetTables) as $name) {
            if (isset($info[$name]) || in_array($name, self::WIPED_BY_RESTORE, true)) {
                continue;
            }
            $table = $target->table($name);
            foreach ($table->foreignKeys as $fk) {
                if (isset($info[$fk['refTable']])) {
                    $guarded[$name] = $table;
                    break;
                }
            }
        }

        return new self($order, $columns, $precision, $dropped, $info, $guarded, $padded);
    }
}
