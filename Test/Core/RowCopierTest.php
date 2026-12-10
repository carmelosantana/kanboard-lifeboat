<?php
use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveReader;
use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Copy\CopyPlan;
use Kanboard\Plugin\Lifeboat\Core\Copy\RowCopier;
use Kanboard\Plugin\Lifeboat\Core\Copy\Verifier;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Core\Policy;
use Kanboard\Plugin\Lifeboat\Test\Engine\EngineFixture;
use Kanboard\Plugin\Lifeboat\Test\Engine\RestoreFixture;
use PHPUnit\Framework\TestCase;

/**
 * The copy plan, the transactional row copier and the verifier on SQLite, on the host: archive A, replace B's
 * rows with it, verify before commit; any failure leaves B exactly as it was.
 */
class RowCopierTest extends TestCase
{
    private string $dir;
    private PDO $a;
    private PDO $b;
    private ?ArchiveReader $reader = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lifeboat-copy-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/tmp', 0700, true);
        $this->a = EngineFixture::fresh('sqlite');
        EngineFixture::seed($this->a, 'basic');
        $this->b = EngineFixture::fresh('sqlite');
        EngineFixture::seed($this->b, 'basic');
        // B differs from A, so a copy that does nothing (or half) shows.
        $this->b->exec("UPDATE tasks SET title = 'B only' WHERE id = 2");
        $this->b->exec("INSERT INTO tasks (id, title, project_id, column_id, swimlane_id, is_active, date_creation) VALUES (40, 'B extra', 1, 1, 1, 1, 0)");
        $this->a->exec("INSERT INTO tags (id, name, project_id, color_id) VALUES (3, 'A only', 1, '')");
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

    private function archive(): ArchiveReader
    {
        return $this->reader = RestoreFixture::archive($this->a, $this->dir);
    }

    private function plan(Manifest $m, array $skip = []): CopyPlan
    {
        return CopyPlan::forTarget(new Introspector($this->b), $m, $skip);
    }

    /** Replaces B with A's archive, verifying before commit; $tamper runs inside the transaction first. */
    private function restore(?Closure $tamper = null): void
    {
        $reader = $this->archive();
        $plan = $this->plan($reader->manifest());
        (new RowCopier($this->b))->replace($plan, fn (string $t) => $reader->rows($t), function () use ($tamper, $plan, $reader): void {
            if ($tamper !== null) {
                $tamper();
            }
            (new Verifier())->verify($this->b, $plan, $reader->manifest(), fn (string $t) => $reader->rows($t));
        });
    }

    /** B's dump without Lifeboat's own tables and the never-copied ones, which a restore leaves alone. */
    private static function copied(array $dump): array
    {
        return array_filter($dump, fn (string $t) => !Policy::isOwnTable($t) && !in_array($t, Policy::NEVER_COPIED, true), ARRAY_FILTER_USE_KEY);
    }

    private function assertVerifyFailed(array $context, Closure $tamper): void
    {
        $before = RestoreFixture::dump($this->b);
        try {
            $this->restore($tamper);
            $this->fail('verify_failed expected');
        } catch (LifeboatException $e) {
            $this->assertSame('verify_failed', $e->code());
            $this->assertSame($context, $e->context());
        }
        $this->assertFalse($this->b->inTransaction());
        $this->assertSame($before, RestoreFixture::dump($this->b), 'a failed verify rolls everything back');
    }

    public function testReplaceMakesTargetEqualArchive(): void
    {
        $this->restore();

        $this->assertSame(self::copied(RestoreFixture::dump($this->a)), self::copied(RestoreFixture::dump($this->b)));
        $this->assertFalse($this->b->inTransaction());
        $this->assertSame(0, (int) $this->b->query('PRAGMA defer_foreign_keys')->fetchColumn());
        $this->b->exec("INSERT INTO tags (name, project_id, color_id) VALUES ('new', 1, '')");
        $this->assertSame(4, (int) $this->b->lastInsertId());
    }

