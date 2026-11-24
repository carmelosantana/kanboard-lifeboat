<?php
namespace Kanboard\Plugin\Lifeboat\Core\Copy;

use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Core\Policy;

/**
 * Which archive tables a restore fills on the target, in insert order, and which columns of each (spec: Flows →
 * Restore, step 4). A planned table's rows are all replaced; a target table outside the plan is never touched.
 */
final readonly class CopyPlan
{
    /**
     * @param list<string> $tables in insert order (each after the tables its foreign keys reference)
     * @param array<string, list<string>> $columns table => the manifest's columns that the target has, manifest order
     * @param array<string, array<string, string>> $floatPrecision table => column => 'single'|'double' for the
     *     planned columns: single when either side holds a 4-byte float (Decision 13)
     * @param array<string, list<string>> $droppedColumns table => manifest columns the target lacks (only tables with any)
     * @param array<string, TableInfo> $info table => the target's TableInfo
     */
    public function __construct(
        public array $tables,
        public array $columns,
        public array $floatPrecision,
        public array $droppedColumns,
        public array $info,
    ) {
    }

    /**
     * The restore plan: every manifest table except Policy::NEVER_COPIED, Lifeboat's own tables (a restore keeps
     * the target's) and $skipTables.
     *
     * @param list<string> $skipTables tables the admin acknowledged as skipped (their plugin isn't installed)
     * @throws LifeboatException table_unowned {table}: a manifest table the target lacks and $skipTables doesn't name;
     *     fk_cycle from the insert order
     */
    public static function forTarget(Introspector $target, Manifest $m, array $skipTables): self
    {
        $targetTables = array_flip($target->tables());
        $skip = array_flip($skipTables);
        $columns = [];
        $precision = [];
        $dropped = [];
        $info = [];
        foreach ($m->tables as $t) {
            $name = $t['name'];
            if (in_array($name, Policy::NEVER_COPIED, true) || Policy::isOwnTable($name) || isset($skip[$name])) {
                continue;
            }
            if (!isset($targetTables[$name])) {
                throw new LifeboatException('table_unowned', ['table' => $name]);
            }
            $info[$name] = $target->table($name);
            $have = $info[$name]->columns;
            $columns[$name] = array_values(array_filter($t['columns'], fn (string $c) => isset($have[$c])));
            $missing = array_values(array_diff($t['columns'], $columns[$name]));
            if ($missing !== []) {
                $dropped[$name] = $missing;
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

        return new self($order, $columns, $precision, $dropped, $info);
    }
}
