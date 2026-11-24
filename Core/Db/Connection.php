<?php
namespace Kanboard\Plugin\Lifeboat\Core\Db;

use InvalidArgumentException;
use PDO;

/**
 * Every database connection Lifeboat opens, source or target. Exceptions are on everywhere; on MySQL, LOAD DATA
 * LOCAL INFILE is off (Adminer CVE-2021-43008: a hostile server asking the client for a file), the connection is
 * utf8mb4, and the session's sql_mode gains STRICT_ALL_TABLES so a value the column can't hold fails instead of
 * being truncated.
 */
final class Connection
{
    private const DRIVERS = ['sqlite' => 'sqlite', 'mysql' => 'mysql', 'pgsql' => 'postgres'];

    /**
     * @param array{driver: string, hostname?: ?string, port?: int|string|null, username?: ?string, password?: ?string,
     *     database?: ?string, filename?: ?string, ssl_key?: ?string, ssl_cert?: ?string, ssl_ca?: ?string,
     *     timeout?: int|null} $settings Kanboard's database settings (ssl_* apply to MySQL, as in Kanboard)
     */
    public static function open(array $settings): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if (!empty($settings['timeout'])) {
            $options[PDO::ATTR_TIMEOUT] = (int) $settings['timeout'];
        }

        switch ($settings['driver'] ?? '') {
            case 'sqlite':
                $pdo = new PDO('sqlite:'.self::part($settings, 'filename', true), null, null, $options);
                $pdo->exec('PRAGMA foreign_keys = ON');

                return $pdo;

            case 'mysql':
                $dsn = 'mysql:'.self::dsn($settings).';charset=utf8mb4';
                $options[PDO::MYSQL_ATTR_LOCAL_INFILE] = false;
                foreach (['ssl_key' => PDO::MYSQL_ATTR_SSL_KEY, 'ssl_cert' => PDO::MYSQL_ATTR_SSL_CERT, 'ssl_ca' => PDO::MYSQL_ATTR_SSL_CA] as $key => $attr) {
                    if (!empty($settings[$key])) {
                        $options[$attr] = (string) $settings[$key];
                    }
                }
                $pdo = new PDO($dsn, $settings['username'] ?? null, $settings['password'] ?? null, $options);
                $pdo->exec("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_ALL_TABLES')");

                return $pdo;

            case 'postgres':
                $pdo = new PDO('pgsql:'.self::dsn($settings), $settings['username'] ?? null, $settings['password'] ?? null, $options);
                $pdo->exec("SET client_encoding = 'UTF8'");

                return $pdo;
        }

        throw new InvalidArgumentException('Unsupported database driver');
    }

    /** `sqlite`, `mysql` or `postgres`: Kanboard's name for the PDO's driver. */
    public static function driver(PDO $pdo): string
    {
        $name = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!isset(self::DRIVERS[$name])) {
            throw new InvalidArgumentException('Unsupported database driver');
        }

        return self::DRIVERS[$name];
    }

    private static function dsn(array $settings): string
    {
        $dsn = 'host='.self::part($settings, 'hostname', true).';dbname='.self::part($settings, 'database', true);
        $port = self::part($settings, 'port', false);
        if ($port !== '') {
            if (!ctype_digit($port)) {
                throw new InvalidArgumentException('The database port is not a number');
            }
            $dsn .= ';port='.$port;
        }

        return $dsn;
    }

    /** One DSN value. A `;` would start another DSN key (unix_socket=, sslmode=), and a NUL ends the string. */
    private static function part(array $settings, string $key, bool $required): string
    {
        $value = (string) ($settings[$key] ?? '');
        if ($required && $value === '') {
            throw new InvalidArgumentException("The database $key is missing");
        }
        if (strpbrk($value, ";\0") !== false) {
            throw new InvalidArgumentException("The database $key holds a character a DSN can't");
        }

        return $value;
    }
}
