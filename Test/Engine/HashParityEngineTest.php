<?php
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use PHPUnit\Framework\TestCase;

/**
 * The same seed hashes the same on SQLite, MariaDB and Postgres.
 *
 * Each engine runs in its own process (testing/lifeboat/engine-tests.sh), so this test writes its per-table
 * hashes to LIFEBOAT_PARITY_DIR/<engine>.<profile>.json, one table per line, and the script's `all` run compares
 * the three files and names the first table that differs.
 *
 * @group engines
 */
class HashParityEngineTest extends TestCase
{
    // Columns compared at single precision on every engine (Decision 13): the union of the columns that are single
    // precision on any engine. Hard-coded for Kanboard 1.2.47 because each engine's process sees only its own
    // catalog: MySQL FLOAT is all six, Postgres real (ruling R13) is currencies.rate and
    // subtask_time_tracking.time_spent, SQLite has none. Each run asserts its own single columns are in this list.
    private const FORCED_SINGLE = [
        'currencies' => ['rate'],
        'subtask_time_tracking' => ['time_spent'],
        'subtasks' => ['time_estimated', 'time_spent'],
        'tasks' => ['time_estimated', 'time_spent'],
    ];

    // Legacy columns only SQLite's migrations keep; hashes are over the intersection (spec Archive), as a move
    // copies it. The comparison in engine-tests.sh sees each table's column list, so a stale entry shows.
    private const SQLITE_ONLY = [
        'project_has_users' => ['is_owner'],
        'projects' => ['default_swimlane', 'is_everybody_allowed', 'show_default_swimlane'],
        'users' => ['is_admin', 'is_project_admin'],
    ];

    // Kanboard 1.2.47's SQLite and Postgres migrations seed links 6-11 in this order; MySQL's pairs each label
    // the other way round. A copy keeps the source's ids, so for the same-seed comparison all three use these.
    private const LINKS = [
        6 => ['is a child of', 7], 7 => ['is a parent of', 6], 8 => ['targets milestone', 9],
        9 => ['is a milestone of', 8], 10 => ['fixes', 11], 11 => ['is fixed by', 10],
    ];

    // Never in an archive (spec Decision 14); schema_version also exists on MySQL and Postgres only.
    private const NEVER_COPIED = ['schema_version', 'plugin_schema_versions', 'sessions', 'remember_me'];

    public static function tearDownAfterClass(): void
    {
        EngineFixture::dropAll();
    }

    public static function profiles(): array
    {
        return ['basic' => ['basic'], 'edge' => ['edge']];
    }

    /** @dataProvider profiles */
    public function testSameSeedSameHashOnEveryEngine(string $profile): void
    {
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $pdo = EngineFixture::fresh($engine);
        EngineFixture::seed($pdo, $profile);
        // Rows inserted out of key order: Postgres keeps them in heap (insertion) order, so a reader without
        // ORDER BY reads 12, 11 there (then keyset skips 10 and repeats 12) and 10, 11, 12 on SQLite and InnoDB,
        // which store by key, and the hashes part.
        foreach ([12, 11, 10] as $id) {
            $pdo->prepare('INSERT INTO tags (id, name, project_id, color_id) VALUES (?, ?, 1, ?)')->execute([$id, "out-of-order $id", '']);
        }

        // What each install generates for itself: the admin's bcrypt hash and the API and webhook tokens.
        $pdo->exec("UPDATE users SET password = 'fixture' WHERE id = 1");
        $option = $engine === 'mysql' ? '`option`' : '"option"';
        $pdo->exec("UPDATE settings SET value = 'fixture' WHERE $option IN ('api_token', 'webhook_token')");
        $pdo->exec('DELETE FROM links WHERE id >= 6');
        foreach (self::LINKS as $id => [$label, $opposite]) {
            $pdo->prepare('INSERT INTO links (id, label, opposite_id) VALUES (?, ?, ?)')->execute([$id, $label, $opposite]);
        }

        $introspector = new Introspector($pdo);
        $lines = [];
        foreach (array_diff($introspector->tables(), self::NEVER_COPIED) as $name) {
            $table = $introspector->table($name);
            foreach ($table->columns as $column => $info) {
                if ($info['float'] === 'single') {
                    $this->assertContains($column, self::FORCED_SINGLE[$name] ?? [], "$engine: $name.$column is single precision but not in FORCED_SINGLE");
                }
            }
            $rows = [];
            foreach ((new RowReader($pdo, $table, 2))->rows() as $row) {
                $rows[] = Normaliser::row($row, $table);
            }
            $columns = array_values(array_diff(array_keys($table->columns), self::SQLITE_ONLY[$name] ?? []));
            sort($columns, SORT_STRING);
            $hash = TableHasher::hash($rows, $columns, array_fill_keys(self::FORCED_SINGLE[$name] ?? [], 'single'));
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
            $lines[] = json_encode($name).': '.json_encode(['rows' => count($rows), 'sha256' => $hash, 'columns' => $columns], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        $this->assertGreaterThan(40, count($lines));

        $dir = (string) getenv('LIFEBOAT_PARITY_DIR');
        if ($dir !== '') {
            $this->assertNotFalse(file_put_contents("$dir/$engine.$profile.json", "{\n".implode(",\n", $lines)."\n}\n"));
        }
    }
}
