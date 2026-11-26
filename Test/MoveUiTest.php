<?php
require_once __DIR__.'/support/LifeboatControllerCase.php';

use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Model\RunLock;

/**
 * Settings → Lifeboat → Move database (spec: Flows → Move, UI; Decisions 2 and 5; rulings R42, R43, R45, R46): the
 * target form, the identity to confirm, and the run, whose unlock code reaches the browser before the copy, as the
 * restore's does. On the host the target is a SQLite file in DATA_DIR; MoveEngineTest covers the servers.
 */
class MoveUiTest extends LifeboatControllerCase
{
    private const CODE = '/<code class="lifeboat-code"[^>]*>([0-9A-Z]{20})<\/code>/';
    private const TARGET = ['driver' => 'sqlite', 'filename' => 'moved.sqlite'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['lifeboatEnv']->data = $this->base;
        $this->container['lifeboatEnv']->pluginList = [];
        $this->assertSame(1, $this->container['projectModel']->create(['name' => 'Move me']));
        $this->assertSame(1, $this->container['taskCreationModel']->create(['title' => 'moved title', 'project_id' => 1]));
    }

    private function identity(): string
    {
        return 'sqlite:'.realpath($this->base).'/moved.sqlite';
    }

    private function check(array $target): array
    {
        return $this->ui('moveCheck', [], $target + ['csrf_token' => $this->csrf()]);
    }

    private function runMove(array $post): array
    {
        return $this->ui('moveRun', [], $post + ['csrf_token' => $this->csrf()]);
    }

    private function targetTitle(): string|false
    {
        $pdo = new PDO('sqlite:'.$this->base.'/moved.sqlite');

        return $pdo->query('SELECT title FROM tasks WHERE id = 1')->fetchColumn();
    }

    public function testMovePageShowsTheForm(): void
    {
        [$status, , $out] = $this->ui('move');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('action=moveCheck', $out);
        foreach (['driver', 'hostname', 'port', 'database', 'username', 'password', 'filename'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $out, $field);
        }
        $this->assertStringNotContainsString('ssl_', $out, 'no file path is taken from the web');
        $this->assertStringContainsString('<li class="active">', $out);
    }

    public function testCheckShowsTheIdentityToConfirm(): void
    {
        [$status, , $out] = $this->check(self::TARGET);

        $this->assertSame(200, $status);
        $this->assertStringContainsString($this->identity(), $out);
        $this->assertStringContainsString('action=moveRun', $out);
        $this->assertStringContainsString('name="identity" value="'.$this->identity().'"', $out);
        $this->assertStringContainsString('name="secret"', $out);
        $this->assertMatchesRegularExpression('/name="lease" value="1" checked/', $out, 'the lease is on by default');
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite', 'check creates nothing');
        $this->assertSame([], $this->logRows());
    }

    public function testCheckNeverEchoesThePassword(): void
    {
        // The host has no pdo_mysql: target_unreachable, worded, and the form comes back without the password.
        [, , $out] = $this->check(['driver' => 'mysql', 'hostname' => 'db.example.test', 'port' => '3306', 'database' => 'kanboard', 'username' => 'kb', 'password' => 'Pa55-never-echoed']);

        $this->assertStringContainsString('could not connect', $out);
        $this->assertStringNotContainsString('Pa55-never-echoed', $out);
        $this->assertStringNotContainsString('could not find driver', $out, 'no PDO message');
    }

    public function testInvalidSettingsAreWorded(): void
    {
        foreach ([['filename' => '../moved.sqlite'] + self::TARGET, ['driver' => 'mssql'], ['driver' => 'mysql', 'hostname' => 'h sslmode=disable', 'database' => 'x']] as $target) {
            [, , $out] = $this->check($target);
            $this->assertStringContainsString('lifeboat-error', $out);
            $this->assertStringContainsString('connection settings', $out, json_encode($target));
            $this->assertStringNotContainsString('action=moveRun', $out);
        }
    }