    public function testRollbackOnFailureLeavesTargetUntouched(): void
    {
        // Kills: no transaction (or a commit per table); the failure swallowed; the FK pragma left on.
        $reader = $this->archive();
        $plan = $this->plan($reader->manifest());
        $before = RestoreFixture::dump($this->b);
        $third = $plan->tables[2];
        $seen = [];

        try {
            (new RowCopier($this->b))->replace($plan, function (string $t) use ($reader, $third, &$seen): Generator {
                $seen[] = $t;
                foreach ($reader->rows($t) as $row) {
                    yield $row;
                    if ($t === $third) {
                        // ArchiveReader's late verify_failed: raised after rows were already yielded.
                        throw new LifeboatException('verify_failed', ['table' => $t]);
                    }
                }
                if ($t === $third) {
                    throw new LifeboatException('verify_failed', ['table' => $t]);
                }
            }, fn () => $this->fail('never reached'));
            $this->fail('the copy should fail');
        } catch (LifeboatException $e) {
            $this->assertSame(['table' => $third], $e->context());
        }

        $this->assertSame(array_slice($plan->tables, 0, 3), $seen);
        $this->assertFalse($this->b->inTransaction());
        $this->assertSame($before, RestoreFixture::dump($this->b));
        $this->assertSame(0, (int) $this->b->query('PRAGMA defer_foreign_keys')->fetchColumn());
    }

    public function testDatabaseErrorRollsBack(): void
    {
        $before = RestoreFixture::dump($this->b);
        $reader = $this->archive();
        $plan = $this->plan($reader->manifest());
        $this->expectException(PDOException::class);
        try {
            (new RowCopier($this->b))->replace($plan, function (string $t) use ($reader): Generator {
                foreach ($reader->rows($t) as $row) {
                    // NOT NULL column set to null: the engine refuses the insert.
                    yield $t === 'tasks' ? ['title' => null] + $row : $row;
                }
            }, fn () => $this->fail('never reached'));
        } finally {
            $this->assertFalse($this->b->inTransaction());
            $this->assertSame($before, RestoreFixture::dump($this->b));
        }
    }

    public function testOwnTablesUntouched(): void
    {
        // Kills: Policy::isOwnTable ignored on restore (B's own rows deleted or replaced by A's).
        foreach ([[$this->a, 'from A'], [$this->b, 'from B']] as [$pdo, $value]) {
            $pdo->exec('CREATE TABLE lifeboat_log (id INTEGER PRIMARY KEY, message TEXT)');
            $pdo->prepare('INSERT INTO lifeboat_log (id, message) VALUES (1, ?)')->execute([$value]);
        }
        $this->b->exec("INSERT INTO lifeboat_log (id, message) VALUES (2, 'B second')");

        $reader = $this->archive();
        $this->assertNotNull($reader->manifest()->table('lifeboat_log'), 'a backup holds Lifeboat\'s own tables');
        $this->assertNotContains('lifeboat_log', $this->plan($reader->manifest())->tables);
        $this->restore();

        $this->assertSame([[1, 'from B'], [2, 'B second']], $this->b->query('SELECT id, message FROM lifeboat_log ORDER BY id')->fetchAll(PDO::FETCH_NUM));
        $this->assertSame(self::copied(RestoreFixture::dump($this->a)), self::copied(RestoreFixture::dump($this->b)));
    }

    public function testPlanExcludesNeverCopiedSkippedAndOwnTables(): void
    {
        $m = $this->manifest(['tasks', 'projects', 'sessions', 'lifeboat_lease', 'gone_plugin_table', 'tags']);
        try {
            $this->plan($m);
            $this->fail('table_unowned expected');
        } catch (LifeboatException $e) {
            $this->assertSame('table_unowned', $e->code());
            $this->assertSame(['table' => 'gone_plugin_table'], $e->context());
        }

        try {
            $this->plan($m, ['gone_plugin_table', 'tags']);
            $this->fail('a skipped table the target has is refused');
        } catch (LifeboatException $e) {
            $this->assertSame('table_unowned', $e->code());
            $this->assertSame(['table' => 'tags', 'side' => 'skip_exists'], $e->context());
        }

        $m = $this->manifest(['tasks', 'projects', 'sessions', 'lifeboat_lease', 'gone_plugin_table']);
        $plan = $this->plan($m, ['gone_plugin_table']);
        $this->assertSame(['projects', 'tasks'], $plan->tables, 'insert order: projects before tasks');
        $this->assertSame([], $plan->droppedColumns);
    }

