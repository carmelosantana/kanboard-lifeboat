<?php
namespace Kanboard\Plugin\Lifeboat\Test\Engine;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use PDO;
use PHPUnit\Framework\TestCase;
use PicoDb\Database;
use RuntimeException;

/**
 * Throwaway Kanboard databases on SQLite, MariaDB and Postgres for the engine tests.
 *
 * testing/lifeboat/engine-tests.sh runs `phpunit --group engines` once per engine in its own process, because
 * Kanboard's core schema for every engine lives in the one `\Schema` namespace and only one can load. It sets
 * LIFEBOAT_ENGINE and the admin URLs LIFEBOAT_TEST_MYSQL / LIFEBOAT_TEST_PGSQL. On the host none is set and every
 * engine test skips; fresh('sqlite') works anywhere.
 */
final class EngineFixture
{
    public const ENGINES = ['sqlite', 'mysql', 'postgres'];

    // Kanboard 1.2.47's core tables, minus schema_version (PicoDb's own, MySQL and Postgres only), recorded from the fixture on each engine
    // on 2026-11-24: the three lists were identical (47 tables). fresh() runs core migrations only, so this is
    // "core only": no plugin's tables (Lifeboat's, SchedulerPlugin's) are in it; plugin_schema_versions is core's.
    // A change in Kanboard or in the Introspector fails loudly here.
    public const KANBOARD_1_2_47_TABLES = [
        'action_has_params', 'actions', 'column_has_move_restrictions', 'column_has_restrictions', 'columns',
        'comments', 'currencies', 'custom_filters', 'group_has_users', 'groups', 'invites', 'last_logins', 'links',
        'password_reset', 'plugin_schema_versions', 'predefined_task_descriptions', 'project_activities',
        'project_daily_column_stats', 'project_daily_stats', 'project_has_categories', 'project_has_files',
        'project_has_groups', 'project_has_metadata', 'project_has_notification_types', 'project_has_roles',
        'project_has_users', 'project_role_has_restrictions', 'projects', 'remember_me', 'sessions', 'settings',
        'subtask_time_tracking', 'subtasks', 'swimlanes', 'tags', 'task_has_external_links', 'task_has_files',
        'task_has_links', 'task_has_metadata', 'task_has_tags', 'tasks', 'transitions', 'user_has_metadata',
        'user_has_notification_types', 'user_has_notifications', 'user_has_unread_notifications', 'users',
    ];

    private const DIALECTS = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'];

    /** @var array<int, array{0: string, 1: string}> engine and database name (SQLite: file path) */
    private static array $created = [];

    /** @var array<string, string> engine => the database fresh() clones */
    private static array $templates = [];

    public static function skipUnlessEngine(TestCase $test, string ...$engines): void
    {
        $engine = (string) getenv('LIFEBOAT_ENGINE');
        if ($engine === '') {
            $test->markTestSkipped('engine test: run it with bash testing/lifeboat/engine-tests.sh');
        }
        if (!in_array($engine, self::ENGINES, true)) {
            throw new RuntimeException("LIFEBOAT_ENGINE must be one of ".implode(', ', self::ENGINES).", not $engine");
        }
        if (!in_array($engine, $engines, true)) {
            $test->markTestSkipped("not for $engine");
        }
    }

    /** The engine this process tests (LIFEBOAT_ENGINE), for tests that run on every engine. */
    public static function engine(): string
    {
        return (string) getenv('LIFEBOAT_ENGINE');
    }

    /**
     * A new, uniquely named database holding Kanboard's core schema at \Schema\VERSION, as Kanboard's own
     * migrations build it. Answers Lifeboat's kind of connection to it (Connection::open()).
     *
     * The migrations run once per process through PicoDb, into a template; each call clones it, because the 139
     * MySQL migrations take about 30 s. SQLite copies the file, Postgres uses CREATE DATABASE … TEMPLATE, MySQL
     * replays SHOW CREATE TABLE (foreign keys, collations, AUTO_INCREMENT included) and copies the seeded rows.
     */
    public static function fresh(string $engine): PDO
    {
        self::loadCoreSchema($engine);
        $template = self::$templates[$engine] ??= self::migrateTemplate($engine);
        $name = self::create($engine, $template);

        if ($engine === 'sqlite') {
            copy($template, $name);
        } elseif ($engine === 'mysql') {
            $admin = self::admin($engine);
            $admin->exec('SET FOREIGN_KEY_CHECKS = 0');
            $admin->exec('USE '.self::mysqlId($name));
            $tables = $admin->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_type = 'BASE TABLE'");
            $tables->execute([$template]);
            foreach ($tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
                $admin->exec($admin->query('SHOW CREATE TABLE '.self::mysqlId($template, $table))->fetchColumn(1));
                $admin->exec('INSERT INTO '.self::mysqlId($name, $table).' SELECT * FROM '.self::mysqlId($template, $table));
            }
        }

        return self::connect($engine, $name);
    }

