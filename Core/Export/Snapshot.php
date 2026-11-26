<?php
namespace Kanboard\Plugin\Lifeboat\Core\Export;

use Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use PDO;

/**
 * One consistent view of the database for the length of an export (spec: Flows → Backup, step 1).
 *
 * - SQLite: `VACUUM INTO` a 0600 temp file under tmp/, then a connection to that copy; end() deletes it.
 * - MySQL/MariaDB: REPEATABLE READ, then `START TRANSACTION WITH CONSISTENT SNAPSHOT` on the same PDO (InnoDB
 *   takes the snapshot there and then); end() rolls back. The session's isolation level stays REPEATABLE READ,
 *   InnoDB's default.
 * - Postgres: `BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY` on the same PDO, then one SELECT, because
 *   Postgres takes the snapshot at a transaction's first statement, not at BEGIN; end() rolls back. The
 *   transaction sets `extra_float_digits = 3` (LOCAL: the connection is often Kanboard's own, which never sets
 *   it, and a server before 12 would send a real with 6 digits), so every float reads whole.
 *
 * Call end() in a `finally`. begin() refuses a PDO already in a transaction: on MySQL, START TRANSACTION would
 * silently commit it.
 */
final class Snapshot
{
    private ?PDO $source = null;
    private ?TempFiles $tmp = null;
    private ?string $copy = null;
    private string $driver = '';

    public function begin(PDO $pdo, TempFiles $tmp): PDO
    {
        if ($this->source !== null) {
            throw new \LogicException('Snapshot already begun');
        }
        if ($pdo->inTransaction()) {
            throw new \LogicException('The connection is already in a transaction');
        }
        $this->driver = Connection::driver($pdo);
        $this->source = $pdo;
        $this->tmp = $tmp;

        try {
            switch ($this->driver) {
                case 'sqlite':
                    // Our own path, but quoted as a SQL string literal all the same: '' for every '.
                    $this->copy = $tmp->create('.sqlite');
                    $pdo->exec("VACUUM INTO '".str_replace("'", "''", $this->copy)."'");

                    return Connection::open(['driver' => 'sqlite', 'filename' => $this->copy]);

                case 'mysql':
                    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

                    return $pdo;

                default: // postgres
                    $pdo->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
                    // Kanboard's own connection never sets it; before Postgres 12 a real reads at 6 digits.
                    $pdo->exec('SET LOCAL extra_float_digits = 3');
                    $pdo->query('SELECT 1')->fetchAll();

                    return $pdo;
            }
        } catch (\Throwable $e) {
            $this->end();
            throw $e;
        }
    }

    /** Releases the snapshot: rolls the read transaction back, or deletes the SQLite copy. Safe to call twice. */
    public function end(): void
    {
        if ($this->source === null) {
            return;
        }
        $source = $this->source;
        $tmp = $this->tmp;
        $copy = $this->copy;
        $this->source = $this->tmp = $this->copy = null;

        if ($this->driver === 'sqlite') {
            if ($copy !== null) {
                foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
                    $tmp->release($copy.$suffix);
                }
            }
            return;
        }
        // A dead connection (killed, timed out) can't roll back, and its transaction is gone with it anyway.
        // Swallowed so that end(), called from a `finally`, never replaces the exception that is really wrong.
        try {
            if ($source->inTransaction()) {
                $source->exec('ROLLBACK');
            }
        } catch (\PDOException) {
        }
    }
}