    public function testRunShowsTheUnlockCodeAndTheConfigLinesBeforeTheCopy(): void
    {
        LifeboatTestController::$onFinish = fn () => [
            'held' => $this->container['lifeboatLease']->held(),
            'size' => filesize($this->base.'/moved.sqlite'),
            'body' => $this->container['response']->body(),
        ];

        [, $response, $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'lease' => '1', 'secret' => self::PASSWORD]);

        $this->assertCount(1, LifeboatTestController::$finished, 'the response was finished once, early');
        $early = LifeboatTestController::$finished[0];
        $this->assertTrue($early['held']);
        $this->assertSame(0, $early['size'], 'nothing copied yet');
        $this->assertMatchesRegularExpression(self::CODE, $early['body']);
        preg_match(self::CODE, $early['body'], $m);
        $code = $m[1];
        $this->assertSame(1, $response->sends);
        $this->assertStringContainsString('data-op="move"', $out);
        $this->assertStringContainsString('DB_FILENAME', $out, 'the config lines, shown once the move is done');
        $this->assertStringContainsString(realpath($this->base).'/moved.sqlite', $out);

        $this->assertSame('moved title', $this->targetTitle());
        $this->assertFalse($this->container['lifeboatLease']->held());
        $this->assertSame('done', $this->container['lifeboatProgress']->read('move')['state']);
        foreach ($this->filesUnderRoot() as $file) {
            $this->assertStringNotContainsString($code, (string) file_get_contents($file));
        }
        $this->assertStringNotContainsString($code, json_encode($this->logRows()).json_encode($this->log->lines).json_encode($_SESSION));
    }

    public function testRunWithoutTheLease(): void
    {
        LifeboatTestController::$onFinish = fn () => $this->container['lifeboatProgress']->read('move')['current'] ?? null;

        [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'secret' => self::PASSWORD]);

        $this->assertSame(['snapshot'], LifeboatTestController::$finished, 'sent once the target checked out');
        $this->assertDoesNotMatchRegularExpression(self::CODE, $out);
        $this->assertStringContainsString('data-op="move"', $out);
        $this->assertSame('moved title', $this->targetTitle());
        $progress = $this->container['lifeboatProgress']->read('move');
        $this->assertSame(['done', ['target', 'snapshot', 'build', 'preflight', 'copy']], [$progress['state'], $progress['steps']]);
        $this->assertNotContains('lease', array_column($this->logRows(), 'action'));
    }

    public function testErrorRaisedMidRunShowsOnlyItsWording(): void
    {
        // A plugin migration that throws (its own name: a process loads one version of a plugin's schema) part-way through the build: its message must go nowhere.
        mkdir($this->base.'/plugins/Gadget/Schema', 0700, true);
        file_put_contents($this->base.'/plugins/Gadget/Schema/Sqlite.php', "<?php\nnamespace Kanboard\\Plugin\\Gadget\\Schema;\n\nuse PDO;\n\nconst VERSION = 1;\n\nfunction version_1(PDO \$pdo)\n{\n    throw new \\RuntimeException('migration failed at /srv/secret-path');\n}\n");
        $this->container['lifeboatEnv']->pluginsPath = $this->base.'/plugins';
        $this->container['lifeboatEnv']->pluginList = [['name' => 'Gadget', 'version' => '1.0.0', 'has_tables' => true]];

        [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'lease' => '1', 'secret' => self::PASSWORD]);

        $this->assertMatchesRegularExpression(self::CODE, $out);
        $progress = $this->container['lifeboatProgress']->read('move');
        $this->assertSame(['failed', 'build', ['target' => 'left_as_is']], [$progress['state'], $progress['current'], $progress['detail']]);
        $this->assertStringContainsString('error code: error', $progress['message']);
        $all = json_encode($progress).json_encode($this->logRows()).json_encode($this->log->lines);
        $this->assertStringNotContainsString('migration failed', $all);
        $this->assertStringNotContainsString('secret-path', $all);
        $this->assertStringContainsString('data-msg-target-left_as_is', $out, 'the page words the target state');
        $this->assertFalse($this->container['lifeboatLease']->held());
    }

    public function testRefusedBeforeTheLeaseIsWorded(): void
    {
        // The identity confirmed is not where the settings lead (target_is_source {reason: identity_changed}).
        [, , $out] = $this->runMove(self::TARGET + ['identity' => 'sqlite:/elsewhere/moved.sqlite', 'lease' => '1', 'secret' => self::PASSWORD]);

        $this->assertSame([], LifeboatTestController::$finished);
        $this->assertStringContainsString('not the one you confirmed', $out);
        $this->assertStringContainsString('target database was not changed', $out);
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
        $this->assertFalse($this->container['lifeboatLease']->held());
    }

    public function testLeaseHeldElsewhereIsReported(): void
    {
        $this->container['lifeboatLease']->acquire('restore', 1);
        Lease::disown();
        try {
            [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'lease' => '1', 'secret' => self::PASSWORD]);
        } finally {
            $this->container['lifeboatLease']->release();
        }

        $this->assertSame([], LifeboatTestController::$finished);
        $this->assertStringContainsString('Another backup, restore or move is running', $out);
        $this->assertStringContainsString('created and is still empty', $out, 'the target state is shown');
    }

    /** Ruling R46 / R28: without a way to finish the response early, the web move is refused up front. */
    public function testRunRefusedWhenTheResponseCannotFinishEarly(): void
    {
        LifeboatTestController::$canFinishEarly = false;

        [, , $out] = $this->check(self::TARGET);
        $this->assertStringContainsString('./cli lifeboat:migrate', $out);
        $this->assertStringNotContainsString('action=moveRun', $out);

        [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'lease' => '1', 'secret' => self::PASSWORD]);
        $this->assertStringContainsString('./cli lifeboat:migrate', $out);
        $this->assertSame([], LifeboatTestController::$finished);
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
        $this->assertSame([], $this->logRows(), 'no re-auth spent, no move');
        $this->assertNull($this->container['lifeboatProgress']->read('move'));
    }

    /** A run that cannot take the run lock never writes the progress of the run that holds it (R29). */
    public function testConcurrentRunIsRefused(): void
    {
        $lock = RunLock::acquire($this->container['lifeboatPaths']->runLock(), 'backup');
        try {
            [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'lease' => '1', 'secret' => self::PASSWORD]);
        } finally {
            RunLock::release($lock);
        }
        $this->assertStringContainsString('lifeboat-error', $out);
        $this->assertNull($this->container['lifeboatProgress']->read('move'));
        $this->assertSame([], LifeboatTestController::$finished);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWebMoveSwitchOff(): void
    {
        // Ruling R46 / Decision 2: LIFEBOAT_WEB_RESTORE=false makes the move CLI-only too.
        define('LIFEBOAT_WEB_RESTORE', false);
        [, , $out] = $this->ui('move');
        $this->assertStringNotContainsString('name="driver"', $out);
        $this->assertStringContainsString('./cli lifeboat:migrate', $out);
        foreach (['moveCheck', 'moveRun'] as $action) {
            [, , $out] = $this->ui($action, [], self::TARGET + ['csrf_token' => $this->csrf(), 'identity' => $this->identity(), 'lease' => '1', 'secret' => self::PASSWORD]);
            $this->assertStringContainsString('./cli lifeboat:migrate', $out, $action);
            $this->assertStringNotContainsString($this->identity(), $out, $action);
        }
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
        $this->assertSame([], $this->logRows());
    }

    /** A MoveService whose run refuses in the pre-flight as the real one does: a length_exceeded finding after the build. */
    private function refusingMove(): void
    {
        unset($this->container['lifeboatMove']);
        $this->container['lifeboatMove'] = new class ($this->container) extends \Kanboard\Plugin\Lifeboat\Model\MoveService {
            public function run(array $targetSettings, string $confirmedIdentity, bool $lease, ?int $userId, ?callable $onLeaseCode = null, ?callable $onPhase = null, ?callable $onFailure = null): \Kanboard\Plugin\Lifeboat\Model\MoveReport
            {
                foreach (['target', 'lease'] as $phase) {
                    $onPhase($phase);
                }
                $onLeaseCode('ABCDEFGHJKMNPQRSTVWX');
                foreach (['drain', 'snapshot', 'build', 'preflight'] as $phase) {
                    $onPhase($phase);
                }
                $onFailure(['code' => 'length_exceeded', 'phase' => 'preflight', 'target_state' => 'left_as_is']);

                throw new \Kanboard\Plugin\Lifeboat\Core\LifeboatException('length_exceeded', ['findings' => [
                    ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'title', 'id' => 7],
                ], 'truncated' => false]);
            }
        };
    }

    private static function assertMoveWording(string $text): void
    {
        foreach (['archive', 'restore', 'Tick', 'pre-flight lists'] as $word) {
            self::assertStringNotContainsStringIgnoringCase($word, $text, $word);
        }
    }

    public function testPreflightRefusalListsItsRowsInMoveWording(): void
    {
        // Ruling R50 / Decision 13: the move names table, column and id, worded for a move.
        $this->refusingMove();

        [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'lease' => '1', 'secret' => self::PASSWORD]);

        $this->assertMatchesRegularExpression(self::CODE, $out, 'the page went out with the code');
        $progress = $this->container['lifeboatProgress']->read('move');
        $this->assertSame(['failed', ['target' => 'left_as_is'], ['tasks.title, row id 7']], [$progress['state'], $progress['detail'], $progress['lines']]);
        $this->assertSame(\Kanboard\Plugin\Lifeboat\Model\ErrorText::code('length_exceeded', ['op' => 'move']), $progress['message']);
        self::assertMoveWording($progress['message']);
    }

    public function testInvalidUtf8InTheSourceIsNamedNeverShown(): void
    {
        // A real refusal: the snapshot finds a text value that is not UTF-8 (tasks row 1).
        $this->container['db']->getConnection()->prepare('UPDATE tasks SET title = ? WHERE id = 1')->execute(["lb-secret-value\xff"]);

        [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'lease' => '1', 'secret' => self::PASSWORD]);

        $progress = $this->container['lifeboatProgress']->read('move');
        $rows = $this->logRows();
        $this->assertSame(['failed', 'invalid_utf8'], [$progress['state'], json_decode((string) end($rows)['detail'], true)['code']]);
        $this->assertSame(['tasks.title, row id 1'], $progress['lines']);
        $this->assertSame(\Kanboard\Plugin\Lifeboat\Model\ErrorText::code('invalid_utf8', ['op' => 'move']), $progress['message']);
        self::assertMoveWording($progress['message']);
        $all = $out.json_encode($progress).json_encode($this->logRows()).json_encode($this->log->lines);
        $this->assertStringNotContainsString('lb-secret-value', $all, 'the value never appears');
    }

    public function testRefusalBeforeThePageListsItsDetailOnTheMovePage(): void
    {
        // table_unowned comes before the lease, so the move page itself shows it, worded for a move.
        mkdir($this->base.'/plugins/Doohickey/Schema', 0700, true);
        file_put_contents($this->base.'/plugins/Doohickey/Schema/Mysql.php', "<?php\nnamespace Kanboard\\Plugin\\Doohickey\\Schema;\nconst VERSION = 1;\n");
        $this->container['lifeboatEnv']->pluginsPath = $this->base.'/plugins';
        $this->container['lifeboatEnv']->pluginList = [['name' => 'Doohickey', 'version' => '1.0.0', 'has_tables' => true]];

        [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'lease' => '1', 'secret' => self::PASSWORD]);

        $this->assertSame([], LifeboatTestController::$finished);
        $this->assertStringContainsString($this->container['helper']->text->e(\Kanboard\Plugin\Lifeboat\Model\ErrorText::code('table_unowned', ['op' => 'move', 'plugin' => 'Doohickey', 'engine' => 'sqlite'])), $out);
        $this->assertStringContainsString('<li>Doohickey has no schema for sqlite</li>', $out);
        self::assertMoveWording(strip_tags(substr($out, (int) strpos($out, 'lifeboat-error'), 2000)));
    }

    public function testDoneOfARealMoveListsItsDroppedColumns(): void
    {
        // Final review M1: a column the target lacks (here one only the source has) reaches the done page's list.
        $this->container['db']->getConnection()->exec('ALTER TABLE tasks ADD COLUMN lb_legacy_note TEXT');

        $this->runMove(self::TARGET + ['identity' => $this->identity(), 'secret' => self::PASSWORD]);

        $progress = $this->container['lifeboatProgress']->read('move');
        $this->assertSame(['done', ['tasks: lb_legacy_note']], [$progress['state'], $progress['dropped'] ?? null]);
    }

    public function testDoneShowsHowLongItTookAndTheSinglePrecisionColumns(): void
    {
        // Task 19 review M2: spec Flows → Move step 3 (how long it took) and Decision 13 (the columns affected).
        unset($this->container['lifeboatMove']);
        $this->container['lifeboatMove'] = new class ($this->container) extends \Kanboard\Plugin\Lifeboat\Model\MoveService {
            public function run(array $targetSettings, string $confirmedIdentity, bool $lease, ?int $userId, ?callable $onLeaseCode = null, ?callable $onPhase = null, ?callable $onFailure = null): \Kanboard\Plugin\Lifeboat\Model\MoveReport
            {
                $onPhase('target');
                $onPhase('snapshot');
                $preflight = new \Kanboard\Plugin\Lifeboat\Model\PreflightReport([], [], [], [], [], false, ['users' => ['is_admin', 'is_project_admin']], [], ['tasks' => ['time_estimated', 'time_spent']]);

                return new \Kanboard\Plugin\Lifeboat\Model\MoveReport('sqlite', 'mysql', ['tasks'], 12.6, $this->configLines($targetSettings), [], $lease, $preflight);
            }
        };

        [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'secret' => self::PASSWORD]);

        $progress = $this->container['lifeboatProgress']->read('move');
        $this->assertSame(['done', 13, ['tasks: time_estimated, time_spent']], [$progress['state'], $progress['seconds'] ?? null, $progress['lines'] ?? null]);
        $this->assertStringContainsString('lifeboat-elapsed', $out, 'the page has a place for the time');
        $this->assertStringContainsString('lifeboat-single-columns', $out, 'and for the columns');
        // Final review M1 / ruling R35: the columns the target has no place for, in a list of their own.
        $this->assertSame(['users: is_admin, is_project_admin'], $progress['dropped'] ?? null);
        $this->assertMatchesRegularExpression('/<div class="lifeboat-dropped-columns" hidden>\s*<p>Columns not copied \(the target has no such column\):<\/p>\s*<ul><\/ul>/', $out);
    }

    public function testStuckLeaseAfterAFailedMoveIsShown(): void
    {
        // Task 19 review M1: the site stays in maintenance; the page says so and how to clear it.
        $this->container['db']->getConnection()->prepare('UPDATE tasks SET title = ? WHERE id = 1')->execute(["not utf-8 \xff"]);
        $real = $this->container['lifeboatLease'];
        unset($this->container['lifeboatLease']);
        $this->container['lifeboatLease'] = new class ($this->container) extends Lease {
            public function release(): void
            {
                throw new \RuntimeException('cannot remove the lease file');
            }
        };
        try {
            [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'lease' => '1', 'secret' => self::PASSWORD]);
        } finally {
            $real->release();
        }

        $progress = $this->container['lifeboatProgress']->read('move');
        $this->assertSame(['failed', ['target' => 'created_empty', 'lease' => 'held']], [$progress['state'], $progress['detail']]);
        $this->assertStringContainsString('data-msg-lease-held', $out);
    }

    public function testMovePageSaysWhenItLosesContact(): void
    {
        // Task 19 review M3: a dropped status poll is not silent on a move.
        [, , $out] = $this->runMove(self::TARGET + ['identity' => $this->identity(), 'secret' => self::PASSWORD]);

        $this->assertMatchesRegularExpression('/<p class="lifeboat-on-gone" hidden>[^<]*lost contact[^<]*move[^<]*<\/p>/', $out);
        $this->assertStringNotContainsString('a restore ends every session', $out);
    }
}
