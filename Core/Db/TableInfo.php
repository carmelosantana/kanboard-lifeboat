<?php
namespace Kanboard\Plugin\Lifeboat\Core\Db;

/**
 * One base table as Introspector reads it from the engine's catalog.
 */
final readonly class TableInfo
{
    /**
     * @param array<string, array{type: string, length: ?int, nullable: bool, float: ?string, int: bool, fixed: bool}> $columns in table order.
     *     `type` is the engine's own type name, lowercased; `length` the declared character length; `float` is
     *     'single' for a 4-byte float (MySQL FLOAT, Postgres real), 'double' for an 8-byte one (SQLite REAL or
     *     NUMERIC, MySQL DOUBLE, Postgres double precision), otherwise null; `int` is true for an integer column
     *     (SQLite: INTEGER affinity, a declared type containing INT) or a Postgres boolean, whose values the
     *     Normaliser writes as ints; `fixed` is true for a fixed-length CHAR(n) on MySQL (`char`) or Postgres
     *     (`character`), whose trailing spaces are padding there, never on SQLite (ruling R48).
     * @param string[] $primaryKey in key order
     * @param list<array{columns: string[], refTable: string, refColumns: string[]}> $foreignKeys
     * @param list<string[]> $uniqueColumns each full (non-partial) unique constraint or index other than the primary key
     * @param bool $intPrimaryKey the primary key is one integer column (by the same rule as `int`, booleans aside)
     * @param ?string $sequence Postgres: the primary key's sequence (pg_get_serial_sequence), schema-qualified
     */
    public function __construct(
        public string $name,
        public array $columns,
        public array $primaryKey,
        public array $foreignKeys,
        public array $uniqueColumns,
        public bool $intPrimaryKey,
        public ?string $sequence,
    ) {
    }
}
