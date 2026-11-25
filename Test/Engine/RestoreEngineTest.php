<?php
use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveReader;
use Kanboard\Plugin\Lifeboat\Core\Copy\CopyPlan;
use Kanboard\Plugin\Lifeboat\Core\Copy\RowCopier;
use Kanboard\Plugin\Lifeboat\Core\Copy\Verifier;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use Kanboard\Plugin\Lifeboat\Test\Engine\RestoreFixture;
use PHPUnit\Framework\TestCase;

/**
 * A same-engine restore on every engine: export A, replace a fresh B's rows with it inside one transaction,
 * verify before commit.
 *
 * @group engines
 */
class RestoreEngineTest extends TestCase
{
    private string $dir;
    private ?ArchiveReader $reader = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lifeboat-restore-engine-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/tmp', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->reader?->close();
        RestoreFixture::rmTree($this->dir);
    }

    public static function tearDownAfterClass(): void
    {
        EngineFixture::dropAll();
    }

    public static function profiles(): array
    {
        return ['basic' => ['basic'], 'edge (Postgres booleans, emoji, big ids)' => ['edge']];
    }

    /** @dataProvider profiles */
    public function testRoundTripEachEngine(string $profile): void
    {
        // Kills: the Postgres setval skipped (the new task collides with a restored id); booleans bound so
        // Postgres refuses them; a hash that differs after the copy.
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $a = EngineFixture::fresh($engine);
        EngineFixture::seed($a, $profile);
        $this->reader = RestoreFixture::archive($a, $this->dir);
        $m = $this->reader->manifest();
        $b = EngineFixture::fresh($engine);

        $plan = CopyPlan::forTarget(new Introspector($b), $m, []);
        $reader = $this->reader;
        (new RowCopier($b))->replace($plan, fn (string $t) => $reader->rows($t), fn () => (new Verifier())->verify($b, $plan, $m, fn (string $t) => $reader->rows($t)));
        $this->assertFalse($b->inTransaction());

        $introspector = new Introspector($b);
        $this->assertNotContains('tasks', array_keys($plan->droppedColumns));
        foreach ($plan->tables as $table) {
            $t = $m->table($table);
            $this->assertSame($t['sha256'], TableHasher::hash(self::normalised($b, $introspector->table($table)), $t['columns'], $t['float_precision']), $table);
        }
        $this->assertContains('tasks', $plan->tables);

        $maxTask = (int) $b->query('SELECT MAX(id) FROM tasks')->fetchColumn();
        // Bound, untyped values: Postgres reads '1' as a boolean for is_active.
        $b->prepare('INSERT INTO tasks (title, project_id, column_id, swimlane_id, is_active, date_creation, date_modification, date_moved, color_id,
            owner_id, creator_id, position, score, time_estimated, time_spent) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(['After restore', 1, 1, 1, 1, 0, 0, 0, 'yellow', 0, 0, 9, 0, 0, 0]);
        $newId = (int) $b->query("SELECT id FROM tasks WHERE title = 'After restore'")->fetchColumn();
        $this->assertGreaterThan($maxTask, $newId);
        if ($engine === 'mysql') {
            $this->assertSame(1, (int) $b->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn(), 'FK checks restored');
            $this->assertStringNotContainsString('NO_AUTO_VALUE_ON_ZERO', (string) $b->query('SELECT @@SESSION.sql_mode')->fetchColumn());
        }
    }

    public function testOrphanDetected(): void
    {
        // Kills: no orphan check (MySQL runs with FK checks off; Postgres with RI triggers off here), or the check
        // run after commit.
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $a = EngineFixture::fresh($engine);
        EngineFixture::seed($a, 'basic');
        $this->reader = RestoreFixture::archive($a, $this->dir);
        $m = $this->reader->manifest();
        $b = EngineFixture::fresh($engine);
        EngineFixture::seed($b, 'basic');
        $b->exec("UPDATE tasks SET title = 'B only' WHERE id = 1");
        $before = RestoreFixture::dump($b);
        $plan = CopyPlan::forTarget(new Introspector($b), $m, []);
        $reader = $this->reader;

        try {
            (new RowCopier($b))->replace($plan, fn (string $t) => $reader->rows($t), function () use ($b, $engine, $plan, $m, $reader): void {
                // Delete a project without its cascade, so its children are left orphaned. SQLite cascades even with
                // deferred keys, so there a task is pointed at a project that doesn't exist instead.
                match ($engine) {
                    'sqlite' => $b->exec('UPDATE tasks SET project_id = 999 WHERE id = 3'),
                    'mysql' => $b->exec('DELETE FROM projects WHERE id = 1'),
                    'postgres' => $b->exec("SET LOCAL session_replication_role = replica; DELETE FROM projects WHERE id = 1"),
                };
                (new Verifier())->verify($b, $plan, $m, fn (string $t) => $reader->rows($t));
            });
            $this->fail('verify_failed expected');
        } catch (LifeboatException $e) {
            $this->assertSame('verify_failed', $e->code());
            $context = $e->context();
            $this->assertSame('orphan', $context['check']);
            if ($engine === 'sqlite') {
                $this->assertSame(['table' => 'tasks', 'id' => 3, 'row' => null, 'check' => 'orphan'], $context);
            } else {
                $refs = array_column((new Introspector($b))->table($context['table'])->foreignKeys, 'refTable');
                $this->assertContains('projects', $refs, $context['table'].' references projects');
                $this->assertIsInt($context['id']);
            }
        }
        $this->assertFalse($b->inTransaction());
        $this->assertSame($before, RestoreFixture::dump($b), 'rolled back');
    }

    public function testRowsOutsideThePlanRefused(): void
    {
        // Kills (ruling R20): deleting tasks cascading into a target-only table (Postgres, SQLite) or leaving its
        // rows orphaned unseen (MySQL, foreign key checks off).
        EngineFixture::skipUnlessEngine($this, ...EngineFixture::ENGINES);
        $engine = EngineFixture::engine();
        $a = EngineFixture::fresh($engine);
        EngineFixture::seed($a, 'basic');
        $this->reader = RestoreFixture::archive($a, $this->dir);
        $m = $this->reader->manifest();
        $b = EngineFixture::fresh($engine);
        EngineFixture::seed($b, 'basic');
        $b->exec('CREATE TABLE plugin_notes (id INTEGER NOT NULL PRIMARY KEY, task_id INTEGER NOT NULL, FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE)');
        $b->exec('INSERT INTO plugin_notes (id, task_id) VALUES (1, 1)');
        $before = RestoreFixture::dump($b);
        $plan = CopyPlan::forTarget(new Introspector($b), $m, []);
        $reader = $this->reader;

        try {
            (new RowCopier($b))->replace($plan, fn (string $t) => $reader->rows($t), fn () => (new Verifier())->verify($b, $plan, $m, fn (string $t) => $reader->rows($t)));
            $this->fail('table_unowned expected');
        } catch (LifeboatException $e) {
            $this->assertSame('table_unowned', $e->code());
            $this->assertSame(['table' => 'plugin_notes', 'side' => 'target'], $e->context());
        }
        $this->assertFalse($b->inTransaction());
        $this->assertSame($before, RestoreFixture::dump($b));
    }

    private static function normalised(PDO $pdo, TableInfo $info): Generator
    {
        foreach ((new RowReader($pdo, $info))->rows() as $row) {
            yield Normaliser::row($row, $info);
        }
    }
}
