<?php
namespace Kanboard\Plugin\Lifeboat\Core\Db;

use InvalidArgumentException;
use PDO;

/**
 * Every database connection Lifeboat opens, source or target. Exceptions are on everywhere; on MySQL, LOAD DATA
 * LOCAL INFILE is off (Adminer CVE-2021-43008: a hostile server asking the client for a file), the connection is
 * utf8mb4, and the session's sql_mode gains STRICT_ALL_TABLES so a value the column can't hold fails instead of
 * being truncated. On Postgres, extra_float_digits is 3, so a server before 12 sends every float digit too.
 */
final class Connection
{
    private const DRIVERS = ['sqlite' => 'sqlite', 'mysql' => 'mysql', 'pgsql' => 'postgres'];

    /**
     * @param array{driver: string, hostname?: ?string, port?: int|string|null, username?: ?string, password?: ?string,
     *     database?: ?string, filename?: ?string, ssl_key?: ?string, ssl_cert?: ?string, ssl_ca?: ?string,
     *     timeout?: int|null} $settings Kanboard's database settings (ssl_* apply to MySQL, as in Kanboard, and are
     *     refused for Postgres)
     */
    public static function open(array $settings): PDO
    {
        $driver = (string) ($settings['driver'] ?? '');
        if (!in_array($driver, self::DRIVERS, true)) {
            throw new InvalidArgumentException('Unsupported database driver');
        }
        // Kanboard's Postgres driver takes no SSL settings and neither does this one: a Postgres target with them
        // would be reached without TLS, so they are refused rather than ignored.
        if ($driver === 'postgres') {
            foreach (['ssl_key', 'ssl_cert', 'ssl_ca'] as $key) {
                if ((string) ($settings[$key] ?? '') !== '') {
                    throw new InvalidArgumentException('The SSL settings apply to MySQL only: Kanboard connects to Postgres without them');
                }
            }
        }
        // Validated before options(): the MySQL constants exist only where pdo_mysql is loaded.
        $dsn = match ($driver) {
            'sqlite' => 'sqlite:'.self::filename($settings),
            'mysql' => 'mysql:'.self::dsn($settings).';charset=utf8mb4',
            'postgres' => 'pgsql:'.self::dsn($settings, true),
        };
        $options = self::options($driver);
        if (!empty($settings['timeout'])) {
            $options[PDO::ATTR_TIMEOUT] = (int) $settings['timeout'];
        }

        switch ($driver) {
            case 'sqlite':
                $pdo = new PDO($dsn, null, null, $options);
                $pdo->exec('PRAGMA foreign_keys = ON');

                return $pdo;

            case 'mysql':
                foreach (['ssl_key' => PDO::MYSQL_ATTR_SSL_KEY, 'ssl_cert' => PDO::MYSQL_ATTR_SSL_CERT, 'ssl_ca' => PDO::MYSQL_ATTR_SSL_CA] as $key => $attr) {
                    if (!empty($settings[$key])) {
                        $options[$attr] = (string) $settings[$key];
                    }
                }
                $pdo = new PDO($dsn, $settings['username'] ?? null, $settings['password'] ?? null, $options);
                $pdo->exec("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_ALL_TABLES')");

                return $pdo;

            case 'postgres':
                $pdo = new PDO($dsn, $settings['username'] ?? null, $settings['password'] ?? null, $options);
                $pdo->exec("SET client_encoding = 'UTF8'");
                // Postgres before 12 sends a real with 6 significant digits (and a double with 15) unless asked.
                $pdo->exec('SET extra_float_digits = 3');

                return $pdo;
        }
    }

    /**
     * The PDO options every Lifeboat connection on $driver starts from: exceptions on, and on MySQL no LOAD DATA
     * LOCAL INFILE. pdo_mysql defaults that to off already; it is stated here so no build can turn it on.
     *
     * @return array<int, mixed>
     */
    public static function options(string $driver): array
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if ($driver === 'mysql') {
            $options[PDO::MYSQL_ATTR_LOCAL_INFILE] = false;
        }

        return $options;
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

    /** An identifier quoted for $driver (Connection::driver() names): backticks on MySQL, double quotes elsewhere. */
    public static function quoteIdentifier(string $driver, string $identifier): string
    {
        return $driver === 'mysql'
            ? '`'.str_replace('`', '``', $identifier).'`'
            : '"'.str_replace('"', '""', $identifier).'"';
    }

    /**
     * host=, dbname= and port= for MySQL and Postgres, from values that can't add a key of their own. MySQL splits
     * its DSN on `;`; pdo_pgsql turns `;` into a space and hands the string to libpq as conninfo, where a space
     * starts a new keyword (sslmode=, options=-c…, passfile=, service=, sslrootcert=) and a comma a host list.
     * So: the hostname is a name or an IP address (letters, digits, `.`, `-`, `:` and `[]`; no unix socket
     * path), the port is digits, and the database and username hold no whitespace, `'`, `\`, `=` or `;`. The
     * username is checked although pdo_pgsql quotes it; the password, which both drivers pass apart from the
     * DSN, is not. libpq takes an IPv6 address without brackets, so for Postgres `[::1]` becomes `::1`.
     */
    private static function dsn(array $settings, bool $bareHost = false): string
    {
        $host = self::part($settings, 'hostname', true);
        if (!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/D', $host)) {
            throw new InvalidArgumentException('The database hostname is not a host name or IP address');
        }
        if ($bareHost) {
            $host = self::bareHost($host);
        }
        $dsn = 'host='.$host.';dbname='.self::part($settings, 'database', true);
        self::part($settings, 'username', false);
        $port = (string) ($settings['port'] ?? '');
        if ($port !== '') {
            if (!preg_match('/^\d{1,5}$/D', $port)) {
                throw new InvalidArgumentException('The database port is not a number');
            }
            $dsn .= ';port='.$port;
        }

        return $dsn;
    }

    /** A bracketed IPv6 address (`[::1]`) without its brackets, as libpq takes it; any other host as given. */
    public static function bareHost(string $host): string
    {
        return preg_match('/^\[([0-9A-Fa-f:.]+)\]$/D', $host, $m) === 1 ? $m[1] : $host;
    }

    /** A SQLite path is the whole DSN, so only a NUL (which would end it) is refused; spaces are fine. */
    private static function filename(array $settings): string
    {
        $file = (string) ($settings['filename'] ?? '');
        if ($file === '' || str_contains($file, "\0")) {
            throw new InvalidArgumentException('The SQLite filename is missing or holds a NUL');
        }

        return $file;
    }

    /** One value inside a DSN: none of whitespace, `'`, `\`, `=`, `;` or NUL (see dsn()). */
    private static function part(array $settings, string $key, bool $required): string
    {
        $value = (string) ($settings[$key] ?? '');
        if ($required && $value === '') {
            throw new InvalidArgumentException("The database $key is missing");
        }
        if (preg_match('/[\s\'\\\\=;\x00]/', $value)) {
            throw new InvalidArgumentException("The database $key holds a character a connection string can't");
        }

        return $value;
    }
}