    /**
     * A new, empty database on $engine (no tables), recorded for dropAll(). Loads no Kanboard schema, so a process
     * testing one engine can open a blank target on another (a move target).
     */
    public static function blank(string $engine): PDO
    {
        if (!isset(self::DIALECTS[$engine])) {
            throw new RuntimeException("unknown engine $engine");
        }

        return self::connect($engine, self::create($engine));
    }

    /**
     * Settings for Kanboard's own database layer (PicoDb\Database) on a database fresh() or blank() made.
     */
    public static function picoDbSettings(string $engine, PDO $pdo): array
    {
        return self::settings($engine, $pdo) + ($engine === 'mysql' ? ['charset' => 'utf8mb4'] : []);
    }

    /** A database (SQLite: a path) with a unique lb_t_ name, recorded for dropAll(). Postgres copies $template. */
    private static function create(string $engine, string $template = 'template0'): string
    {
        $name = 'lb_t_'.bin2hex(random_bytes(6));
        if ($engine === 'sqlite') {
            $name = sys_get_temp_dir().'/'.$name.'.sqlite';
        } else {
            self::admin($engine)->exec($engine === 'mysql'
                ? 'CREATE DATABASE '.self::mysqlId($name).' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
                : "CREATE DATABASE \"$name\" ENCODING 'UTF8' TEMPLATE \"$template\"");
        }
        self::$created[] = [$engine, $name];

        return $name;
    }

    /** Kanboard's migrations, through PicoDb as Kanboard runs them, into a new database. */
    private static function migrateTemplate(string $engine): string
    {
        $name = self::create($engine);
        if ($engine === 'sqlite') {
            $db = new Database(['driver' => 'sqlite', 'filename' => $name]);
        } else {
            $url = self::url($engine);
            $db = new Database([
                'driver' => $engine,
                'hostname' => $url['host'],
                'port' => $url['port'] ?? null,
                'username' => $url['user'],
                'password' => $url['pass'],
                'database' => $name,
                'charset' => 'utf8mb4',
            ]);
        }
        if (!$db->schema()->check(\Schema\VERSION)) {
            throw new RuntimeException("Kanboard migrations failed on $engine: ".implode(', ', $db->getLogMessages()));
        }
        $db->getDriver()->closeConnection();

        return $name;
    }

    /**
     * Every connection Lifeboat opens: exceptions on, and on MySQL no LOAD DATA LOCAL INFILE (Adminer
     * CVE-2021-43008, a hostile server reading client files).
     */
    public static function pdoOptions(string $engine): array
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if ($engine === 'mysql') {
            $options[PDO::MYSQL_ATTR_LOCAL_INFILE] = false;
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = 'SET sql_mode = STRICT_ALL_TABLES, NAMES utf8mb4';
        }

