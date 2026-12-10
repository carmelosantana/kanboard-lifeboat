<?php
namespace Kanboard\Plugin\Lifeboat\Core\Copy;

use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PDO;
use PDOStatement;

/**
 * Replaces the planned tables' rows on the target in one transaction (spec: Flows → Restore, step 4).
 *
 * Deletes the planned tables in reverse insert order, then inserts in insert order with explicit ids through
 * prepared multi-row INSERTs: 500 rows per statement, fewer for a wide table, so rows × columns stays within
 * MAX_PLACEHOLDERS (999 on SQLite before 3.32.0, whose SQLITE_MAX_VARIABLE_NUMBER default was that), and fewer
 * again for large rows, so a statement carries about BATCH_BYTES of values: 500 rows of long text ran PHP out of
 * memory at 128 MB and went past MySQL's max_allowed_packet (16 MB by default). Foreign
 * keys while the copy runs: SQLite defers them to COMMIT (PRAGMA defer_foreign_keys, inside the transaction);
 * MySQL turns them off (FOREIGN_KEY_CHECKS = 0) and adds NO_AUTO_VALUE_ON_ZERO so an id of 0 stays 0, both put back
 * in a finally (SQLite ends the pragma itself at COMMIT or ROLLBACK). Postgres has no switch for ordinary (non-deferrable) keys and relies on the insert order.
 *
 * Postgres sequences: each planned table's sequence is set to MAX(key) after the inserts and the $beforeCommit
 * hook, right before COMMIT. setval() is not transactional, so after a rollback the sequences are set again from
 * the rows the rollback left.
 *
 * Before any delete, every CopyPlan::$guarded table must be empty (ruling R20): a delete would cascade into it or
 * orphan its rows.
 *
 * Anything thrown (by $rowsFor mid-stream, the database or $beforeCommit) rolls the whole copy back and is
 * rethrown unchanged. A failure to put MySQL's session settings back after a successful COMMIT is not a failure
 * of the copy: replace() returns it as the warning `foreign_key_settings`.
 */
final class RowCopier
{
    public const BATCH = 500;
    /** A statement is sent once its rows hold about this much: well under MySQL's default max_allowed_packet. */
    public const BATCH_BYTES = 4 * 1024 * 1024;
    /** Placeholders per statement: under SQLite's 32766 (3.32.0+) and the 65535 of MySQL and Postgres. */
    public const MAX_PLACEHOLDERS = 30000;
    private const OLD_SQLITE_PLACEHOLDERS = 999;

    private readonly string $driver;

    public function __construct(private readonly PDO $target)
    {
        $this->driver = Connection::driver($target);
    }

    /**
     * @param callable(string): iterable<array<string, int|string|null>> $rowsFor a table's normalised rows, keyed by
     *     at least the plan's columns for it
     * @param callable(): void $beforeCommit runs inside the transaction after the inserts: the Verifier, so a failed
     *     verify rolls back (there is no unverified commit)
     * @return list<string> warnings after a successful commit: `foreign_key_settings` when MySQL's
     *     FOREIGN_KEY_CHECKS / sql_mode could not be put back on this session (the copy itself committed and was
     *     verified; the caller reports it rather than failing)
     * @throws LifeboatException table_unowned {table, side: target}: a guarded table
     *     (CopyPlan::$guarded) holds rows, checked inside the transaction before any delete
     */
    public function replace(CopyPlan $plan, callable $rowsFor, callable $beforeCommit): array
    {
        $warnings = [];
        $restore = static function (): void {
        };
        $sequencesSet = false;
        $failed = true;
        try {
            // Inside the try: a SET failing after FOREIGN_KEY_CHECKS = 0 still puts the settings back.
            $restore = $this->foreignKeyRestorer();
            $this->relaxForeignKeys();
            $this->target->beginTransaction();
            try {
                if ($this->driver === 'sqlite') {
                    $this->target->exec('PRAGMA defer_foreign_keys = ON');
                } elseif ($this->driver === 'postgres') {
                    // The Verifier reads inside this transaction, often on Kanboard's own connection: every float
                    // digit, whatever the server's default (6 for a real before Postgres 12). LOCAL ends with it.
                    $this->target->exec('SET LOCAL extra_float_digits = 3');
                }
                foreach (array_keys($plan->guarded) as $table) {
                    if ($this->target->query('SELECT 1 FROM '.$this->quote($table).' LIMIT 1')->fetchColumn() !== false) {
                        throw new LifeboatException('table_unowned', ['table' => $table, 'side' => 'target']);
                    }
                }
                foreach (array_reverse($plan->tables) as $table) {
                    $this->target->exec('DELETE FROM '.$this->quote($table));
                }
                foreach ($plan->tables as $table) {
                    $this->insert($table, $plan->columns[$table], $rowsFor($table));
                }
                $beforeCommit();
                if ($this->driver === 'postgres') {
                    $sequencesSet = true;
                    $this->setSequences($plan);
                }
                $this->target->commit();
                $failed = false;
            } catch (\Throwable $e) {
                try {
                    if ($this->target->inTransaction()) {
                        $this->target->rollBack();
                    }
                    if ($sequencesSet) {
                        $this->setSequences($plan);
                    }
                } catch (\PDOException) {
                    // The copy's own failure is the one to report.
                }
                throw $e;
            }
        } finally {
            try {
                $restore();
            } catch (\PDOException) {
                // After a failure the copy's own exception is the one to report; after a commit, a warning.
                if (!$failed) {
                    $warnings[] = 'foreign_key_settings';
                }
            }
        }

        return $warnings;
    }

