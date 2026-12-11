<?php
namespace Kanboard\Plugin\Lifeboat\Core\Db;

use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PDO;

/**
 * Reads tables, columns and keys from the engine's own catalog (Kanboard's database layer can't list tables).
 *
 * SQLite: sqlite_master and the table_info, foreign_key_list, index_list and index_info pragmas.
 * MySQL: information_schema, scoped to DATABASE().
 * Postgres: information_schema scoped to current_schema() for tables, columns and the primary key; pg_catalog
 * for foreign keys (column pairs in key order) and unique indexes (which information_schema doesn't list);
 * pg_get_serial_sequence for the primary key's sequence.
 */
final class Introspector
{
    // MySQL's data_type and Postgres's information_schema names for integer columns. SQLite goes by affinity.
    private const INT_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint'];

    private readonly string $driver;

    public function __construct(private readonly PDO $pdo)
    {
        $this->driver = Connection::driver($pdo);
    }

    /**
     * @return string[] base tables, sorted, without SQLite's internal sqlite_% tables, its virtual tables and the
     *                  shadow tables those keep
     */
    public function tables(): array
    {
        if ($this->driver === 'sqlite') {
            $tables = $this->sqliteBaseTables();
            sort($tables, SORT_STRING);

            return $tables;
        }
        $tables = $this->column(match ($this->driver) {
            'mysql' => "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'",
            'postgres' => "SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'",
        });
        sort($tables, SORT_STRING);

        return $tables;
    }

    /**
     * sqlite_master lists a virtual table (a full-text index, say) and the shadow tables its module keeps as
     * type 'table'. Neither is a base table, as MySQL's and Postgres's catalogs mean it: the virtual table has no
     * rows of its own, and a shadow table holds the module's binary pages, which are not text and which the
     * owning plugin's triggers write again from the real rows.
     *
     * @return string[]
     */
    private function sqliteBaseTables(): array
    {
        $rows = $this->rows("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\'");
        $virtual = [];
        foreach ($rows as $row) {
            if (preg_match('/^\s*CREATE\s+VIRTUAL\s+TABLE\b/i', (string) $row['sql']) === 1) {
                $virtual[(string) $row['name']] = true;
            }
        }
        if ($virtual === []) {
            return array_map('strval', array_column($rows, 'name'));
        }

        // The names the built-in modules give their shadow tables: FTS5, FTS3/4 and R*Tree.
        $suffixes = ['data', 'idx', 'content', 'docsize', 'config', 'segments', 'segdir', 'stat', 'node', 'rowid', 'parent'];
        $tables = [];
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            $cut = strrpos($name, '_');
            $shadow = $cut !== false && isset($virtual[substr($name, 0, $cut)]) && in_array(substr($name, $cut + 1), $suffixes, true);
            if (!isset($virtual[$name]) && !$shadow) {
                $tables[] = $name;
            }
        }