        return $options;
    }

    /** Loads a synthetic data set: `basic` (a small, ordinary board) or `edge` (basic plus the awkward values). */
    public static function seed(PDO $pdo, string $profile): void
    {
        if (!in_array($profile, ['basic', 'edge'], true)) {
            throw new RuntimeException("unknown seed profile $profile");
        }
        $rows = self::basicRows();
        if ($profile === 'edge') {
            $rows = array_merge_recursive($rows, self::edgeRows());
            // Plugin rows only where the plugin's tables exist (fresh() builds Kanboard's core tables only).
            $have = (new Introspector($pdo))->tables();
            foreach (self::pluginEdgeRows() as $table => $list) {
                if (in_array($table, $have, true)) {
                    $rows[$table] = $list;
                }
            }
        }

        $q = fn (string $id) => Connection::quoteIdentifier(Connection::driver($pdo), $id);
        $pdo->beginTransaction();
        foreach ($rows as $table => $list) {
            foreach ($list as $row) {
                $cols = array_keys($row);
                $pdo->prepare('INSERT INTO '.$q($table).' ('.implode(', ', array_map($q, $cols)).') VALUES ('.implode(', ', array_fill(0, count($cols), '?')).')')
                    ->execute(array_values($row));
            }
        }
        $pdo->commit();

        // Ids are explicit so every engine holds the same rows; Postgres sequences don't follow explicit ids.
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            foreach (array_keys($rows) as $table) {
                if ($rows[$table] !== [] && array_key_exists('id', $rows[$table][0])) {
                    $pdo->query("SELECT setval(pg_get_serial_sequence('$table', 'id'), (SELECT MAX(id) FROM $table))");
                }
            }
        }
    }

    /**
     * Drops every database fresh() made in this process. Call it from tearDownAfterClass(). A failed drop doesn't
     * stop the others; the failures are thrown together at the end.
     */
    public static function dropAll(): void
    {
        $created = self::$created;
        self::$created = [];
        self::$templates = [];
        $errors = [];
        foreach ($created as [$engine, $name]) {
            try {
                if ($engine === 'sqlite') {
                    foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                        @unlink($name.$suffix);
                    }
                } elseif ($engine === 'mysql') {
                    self::admin($engine)->exec('DROP DATABASE IF EXISTS '.self::mysqlId($name));
                } else {
                    self::admin($engine)->exec("DROP DATABASE IF EXISTS \"$name\" WITH (FORCE)");
                }
            } catch (\Throwable $e) {
                $errors[] = "$engine $name: ".$e->getMessage();
            }
        }
        if ($errors !== []) {
            throw new RuntimeException('dropAll() could not drop: '.implode('; ', $errors));
        }
    }

    /**
     * Connection::open() settings for a database fresh() made, from its PDO (MySQL: DATABASE(), Postgres:
     * current_database(), SQLite: the main file).
     */
    public static function settings(string $engine, PDO $pdo): array
    {
        if ($engine === 'sqlite') {
            $file = $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];

            return ['driver' => 'sqlite', 'filename' => $file];
        }

        return self::settingsFor($engine, (string) $pdo->query($engine === 'mysql' ? 'SELECT DATABASE()' : 'SELECT current_database()')->fetchColumn());
    }

    private static function settingsFor(string $engine, string $name): array
    {
        if ($engine === 'sqlite') {
            return ['driver' => 'sqlite', 'filename' => $name];
        }
        $url = self::url($engine);

        return ['driver' => $engine, 'hostname' => $url['host'], 'port' => $url['port'] ?? null, 'username' => $url['user'],
            'password' => $url['pass'], 'database' => $name];
    }

    /** Lifeboat's own kind of connection to a test database. */
    private static function connect(string $engine, string $name): PDO
    {
        return Connection::open(self::settingsFor($engine, $name));
    }

    /** A quoted MySQL identifier (db or db.table). The names are lb_t_<hex> or from information_schema. */
    private static function mysqlId(string ...$parts): string
    {
        return implode('.', array_map(fn (string $p) => '`'.str_replace('`', '``', $p).'`', $parts));
    }

    /** The server's admin connection (no database for MySQL, the `postgres` database for Postgres). */
    private static function admin(string $engine): PDO
    {
        $url = self::url($engine);

        return new PDO(self::dsn($engine, $url, $engine === 'mysql' ? null : 'postgres'), $url['user'], $url['pass'], self::pdoOptions($engine));
    }

    private static function dsn(string $engine, array $url, ?string $name): string
    {
        $port = isset($url['port']) ? ';port='.$url['port'] : '';
        if ($engine === 'mysql') {
            return 'mysql:host='.$url['host'].$port.($name !== null ? ';dbname='.$name : '').';charset=utf8mb4';
        }

        return 'pgsql:host='.$url['host'].$port.';dbname='.$name;
    }

    /** @return array{host: string, port?: int, user: string, pass: string} */
    private static function url(string $engine): array
    {
        $var = $engine === 'mysql' ? 'LIFEBOAT_TEST_MYSQL' : 'LIFEBOAT_TEST_PGSQL';
        $url = parse_url((string) getenv($var));
        if (!is_array($url) || !isset($url['host'], $url['user'], $url['pass'])) {
            throw new RuntimeException("$var is not set to a scheme://user:password@host/ URL");
        }

        return ['host' => $url['host'], 'user' => rawurldecode($url['user']), 'pass' => rawurldecode($url['pass'])]
            + (isset($url['port']) ? ['port' => $url['port']] : []);
    }

    /**
     * Kanboard's \Schema for one engine. Every engine shares that namespace, so a process holds one. Its migrations
     * read DB_DRIVER (Schema\get_last_insert_id() uses LASTVAL() on postgres), whose values match the engine names.
     */
    private static function loadCoreSchema(string $engine): void
    {
        if (!isset(self::DIALECTS[$engine])) {
            throw new RuntimeException("unknown engine $engine");
        }
        if (!defined('DB_DRIVER')) {
            define('DB_DRIVER', $engine);
        } elseif (DB_DRIVER !== $engine) {
            throw new RuntimeException('DB_DRIVER is '.DB_DRIVER.", so Kanboard's migrations can't build $engine here; run one engine per process");
        }
        $dir = realpath(dirname((new \ReflectionClass(Role::class))->getFileName(), 3).'/Schema');
        $want = $dir.'/'.self::DIALECTS[$engine].'.php';
        foreach (self::DIALECTS as $dialect) {
            if ($dir.'/'.$dialect.'.php' !== $want && in_array($dir.'/'.$dialect.'.php', array_map('realpath', get_included_files()), true)) {
                throw new RuntimeException("Kanboard's $dialect schema is already loaded; run one engine per process");
            }
        }
        require_once $want;
    }

    /**
     * SchedulerPlugin's rows for the edge profile (its tables exist when a test builds them, as
     * CrossRestoreEngineTest does through TargetSchemaBuilder): ids at 2^31−1, the INT maximum on MySQL and
     * Postgres, and `trigger`, a reserved word on MySQL.
     */
    private static function pluginEdgeRows(): array
    {
        $t = 1795000000;

        return [
            'scheduler_runs' => [
                ['id' => 2147483647, 'started_at' => $t, 'finished_at' => $t + 2, 'trigger' => 'cron', 'moved_count' => 1, 'is_dry_run' => 0],
            ],
            'scheduler_moves' => [
                ['id' => 2147483646, 'run_id' => 2147483647, 'project_id' => 1, 'task_id' => 2147483000, 'old_date' => $t, 'new_date' => $t + 86400, 'reason' => 'overdue 🛟'],
            ],
        ];
    }

    /** @return array<string, array<int, array<string, mixed>>> table => rows, in insert order */
    private static function basicRows(): array
    {
        $t = 1795000000;

        return [
            'users' => [
                // lock_expiration_date is explicit: its default is 0 on SQLite and Postgres, NULL on MySQL.
                ['id' => 2, 'username' => 'alice', 'password' => '', 'name' => 'Alice Example', 'email' => 'alice@example.test', 'role' => Role::APP_MANAGER,
                    'lock_expiration_date' => 0],
                ['id' => 3, 'username' => 'bob', 'password' => '', 'name' => 'Bob Example', 'email' => 'bob@example.test', 'role' => Role::APP_USER,
                    'lock_expiration_date' => 0],
            ],
            'projects' => [
                ['id' => 1, 'name' => 'Lifeboat fixture', 'is_active' => 1, 'last_modified' => $t, 'owner_id' => 2, 'identifier' => 'LBF'],
            ],
            'columns' => [
                ['id' => 1, 'title' => 'Backlog', 'position' => 1, 'project_id' => 1, 'task_limit' => 0],
                ['id' => 2, 'title' => 'Doing', 'position' => 2, 'project_id' => 1, 'task_limit' => 3],
                ['id' => 3, 'title' => 'Done', 'position' => 3, 'project_id' => 1, 'task_limit' => 0],
            ],
            'swimlanes' => [
                ['id' => 1, 'name' => 'Default swimlane', 'position' => 1, 'is_active' => 1, 'project_id' => 1],
            ],
            'project_has_users' => [
                ['project_id' => 1, 'user_id' => 2, 'role' => Role::PROJECT_MANAGER],
                ['project_id' => 1, 'user_id' => 3, 'role' => Role::PROJECT_MEMBER],
            ],
            'tasks' => [
                ['id' => 1, 'title' => 'Write the backup', 'description' => 'Plain text.', 'date_creation' => $t, 'date_modification' => $t, 'date_moved' => $t,
                    'color_id' => 'yellow', 'project_id' => 1, 'column_id' => 1, 'swimlane_id' => 1, 'owner_id' => 2, 'creator_id' => 2,
                    'position' => 1, 'is_active' => 1, 'score' => 3, 'time_estimated' => 1.5, 'time_spent' => 0.1],
                ['id' => 2, 'title' => 'Test the restore', 'description' => '', 'date_creation' => $t + 60, 'date_modification' => $t + 60, 'date_moved' => $t + 60,
                    'color_id' => 'blue', 'project_id' => 1, 'column_id' => 2, 'swimlane_id' => 1, 'owner_id' => 3, 'creator_id' => 2,
                    'position' => 1, 'is_active' => 1, 'score' => 0, 'time_estimated' => 0, 'time_spent' => 0.3],
                ['id' => 3, 'title' => 'Ship it', 'description' => 'Done.', 'date_creation' => $t + 120, 'date_modification' => $t + 120, 'date_moved' => $t + 120,
                    'date_completed' => $t + 180, 'color_id' => 'green', 'project_id' => 1, 'column_id' => 3, 'swimlane_id' => 1, 'owner_id' => 0,
                    'creator_id' => 3, 'position' => 1, 'is_active' => 0, 'score' => 0, 'time_estimated' => 0, 'time_spent' => 0],
            ],
            'subtasks' => [
                ['id' => 1, 'title' => 'Pick a cipher', 'status' => 2, 'time_estimated' => 0.5, 'time_spent' => 0.25, 'task_id' => 1, 'user_id' => 2, 'position' => 1],
                ['id' => 2, 'title' => 'Write the manifest', 'status' => 0, 'time_estimated' => 1, 'time_spent' => 0, 'task_id' => 1, 'user_id' => 0, 'position' => 2],
            ],
            'comments' => [
                ['id' => 1, 'task_id' => 1, 'user_id' => 3, 'date_creation' => $t + 30, 'date_modification' => $t + 30, 'comment' => 'Looks right.', 'reference' => '', 'visibility' => Role::APP_USER],
            ],
            'tags' => [
                ['id' => 1, 'name' => 'backup', 'project_id' => 1, 'color_id' => ''],
                ['id' => 2, 'name' => 'global', 'project_id' => 0, 'color_id' => 'red'],
            ],
            'task_has_tags' => [
                ['task_id' => 1, 'tag_id' => 1],
                ['task_id' => 2, 'tag_id' => 2],
            ],
        ];
    }

    /**
     * Values a cross-engine copy can get wrong: emoji, ids near 2^31−1, a BIGINT timestamp near 2^53, case-folding
     * pairs where no unique constraint applies, floats with more digits than a 4-byte float keeps (MySQL FLOAT,
     * Postgres real: compared at single precision, Decision 13), and a currency code shorter than its CHAR(3) on
     * MySQL and Postgres (Postgres pads it, MySQL strips the padding).
     */
    private static function edgeRows(): array
    {
        $t = 1795000000;

        return [
            'tasks' => [
                ['id' => 2147483000, 'title' => 'Emoji 🛟 and ü, ß, 漢字', 'description' => "Line one\nLine two\t🚣", 'date_creation' => $t,
                    'date_modification' => $t, 'date_moved' => $t, 'date_due' => 9007199254740000, 'color_id' => 'red', 'project_id' => 1,
                    'column_id' => 1, 'swimlane_id' => 1, 'owner_id' => 2, 'creator_id' => 2, 'position' => 2, 'is_active' => 1, 'score' => 2147483000,
                    'time_estimated' => 0.123456789, 'time_spent' => 0.2],
                ['id' => 2147483001, 'title' => 'Case pair', 'description' => '', 'date_creation' => $t, 'date_modification' => $t, 'date_moved' => $t,
                    'color_id' => 'grey', 'project_id' => 1, 'column_id' => 1, 'swimlane_id' => 1, 'owner_id' => 0, 'creator_id' => 2,
                    'position' => 3, 'is_active' => 1, 'score' => 0, 'time_estimated' => 0, 'time_spent' => 0],
                ['id' => 2147483002, 'title' => 'CASE PAIR', 'description' => '', 'date_creation' => $t, 'date_modification' => $t, 'date_moved' => $t,
                    'color_id' => 'grey', 'project_id' => 1, 'column_id' => 1, 'swimlane_id' => 1, 'owner_id' => 0, 'creator_id' => 2,
                    'position' => 4, 'is_active' => 1, 'score' => 0, 'time_estimated' => 0, 'time_spent' => 0],
            ],
            'currencies' => [
                ['currency' => 'XTS', 'rate' => 1.23456789],
                ['currency' => 'ZZ', 'rate' => 0.5],
                // Across a 7-digit midpoint: the double prints 1.123457 at 7 digits, its float32 1.123456 (review I1).
                ['currency' => 'XTR', 'rate' => 1.1234565],
            ],
            'comments' => [
                ['id' => 2147483000, 'task_id' => 2147483000, 'user_id' => 2, 'date_creation' => $t, 'date_modification' => $t,
                    'comment' => '👍🏽 zero-width joiner: 👩‍💻', 'reference' => '', 'visibility' => Role::APP_USER],
            ],
        ];
    }
}
