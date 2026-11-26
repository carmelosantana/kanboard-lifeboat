<?php
namespace Kanboard\Plugin\Lifeboat\Core;

use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;

/**
 * The lines an admin sets to switch Kanboard to a moved database (spec: Flows → Move, step 5; Decision 5: Lifeboat
 * prints them and never writes config). Ruling R41: Kanboard 1.2.47 reads the DB_* constants only (app/constants.php,
 * each from config.php or else the environment variable of the same name) and never DATABASE_URL, so the lines are
 * DB_* only, in both forms: config.php `define()` lines and environment variables.
 *
 * - every engine: the driver (`sqlite`, `mysql` or `postgres`, Kanboard's names; DRIVER_NAME);
 * - SQLite: DB_FILENAME, the target's absolute path;
 * - MySQL and Postgres: DB_HOSTNAME, DB_PORT (when set), DB_USERNAME, DB_PASSWORD, DB_NAME. A bracketed IPv6
 *   host is printed bare for Postgres (libpq takes it so, as Connection does);
 * - MySQL only: DB_SSL_KEY, DB_SSL_CERT and DB_SSL_CA when set. Kanboard's Postgres driver takes no SSL settings
 *   (Connection refuses them for Postgres), so a line for one would do nothing.
 *
 * DB_PASSWORD is always the literal `<password>`: the admin types the password in. The real one never reaches a
 * line, whatever the settings hold.
 */
final class ConfigLines
{
    public const PASSWORD = '<password>';

    private const ENGINES = ['sqlite', 'mysql', 'postgres'];

    // The constant's name as printed for the admin; Core never reads Kanboard's constant (CoreIsolationTest allows this line).
    private const DRIVER_NAME = 'DB_DRIVER';

    /**
     * @param array{driver: string, hostname?: ?string, port?: int|string|null, username?: ?string, password?: ?string,
     *     database?: ?string, filename?: ?string, ssl_key?: ?string, ssl_cert?: ?string, ssl_ca?: ?string} $settings
     *     the target's connection settings (Connection::open's), a SQLite filename already resolved to its path
     * @return array{config: list<string>, env: list<string>} config.php lines, and the same as environment variables
     */
    public static function for(array $settings): array
    {
        $values = self::values($settings);
        $config = [];
        $env = [];
        foreach ($values as $name => $value) {
            $config[] = 'define('.var_export($name, true).', '.var_export($value, true).');';
            $env[] = $name.'='.self::envValue((string) $value);
        }

        return ['config' => $config, 'env' => $env];
    }

    /** @return array<string, int|string> constant name => value, in the order they are printed */
    private static function values(array $settings): array
    {
        $driver = (string) ($settings['driver'] ?? '');
        if (!in_array($driver, self::ENGINES, true)) {
            throw new InvalidArgumentException('Unsupported database driver');
        }
        if ($driver === 'sqlite') {
            $file = (string) ($settings['filename'] ?? '');
            if ($file === '' || str_contains($file, "\0")) {
                throw new InvalidArgumentException('The SQLite filename is missing or holds a NUL');
            }

            return [self::DRIVER_NAME => 'sqlite', 'DB_FILENAME' => $file];
        }

        $host = (string) ($settings['hostname'] ?? '');
        $values = [self::DRIVER_NAME => $driver, 'DB_HOSTNAME' => $driver === 'postgres' ? Connection::bareHost($host) : $host];
        $port = (string) ($settings['port'] ?? '');
        if ($port !== '') {
            $values['DB_PORT'] = (int) $port;
        }
        $values += [
            'DB_USERNAME' => (string) ($settings['username'] ?? ''),
            'DB_PASSWORD' => self::PASSWORD,
            'DB_NAME' => (string) ($settings['database'] ?? ''),
        ];
        foreach (['ssl_key' => 'DB_SSL_KEY', 'ssl_cert' => 'DB_SSL_CERT', 'ssl_ca' => 'DB_SSL_CA'] as $key => $name) {
            if ($driver === 'mysql' && (string) ($settings[$key] ?? '') !== '') {
                $values[$name] = (string) $settings[$key];
            }
        }

        return $values;
    }

    /**
     * A value as a shell or env-file line takes it: as is when it is plain, else in single quotes. `<password>`
     * stays bare, as the placeholder the admin replaces.
     */
    private static function envValue(string $value): string
    {
        if ($value === self::PASSWORD || preg_match('#^[A-Za-z0-9._:/@+-]*$#D', $value) === 1) {
            return $value;
        }

        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