    public function testDroppedColumnsAreListedAndNotCopied(): void
    {
        $m = $this->manifest(['tasks'], ['tasks' => ['id', 'title', 'legacy_flag', 'time_spent']], ['tasks' => ['time_spent' => 'double']]);
        $plan = $this->plan($m);

        $this->assertSame(['tasks' => ['legacy_flag']], $plan->droppedColumns);
        $this->assertSame(['id', 'title', 'time_spent'], $plan->columns['tasks']);
        $this->assertSame(['time_spent' => 'double'], $plan->floatPrecision['tasks']);
    }

    public function testWideTableBatchesStayUnderThePlaceholderLimit(): void
    {
        // 600 columns × 500 rows = 300000 placeholders, past SQLite's limit (32766 upstream, 250000 in Debian's
        // build): kills a fixed batch of 500.
        $cols = array_map(fn (int $i) => "c$i", range(1, 599));
        foreach ([$this->a, $this->b] as $pdo) {
            $pdo->exec('CREATE TABLE wide_probe (id INTEGER PRIMARY KEY, '.implode(', ', array_map(fn ($c) => "$c TEXT", $cols)).')');
        }
        $insert = $this->a->prepare('INSERT INTO wide_probe (id, '.implode(', ', $cols).') VALUES ('.implode(', ', array_fill(0, 600, '?')).')');
        $this->a->beginTransaction();
        for ($id = 1; $id <= 1203; $id++) {
            $insert->execute([$id, ...array_map(fn ($c) => "$c-$id", $cols)]);
        }
        $this->a->commit();

        $this->restore();

        $this->assertSame(1203, (int) $this->b->query('SELECT COUNT(*) FROM wide_probe')->fetchColumn());
        $this->assertSame('c599-1203', $this->b->query('SELECT c599 FROM wide_probe WHERE id = 1203')->fetchColumn());
    }

    public function testLargeRowsAreSentInSmallerStatements(): void
    {
        // 40 rows of 1 MiB: one statement of 500 rows would carry 40 MiB, past MySQL's default max_allowed_packet
        // (16 MiB) and most of PHP's 128 MB. Sent by size, no statement carries more than BATCH_BYTES plus a row.
        foreach ([$this->a, $this->b] as $pdo) {
            $pdo->exec('CREATE TABLE big_probe (id INTEGER PRIMARY KEY, body TEXT)');
        }
        $insert = $this->a->prepare('INSERT INTO big_probe (id, body) VALUES (?, ?)');
        for ($id = 1; $id <= 40; $id++) {
            $insert->execute([$id, str_repeat(chr(64 + $id), 1024 * 1024)]);
        }
        $sizes = [];
        $copier = new RowCopier(new class($this->b, $sizes) extends PDO {
            /** @param list<int> $sizes */
            public function __construct(private readonly PDO $inner, private array &$sizes)
            {
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_contains($query, 'big_probe') && str_starts_with($query, 'INSERT')) {
                    $this->sizes[] = substr_count($query, '(?, ?)');
                }

                return $this->inner->prepare($query, $options);
            }

            public function __call(string $name, array $args): mixed
            {
                return $this->inner->$name(...$args);
            }

            public function getAttribute(int $attribute): mixed
            {
                return $this->inner->getAttribute($attribute);
            }

            public function beginTransaction(): bool
            {
                return $this->inner->beginTransaction();
            }

            public function commit(): bool
            {
                return $this->inner->commit();
            }

            public function rollBack(): bool
            {
                return $this->inner->rollBack();
            }

            public function inTransaction(): bool
            {
                return $this->inner->inTransaction();
            }

            public function exec(string $statement): int|false
            {
                return $this->inner->exec($statement);
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                return $this->inner->query($query);
            }
        });
        $reader = $this->archive();
        $plan = $this->plan($reader->manifest());
        $copier->replace($plan, fn (string $t) => $reader->rows($t), function (): void {
        });