    /**
     * @param list<string> $columns
     * @param iterable<array<string, int|string|null>> $rows
     */
    private function insert(string $table, array $columns, iterable $rows): void
    {
        $perBatch = max(1, min(self::BATCH, intdiv($this->maxPlaceholders(), count($columns))));
        $head = 'INSERT INTO '.$this->quote($table).' ('.implode(', ', array_map(fn (string $c) => $this->quote($c), $columns)).') VALUES ';
        $tuple = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        /** @var ?PDOStatement $full the statement for a full batch, prepared once; a shorter one is prepared as needed */
        $full = null;
        $batch = [];
        $bytes = 0;
        $flush = function () use (&$batch, &$bytes, &$full, $perBatch, $head, $tuple, $columns): void {
            $n = count($batch);
            $stmt = $n === $perBatch
                ? $full ??= $this->target->prepare($head.implode(', ', array_fill(0, $n, $tuple)))
                : $this->target->prepare($head.implode(', ', array_fill(0, $n, $tuple)));
            $i = 1;
            foreach ($batch as $row) {
                foreach ($columns as $column) {
                    if (!array_key_exists($column, $row)) {
                        throw new InvalidArgumentException('Row lacks a planned column');
                    }
                    $value = $row[$column];
                    $stmt->bindValue($i++, $value, match (true) {
                        $value === null => PDO::PARAM_NULL,
                        is_int($value) => PDO::PARAM_INT,
                        default => PDO::PARAM_STR,
                    });
                }
            }
            $stmt->execute();
            $batch = [];
            $bytes = 0;
        };
        foreach ($rows as $row) {
            $batch[] = $row;
            foreach ($row as $value) {
                $bytes += is_string($value) ? strlen($value) : 8;
            }
            if (count($batch) === $perBatch || $bytes >= self::BATCH_BYTES) {
                $flush();
            }
        }
        if ($batch !== []) {
            $flush();
        }
    }

    /** Points each planned table's Postgres sequence at the table's highest key (the next value is one more). */
    private function setSequences(CopyPlan $plan): void
    {
        foreach ($plan->tables as $table) {
            $info = $plan->info[$table];
            if ($info->sequence === null) {
                continue;
            }
            $pk = $this->quote($info->primaryKey[0]);
            $stmt = $this->target->prepare("SELECT setval(CAST(? AS regclass), GREATEST(COALESCE(MAX($pk), 1), 1), MAX($pk) IS NOT NULL) FROM ".$this->quote($table));
            $stmt->execute([$info->sequence]);
        }
    }

    /**
     * Reads the session settings relaxForeignKeys() changes, before it changes them.
     *
     * @return \Closure(): void puts them back
     */
    private function foreignKeyRestorer(): \Closure
    {
        if ($this->driver !== 'mysql') {
            return static function (): void {
            };
        }
        $before = $this->target->query('SELECT @@SESSION.foreign_key_checks, @@SESSION.sql_mode')->fetch(PDO::FETCH_NUM);

        return function () use ($before): void {
            // An int literal: MySQL refuses the quoted '1' an emulated placeholder would send.
            $this->target->exec('SET SESSION FOREIGN_KEY_CHECKS = '.((int) $before[0] ? 1 : 0));
            $this->target->prepare('SET SESSION sql_mode = ?')->execute([(string) $before[1]]);
        };
    }

    /**
     * MySQL: foreign key checks off and NO_AUTO_VALUE_ON_ZERO on, for the session. SQLite needs nothing here: its
     * pragma is set inside the transaction, and SQLite switches it off itself at COMMIT and ROLLBACK.
     */
    private function relaxForeignKeys(): void
    {
        if ($this->driver === 'mysql') {
            $this->target->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
            $this->target->exec("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'NO_AUTO_VALUE_ON_ZERO')");
        }
    }

    private function maxPlaceholders(): int
    {
        if ($this->driver === 'sqlite' && version_compare((string) $this->target->query('SELECT sqlite_version()')->fetchColumn(), '3.32.0', '<')) {
            return self::OLD_SQLITE_PLACEHOLDERS;
        }

        return self::MAX_PLACEHOLDERS;
    }

    private function quote(string $identifier): string
    {
        return Connection::quoteIdentifier($this->driver, $identifier);
    }
}