        return $tables;
    }

    public function isEmpty(): bool
    {
        return $this->tables() === [];
    }

    public function table(string $name): TableInfo
    {
        if (!in_array($name, $this->tables(), true)) {
            throw new InvalidArgumentException('No such table');
        }
        [$columns, $primaryKey] = match ($this->driver) {
            'sqlite' => $this->sqliteColumns($name),
            'mysql' => $this->mysqlColumns($name),
            'postgres' => $this->postgresColumns($name),
        };
        $foreignKeys = match ($this->driver) {
            'sqlite' => $this->sqliteForeignKeys($name),
            'mysql' => $this->groupKeys($this->rows(
                'SELECT constraint_name AS k, column_name AS col, referenced_table_name AS ref, referenced_column_name AS refcol
                FROM information_schema.key_column_usage
                WHERE table_schema = DATABASE() AND table_name = ? AND referenced_table_schema = DATABASE() AND referenced_table_name IS NOT NULL
                ORDER BY constraint_name, ordinal_position', [$name])),
            'postgres' => $this->groupKeys($this->rows(
                'SELECT c.conname AS k, a.attname AS col, rt.relname AS ref, ra.attname AS refcol
                FROM pg_constraint c
                CROSS JOIN LATERAL unnest(c.conkey, c.confkey) WITH ORDINALITY AS key(attnum, refnum, ord)
                JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = key.attnum
                JOIN pg_class rt ON rt.oid = c.confrelid
                JOIN pg_attribute ra ON ra.attrelid = c.confrelid AND ra.attnum = key.refnum
                WHERE c.contype = \'f\' AND c.conrelid = to_regclass(quote_ident(current_schema()) || \'.\' || quote_ident(?))
                  AND rt.relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = current_schema())
                ORDER BY c.conname, key.ord', [$name])),
        };
        usort($foreignKeys, fn (array $a, array $b) => [$a['columns'], $a['refTable'], $a['refColumns']] <=> [$b['columns'], $b['refTable'], $b['refColumns']]);

        foreach ($columns as &$column) {
            // A boolean is written as 0/1 too: Postgres boolean, and SQLite BOOLEAN (NUMERIC affinity, stores 0/1).
            $column['int'] = $this->isInteger($column['type']) || in_array($column['type'], ['boolean', 'bool'], true);
            // Fixed-length CHAR(n), whose trailing spaces the engine treats as padding: Postgres pads to n, MySQL
            // strips them. SQLite stores a CHAR value as given, so there they are data (ruling R48).
            $column['fixed'] = ($this->driver === 'postgres' && $column['type'] === 'character') || ($this->driver === 'mysql' && $column['type'] === 'char');
        }
        unset($column);
        $intPrimaryKey = count($primaryKey) === 1 && $this->isInteger($columns[$primaryKey[0]]['type']);
        $sequence = null;
        if ($this->driver === 'postgres' && $intPrimaryKey) {
            $stmt = $this->pdo->prepare('SELECT pg_get_serial_sequence(quote_ident(current_schema()) || \'.\' || quote_ident(?), ?)');
            $stmt->execute([$name, $primaryKey[0]]);
            $sequence = $stmt->fetchColumn() ?: null;
        }

        return new TableInfo($name, $columns, $primaryKey, $foreignKeys, $this->uniqueColumns($name), $intPrimaryKey, $sequence);
    }

    /**
     * The tables in an order where each comes after the tables its foreign keys reference. References to itself
     * or to a table outside $tables don't count. The order is by depth: every table with nothing to wait for
     * first, then those that only wait for them, and so on, alphabetically within a depth, so it is stable.
     * Kanboard's soft references (tasks.owner_id has no foreign key) then still find users early: it's a root.
     *
     * @param string[] $tables
     * @return string[]
     * @throws LifeboatException fk_cycle, naming the tables on the cycle(s)
     */
    public function insertOrder(array $tables): array
    {
        $tables = array_values(array_unique($tables));
        $deps = [];
        foreach ($tables as $table) {
            $refs = array_column($this->table($table)->foreignKeys, 'refTable');
            $deps[$table] = array_values(array_unique(array_filter($refs, fn (string $r) => $r !== $table && in_array($r, $tables, true))));
        }

        $order = [];
        while ($deps !== []) {
            $ready = array_keys(array_filter($deps, fn (array $d) => array_diff($d, $order) === []));
            if ($ready === []) {
                throw new LifeboatException('fk_cycle', ['tables' => self::cycleMembers($deps)]);
            }
            sort($ready, SORT_STRING);
            array_push($order, ...$ready);
            $deps = array_diff_key($deps, array_flip($ready));
        }

        return $order;
    }

    /**
     * Of the tables left unordered, those on a cycle: drops, again and again, any table no other remaining
     * table depends on (it only hangs off a cycle).
     *
     * @param array<string, string[]> $deps
     * @return string[]
     */
    private static function cycleMembers(array $deps): array
    {
        do {
            $needed = array_merge(...array_values($deps));
            $before = count($deps);
            $deps = array_filter($deps, fn (string $t) => in_array($t, $needed, true), ARRAY_FILTER_USE_KEY);
        } while (count($deps) !== $before);
        $tables = array_keys($deps);
        sort($tables, SORT_STRING);

        return $tables;
    }

    /** @return array{0: array<string, array{type: string, length: ?int, nullable: bool, float: ?string}>, 1: string[]} */
    private function sqliteColumns(string $table): array
    {
        $columns = [];
        $pk = [];
        foreach ($this->rows('SELECT name, type, "notnull", pk FROM pragma_table_info(?) ORDER BY cid', [$table]) as $row) {
            $declared = strtolower(trim((string) $row['type']));
            $type = trim((string) preg_replace('/\(.*$/s', '', $declared));
            $length = null;
            if (preg_match('/char|clob|text/', $type) && preg_match('/\(\s*(\d+)/', $declared, $m)) {
                $length = (int) $m[1];
            }
            $columns[$row['name']] = [
                'type' => $type,
                'length' => $length,
                'nullable' => (int) $row['notnull'] === 0 && (int) $row['pk'] === 0,
                // SQLite stores every float as an 8-byte REAL; NUMERIC columns hold one for a fractional value.
                'float' => in_array($type, ['real', 'float', 'double', 'double precision', 'numeric', 'decimal'], true) ? 'double' : null,
            ];
            if ((int) $row['pk'] > 0) {
                $pk[(int) $row['pk']] = $row['name'];
            }
        }
        ksort($pk);

        return [$columns, array_values($pk)];
    }

    private function sqliteForeignKeys(string $table): array
    {
        $keys = [];
        foreach ($this->rows('SELECT id, "table" AS ref, "from" AS col, "to" AS refcol FROM pragma_foreign_key_list(?) ORDER BY id, seq', [$table]) as $row) {
            $keys[$row['id']] ??= ['columns' => [], 'refTable' => $row['ref'], 'refColumns' => []];
            $keys[$row['id']]['columns'][] = $row['col'];
            $keys[$row['id']]['refColumns'][] = $row['refcol'];
        }
        foreach ($keys as &$key) {
            // REFERENCES t with no column list means t's primary key.
            if (in_array(null, $key['refColumns'], true)) {
                $key['refColumns'] = $this->sqliteColumns($key['refTable'])[1];
            }
        }

        return array_values($keys);
    }

    private function mysqlColumns(string $table): array
    {
        $columns = [];
        foreach ($this->rows('SELECT column_name AS name, data_type AS type, character_maximum_length AS len, is_nullable AS nullable
            FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position', [$table]) as $row) {
            $type = strtolower($row['type']);
            $columns[$row['name']] = [
                'type' => $type,
                'length' => $row['len'] === null ? null : (int) $row['len'],
                'nullable' => $row['nullable'] === 'YES',
                'float' => ['float' => 'single', 'double' => 'double'][$type] ?? null,
            ];
        }
        $pk = $this->column("SELECT column_name FROM information_schema.key_column_usage
            WHERE table_schema = DATABASE() AND table_name = ? AND constraint_name = 'PRIMARY' ORDER BY ordinal_position", [$table]);

        return [$columns, $pk];
    }

    private function postgresColumns(string $table): array
    {
        $columns = [];
        foreach ($this->rows('SELECT column_name AS name, data_type AS type, character_maximum_length AS len, is_nullable AS nullable
            FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position', [$table]) as $row) {
            $type = strtolower($row['type']);
            $columns[$row['name']] = [
                'type' => $type,
                'length' => $row['len'] === null ? null : (int) $row['len'],
                'nullable' => $row['nullable'] === 'YES',
                // real is float4, like MySQL FLOAT.
                'float' => ['real' => 'single', 'double precision' => 'double'][$type] ?? null,
            ];
        }
        $pk = $this->column("SELECT kcu.column_name FROM information_schema.table_constraints tc
            JOIN information_schema.key_column_usage kcu
              ON kcu.constraint_schema = tc.constraint_schema AND kcu.constraint_name = tc.constraint_name AND kcu.table_name = tc.table_name
            WHERE tc.table_schema = current_schema() AND tc.table_name = ? AND tc.constraint_type = 'PRIMARY KEY'
            ORDER BY kcu.ordinal_position", [$table]);

        return [$columns, $pk];
    }

    /** @return list<string[]> full unique indexes and constraints other than the primary key, sorted, no duplicates */
    private function uniqueColumns(string $table): array
    {
        $rows = match ($this->driver) {
            'sqlite' => $this->rows('SELECT il.name AS k, ii.name AS col FROM pragma_index_list(?) il
                JOIN pragma_index_info(il.name) ii WHERE il."unique" = 1 AND il.origin <> \'pk\' AND il.partial = 0
                ORDER BY il.name, ii.seqno', [$table]),
            'mysql' => $this->rows("SELECT index_name AS k, column_name AS col FROM information_schema.statistics
                WHERE table_schema = DATABASE() AND table_name = ? AND non_unique = 0 AND index_name <> 'PRIMARY'
                ORDER BY index_name, seq_in_index", [$table]),
            'postgres' => $this->rows('SELECT ic.relname AS k, a.attname AS col FROM pg_index i
                JOIN pg_class ic ON ic.oid = i.indexrelid
                CROSS JOIN LATERAL unnest(i.indkey::int2[]) WITH ORDINALITY AS key(attnum, ord)
                LEFT JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = key.attnum
                WHERE i.indrelid = to_regclass(quote_ident(current_schema()) || \'.\' || quote_ident(?))
                  AND i.indisunique AND NOT i.indisprimary AND i.indpred IS NULL AND key.ord <= i.indnkeyatts
                ORDER BY ic.relname, key.ord', [$table]),
        };
        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row['k']][] = $row['col'];
        }
        // An expression column (no name) isn't a column-level uniqueness rule.
        $unique = array_values(array_filter($indexes, fn (array $cols) => !in_array(null, $cols, true)));
        $unique = array_values(array_unique($unique, SORT_REGULAR));
        usort($unique, fn (array $a, array $b) => $a <=> $b);

        return $unique;
    }

    /** @param list<array{k: string, col: string, ref: string, refcol: string}> $rows */
    private function groupKeys(array $rows): array
    {
        $keys = [];
        foreach ($rows as $row) {
            $keys[$row['k']] ??= ['columns' => [], 'refTable' => $row['ref'], 'refColumns' => []];
            $keys[$row['k']]['columns'][] = $row['col'];
            $keys[$row['k']]['refColumns'][] = $row['refcol'];
        }

        return array_values($keys);
    }

    /**
     * The one integer-type rule. SQLite: a declared type containing INT has INTEGER affinity (UNSIGNED BIG INT,
     * MEDIUM INT, INT8 …). MySQL and Postgres: the catalog's own names only, so Postgres `interval` and `point`
     * don't count. MySQL BOOLEAN is reported as tinyint already.
     */
    private function isInteger(string $type): bool
    {
        return $this->driver === 'sqlite' ? str_contains($type, 'int') : in_array($type, self::INT_TYPES, true);
    }

    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return string[] */
    private function column(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