        $this->assertSame(40, array_sum($sizes));
        $this->assertSame(4, max($sizes));
        $this->assertSame(40, (int) $this->b->query('SELECT COUNT(*) FROM big_probe')->fetchColumn());
        $this->assertSame(str_repeat(chr(64 + 40), 1024 * 1024), $this->b->query('SELECT body FROM big_probe WHERE id = 40')->fetchColumn());
    }

    public function testVerifyNamesTheFirstChangedRow(): void
    {
        $this->assertVerifyFailed(['table' => 'tasks', 'id' => 2, 'row' => 2, 'check' => 'hash'],
            fn () => $this->b->exec("UPDATE tasks SET title = 'tampered' WHERE id IN (2, 3)"));
    }

    public function testVerifyCatchesAMissingRow(): void
    {
        $this->assertVerifyFailed(['table' => 'subtasks', 'id' => 1, 'row' => 1, 'check' => 'count'],
            fn () => $this->b->exec('DELETE FROM subtasks WHERE id = 1'));
    }

    public function testVerifyCatchesAnOrphan(): void
    {
        // Deferred foreign keys let the orphan exist until COMMIT; the verifier must catch it first.
        $this->assertVerifyFailed(['table' => 'tasks', 'id' => 3, 'row' => null, 'check' => 'orphan'],
            fn () => $this->b->exec('UPDATE tasks SET project_id = 999 WHERE id = 3'));
    }

    public function testVerifyWithoutRowsReportsNoId(): void
    {
        $reader = $this->archive();
        $plan = $this->plan($reader->manifest());
        try {
            (new RowCopier($this->b))->replace($plan, fn (string $t) => $reader->rows($t), function () use ($plan, $reader): void {
                $this->b->exec('DELETE FROM comments');
                (new Verifier())->verify($this->b, $plan, $reader->manifest());
            });
            $this->fail('verify_failed expected');
        } catch (LifeboatException $e) {
            $this->assertSame(['table' => 'comments', 'id' => null, 'row' => null, 'check' => 'count'], $e->context());
        }
    }

    public function testNoCopyableColumnsIsArchiveInvalid(): void
    {
        try {
            $this->plan($this->manifest(['tasks'], ['tasks' => ['legacy_only']]));
            $this->fail('archive_invalid expected');
        } catch (LifeboatException $e) {
            $this->assertSame('archive_invalid', $e->code());
            $this->assertSame(['table' => 'tasks', 'reason' => 'no_columns'], $e->context());
        }
    }

    /** password_reset's primary key is the reset token: it must never reach the exception context. */
    private function seedResetTokens(): void
    {
        foreach ([['tok-secret-a', 2], ['tok-secret-b', 3]] as [$token, $user]) {
            $this->a->prepare("INSERT INTO password_reset (token, user_id, date_expiration, date_creation, ip, user_agent, is_active) VALUES (?, ?, 0, 0, '', '', 1)")
                ->execute([$token, $user]);
        }
    }

    public function testTextKeyHashMismatchReportsRowOrdinalNotKey(): void
    {
        // Kills: the raw primary key (a reset token) as `id`.
        $this->seedResetTokens();
        $this->assertVerifyFailed(['table' => 'password_reset', 'id' => null, 'row' => 2, 'check' => 'hash'],
            fn () => $this->b->exec("UPDATE password_reset SET ip = 'x' WHERE token = 'tok-secret-b'"));
    }

    public function testTextKeyMissingRowReportsRowOrdinalNotKey(): void
    {
        $this->seedResetTokens();
        $this->assertVerifyFailed(['table' => 'password_reset', 'id' => null, 'row' => 1, 'check' => 'count'],
            fn () => $this->b->exec("DELETE FROM password_reset WHERE token = 'tok-secret-a'"));
    }

    public function testTextKeyOrphanReportsNoKey(): void
    {
        $this->seedResetTokens();
        $this->assertVerifyFailed(['table' => 'password_reset', 'id' => null, 'row' => null, 'check' => 'orphan'],
            fn () => $this->b->exec("UPDATE password_reset SET user_id = 999 WHERE token = 'tok-secret-a'"));
    }

    public function testTargetTableOutsideThePlanWithRowsIsRefused(): void
    {
        // Kills: deleting tasks cascading into a target-only plugin table (ruling R20).
        $this->b->exec('CREATE TABLE plugin_notes (id INTEGER PRIMARY KEY, task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE)');
        $this->b->exec('INSERT INTO plugin_notes (id, task_id) VALUES (1, 1)');
        $before = RestoreFixture::dump($this->b);
        try {
            $this->restore();
            $this->fail('table_unowned expected');
        } catch (LifeboatException $e) {
            $this->assertSame('table_unowned', $e->code());
            $this->assertSame(['table' => 'plugin_notes', 'side' => 'target'], $e->context());
        }
        $this->assertFalse($this->b->inTransaction());
        $this->assertSame($before, RestoreFixture::dump($this->b));
    }

    public function testTargetTableOutsideThePlanIsOrphanChecked(): void
    {
        $this->b->exec('CREATE TABLE plugin_notes (id INTEGER PRIMARY KEY, task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE)');
        $this->assertVerifyFailed(['table' => 'plugin_notes', 'id' => 7, 'row' => null, 'check' => 'orphan'],
            fn () => $this->b->exec('INSERT INTO plugin_notes (id, task_id) VALUES (7, 999)'));
    }

    public function testEmptyTargetTableOutsideThePlanIsFine(): void
    {
        $this->b->exec('CREATE TABLE plugin_notes (id INTEGER PRIMARY KEY, task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE)');
        $this->restore();
        $this->assertSame(self::copied(RestoreFixture::dump($this->a)), array_diff_key(self::copied(RestoreFixture::dump($this->b)), ['plugin_notes' => 1]));
    }

    public function testSessionsOutsideThePlanDoNotBlock(): void
    {
        // remember_me references users but restore wipes it anyway (step 7).
        $this->b->exec("INSERT INTO remember_me (user_id, ip, user_agent, token, sequence, expiration, date_creation) VALUES (2, '', '', 't', 's', 0, 0)");
        $this->restore();
        $this->assertSame(self::copied(RestoreFixture::dump($this->a)), self::copied(RestoreFixture::dump($this->b)));
    }

    public function testArchiveFromBeforeFloat32FormattingStillVerifies(): void
    {
        // Review I1: archives made before the fix wrote a single-precision value at %.7g, and their manifest hash is
        // over that text. 80074456 in a MySQL FLOAT was written 8.007446e+7; restored, the target holds the float32
        // of that text, which today writes 80074464, so the manifest hash can never match. The Verifier re-hashes
        // the archive's rows instead.
        $this->assertSame('8.007446e+7', sprintf('%.7g', 80074456.0));
        $this->assertSame('80074464', Normaliser::float('8.007446e+7', 'single'));
        $rows = [['currency' => 'XTS', 'rate' => '8.007446e+7']];
        $old = hash('sha256', Normaliser::line($rows[0])."\n");
        $m = new Manifest(str_repeat('a', 32), 0, '1.2.47', 'mysql', [], [
            ['name' => 'currencies', 'rows' => 1, 'sha256' => $old, 'columns' => ['currency', 'rate'], 'float_precision' => ['rate' => 'single']],
        ], [], false);
        $plan = $this->plan($m);
        $this->assertSame(['rate' => 'single'], $plan->floatPrecision['currencies']);
        $rowsFor = fn (string $t) => $rows;

        (new RowCopier($this->b))->replace($plan, $rowsFor, fn () => (new Verifier())->verify($this->b, $plan, $m, $rowsFor));

        $this->assertSame(80074460.0, (float) $this->b->query('SELECT rate FROM currencies')->fetchColumn());
    }

    /**
     * A manifest naming $tables, with B's own columns unless $columns says otherwise. Hashes are placeholders:
     * the plan never reads them.
     */
    private function manifest(array $tables, array $columns = [], array $precision = []): Manifest
    {
        $introspector = new Introspector($this->b);
        $list = [];
        foreach ($tables as $t) {
            $cols = $columns[$t] ?? (in_array($t, $introspector->tables(), true) ? array_keys($introspector->table($t)->columns) : ['id']);
            $list[] = ['name' => $t, 'rows' => 0, 'sha256' => str_repeat('0', 64), 'columns' => $cols, 'float_precision' => $precision[$t] ?? []];
        }

        return new Manifest(str_repeat('a', 32), 0, '1.2.47', 'sqlite', [], $list, [], false);
    }
}
