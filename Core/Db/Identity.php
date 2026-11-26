<?php
namespace Kanboard\Plugin\Lifeboat\Core\Db;

use InvalidArgumentException;
use PDO;

/**
 * Which database a connection reaches, as the engine itself names it (spec: Flows → Move, step 1), so the same
 * database through another spelling of its address (an IP for a host name, another user) answers the same string
 * and a move can refuse it as its own source.
 *
 * - SQLite: `sqlite:` and the realpath of the main database file.
 * - MySQL: `mysql:<@@server_uuid>/<DATABASE()>`. MariaDB has no server_uuid; there it is
 *   `mysql:<@@hostname>:<@@port>#<@@server_id>/<DATABASE()>`, the server's own name and port, not the client's.
 * - Postgres: `pgsql:<system_identifier>/<current_database()>`, from pg_control_system() (unique per cluster).
 *   A role that may not run it (some hosted services revoke it) gets
 *   `pgsql:<inet_server_addr()>:<inet_server_port()>/<current_database()>`, which depends on the address the
 *   client came in on: two routes to one server then differ. The move's empty-target check still refuses the
 *   source (a Kanboard database has tables).
 *
 * The string can hold a host name and a database name: the admin sees it to confirm, logs keep only a hash of it
 * (ruling R45). Call it outside a transaction: on MySQL a failed probe is caught, and on Postgres nothing fails
 * (the privilege is asked first, so no error aborts a transaction).
 */
final class Identity
{
    public static function of(PDO $pdo): string
    {
        return match (Connection::driver($pdo)) {
            'sqlite' => self::sqlite($pdo),
            'mysql' => self::mysql($pdo),
            'postgres' => self::postgres($pdo),
        };
    }

    /** `sqlite:` and the realpath of $file; a file that does not exist (or `:memory:`) has none. */
    public static function ofSqliteFile(string $file): string
    {
        $real = $file === '' || str_contains($file, "\0") ? false : realpath($file);
        if ($real === false || !is_file($real)) {
            throw new InvalidArgumentException('The SQLite database has no file');
        }

        return 'sqlite:'.$real;
    }

    private static function sqlite(PDO $pdo): string
    {
        foreach ($pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $db) {
            if ($db['name'] === 'main') {
                return self::ofSqliteFile((string) $db['file']);
            }
        }

        throw new InvalidArgumentException('The SQLite database has no file');
    }

    private static function mysql(PDO $pdo): string
    {
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        try {
            $uuid = (string) $pdo->query('SELECT @@server_uuid')->fetchColumn();
        } catch (\PDOException) {
            $uuid = ''; // MariaDB: "Unknown system variable"
        }
        if ($uuid !== '') {
            return 'mysql:'.$uuid.'/'.$database;
        }
        [$host, $port, $id] = $pdo->query('SELECT @@hostname, @@port, @@server_id')->fetch(PDO::FETCH_NUM);

        return 'mysql:'.$host.':'.$port.'#'.$id.'/'.$database;
    }

    private static function postgres(PDO $pdo): string
    {
        $database = (string) $pdo->query('SELECT current_database()')->fetchColumn();
        $allowed = $pdo->query("SELECT has_function_privilege('pg_catalog.pg_control_system()', 'EXECUTE')")->fetchColumn();
        if ($allowed === true || $allowed === 't' || $allowed === 1 || $allowed === '1') {
            return 'pgsql:'.$pdo->query('SELECT system_identifier FROM pg_control_system()')->fetchColumn().'/'.$database;
        }
        [$addr, $port] = $pdo->query('SELECT host(inet_server_addr()), inet_server_port()')->fetch(PDO::FETCH_NUM);

        return 'pgsql:'.($addr ?? 'local').':'.($port ?? '').'/'.$database;
    }
}
