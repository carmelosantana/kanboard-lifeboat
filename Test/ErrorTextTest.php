<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\ErrorText;

/** Pages show wording for the frozen codes, never the code, the context or an exception's own message. */
class ErrorTextTest extends LifeboatTestCase
{
    public function testEveryCodeHasItsOwnWording(): void
    {
        $seen = [];
        foreach (LifeboatException::CODES as $code) {
            $text = ErrorText::of(new LifeboatException($code, ['table' => 'secret_table', 'path' => '/srv/x']));
            $this->assertNotSame(ErrorText::code('no_such_code'), $text, $code);
            $this->assertStringNotContainsString($code, $text);
            $this->assertStringNotContainsString('secret_table', $text);
            $this->assertStringNotContainsString('/srv/x', $text);
            $this->assertStringNotContainsString('&#039;', $text, 'plain text, not HTML');
            $this->assertStringNotContainsString('&amp;', $text);
            $seen[$text] = $code;
        }
        $this->assertCount(count(LifeboatException::CODES), $seen, 'one distinct message per code');
    }

    public function testReauthHasOneMessagePlusTheThrottleHint(): void
    {
        $plain = ErrorText::code('reauth_required');
        foreach (['wrong', 'inactive', 'unknown_user', 'no_method', null] as $reason) {
            $this->assertSame($plain, ErrorText::code('reauth_required', $reason === null ? [] : ['reason' => $reason]), (string) $reason);
        }
        $throttled = ErrorText::code('reauth_required', ['reason' => 'throttled']);
        $this->assertNotSame($plain, $throttled);
        $this->assertStringContainsString('15 minutes', $throttled);
    }

    public function testVersionMismatchNoLongerNamesTheEngine(): void
    {
        // Task 17 lifted the engine refusal: version_mismatch is about the Kanboard version only (review M2).
        $text = ErrorText::code('version_mismatch');
        $this->assertStringContainsString('Kanboard version', $text);
        $this->assertStringNotContainsString('engine', $text);
    }

    public function testMoveTargetWordingFollowsTheReason(): void
    {
        $this->assertStringContainsString('not the one you confirmed', ErrorText::code('target_is_source', ['reason' => 'identity_changed']));
        $this->assertStringContainsString('using now', ErrorText::code('target_is_source'));
        $this->assertStringContainsString('file', ErrorText::code('target_not_empty', ['reason' => 'file']));
        $this->assertStringContainsString('empty database', ErrorText::code('target_not_empty'));
        // Ruling R43: no driver message, whatever the exception carried.
        $this->assertStringContainsString('could not connect', ErrorText::code('target_unreachable', ['engine' => 'postgres']));
    }

    public function testDiskSpaceSaysWhere(): void
    {
        $this->assertStringContainsString('tmp', ErrorText::code('disk_space', ['where' => 'tmp']));
        $this->assertStringContainsString('archives', ErrorText::code('disk_space', ['where' => 'archives']));
        $this->assertStringContainsString('archives', ErrorText::code('disk_space', ['where' => 'out']));
        // Task 19 review M5: a move's new SQLite file in data/ gets its own wording.
        $data = ErrorText::code('disk_space', ['where' => 'data']);
        $this->assertStringContainsString('data/', $data);
        $this->assertStringContainsString('SQLite', $data);
        $this->assertNotSame(ErrorText::code('disk_space'), $data);
    }

    /** Ruling R36: data/lifeboat/ (or its tmp/) cannot be created or written: worded, naming the directory. */
    public function testSetupIoNamesTheLifeboatDirectory(): void
    {
        foreach (['lifeboat', 'tmp'] as $where) {
            $text = ErrorText::of(new LifeboatException('archive_invalid', ['reason' => 'io', 'where' => $where]));
            $this->assertStringContainsString('data/lifeboat/', $text, $where);
            $this->assertStringNotContainsString('damaged', $text, $where);
        }
        $this->assertStringContainsString('data/lifeboat/', ErrorText::code('archive_invalid', ['reason' => 'io']));
        $this->assertStringContainsString('damaged', ErrorText::code('archive_invalid'));
    }

    /** Ruling R36: 0.1.0 has no log viewer, so the fallback wording carries the code the log row has. */
    public function testFallbackShowsTheLoggedCode(): void
    {
        $this->assertStringContainsString('(error code: database)', ErrorText::of(new \PDOException('x')));
        $this->assertStringContainsString('(error code: error)', ErrorText::of(new \RuntimeException('x')));
        $this->assertStringContainsString('(error code: no_such_code)', ErrorText::code('no_such_code'));
        foreach ([ErrorText::of(new \PDOException('x')), ErrorText::of(new \RuntimeException('x')), ErrorText::code('no_such_code')] as $text) {
            $this->assertStringNotContainsString('Lifeboat log', $text);
        }
    }

    public function testOtherExceptionsShowNoMessage(): void
    {
        $pdo = new \PDOException("SQLSTATE[23000]: duplicate 'alice@example.com'");
        $this->assertStringNotContainsString('alice', ErrorText::of($pdo));
        $this->assertStringNotContainsString('boom', ErrorText::of(new \RuntimeException('boom /srv/data')));
    }

    /** Ruling R50: every code a move can raise is worded for a move: no archive to read, no restore, nothing to tick. */
    public function testMoveWordingNeverSpeaksOfAnArchiveOrARestore(): void
    {
        foreach (['length_exceeded', 'nul_in_text', 'invalid_utf8', 'duplicate_casefold', 'table_unowned', 'verify_failed', 'fk_cycle',
            'requests_running', 'disk_space', 'target_is_source', 'target_not_empty', 'target_unreachable', 'web_restore_disabled'] as $code) {
            $text = ErrorText::code($code, ['op' => 'move']);
            foreach (['archive', 'restore', 'Tick', 'pre-flight lists'] as $word) {
                $this->assertStringNotContainsStringIgnoringCase($word, $text, "$code: $word");
            }
        }
        $this->assertStringContainsString('move', ErrorText::code('requests_running', ['op' => 'move']));
        // lease_held names the other operation, whichever it is (a restore among them): the same for both.
        $this->assertStringContainsString('move', ErrorText::code('lease_held', ['op' => 'move']));
        $this->assertStringContainsString('archive', ErrorText::code('length_exceeded'), 'the restore keeps its wording');
        $this->assertSame(ErrorText::code('nul_in_text', ['op' => 'move']), ErrorText::of(new LifeboatException('nul_in_text', ['findings' => []]), 'move'));
    }

    /** Ruling R50: a refusal's rows, from allow-listed context fields only, never a value or any other key. */
    public function testDetailsNameTheRowsAndNothingElse(): void
    {
        $e = new LifeboatException('length_exceeded', ['findings' => [
            ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'title', 'id' => 7, 'value' => 'SECRET-VALUE'],
            ['code' => 'length_exceeded', 'table' => 'password_reset', 'column' => 'token', 'id' => null],
            ['code' => 'length_exceeded', 'table' => 'users', 'column' => 'name', 'id' => 3, 'reason' => 'trailing_space'],
            ['code' => 'length_exceeded', 'table' => "x'; DROP", 'column' => 'c', 'id' => 1],
        ], 'truncated' => true, 'value' => 'SECRET-VALUE']);
        $lines = ErrorText::details($e);

        $this->assertSame('tasks.title, row id 7', $lines[0]);
        $this->assertStringContainsString('password_reset.token', $lines[1]);
        $this->assertStringContainsString('users.name, row id 3', $lines[2]);
        $this->assertStringContainsString('spaces', $lines[2]);
        $this->assertCount(4, $lines, 'three rows (the malformed name dropped) and the truncation note');
        $this->assertStringNotContainsString('SECRET', implode("\n", $lines));
        $this->assertStringNotContainsString('DROP', implode("\n", $lines));

        $this->assertSame(['tasks, row 2 in read order'], ErrorText::details(new LifeboatException('invalid_utf8', ['table' => 'tasks', 'row' => 2])));
        $this->assertSame(['tasks (email, username), row 4 in read order'], ErrorText::details(new LifeboatException('duplicate_casefold', ['table' => 'tasks', 'columns' => ['email', 'username'], 'row' => 4])));
        // Task 19 re-review: no column name passes the identifier check: no empty "()".
        $this->assertSame(['tasks, row 4 in read order'], ErrorText::details(new LifeboatException('duplicate_casefold', ['table' => 'tasks', 'columns' => ["e'mail", ''], 'row' => 4])));
        $this->assertSame(['Gizmo has no schema for postgres'], ErrorText::details(new LifeboatException('table_unowned', ['plugin' => 'Gizmo', 'engine' => 'postgres'])));
        $this->assertSame(['tasks, row id 5'], ErrorText::details(new LifeboatException('verify_failed', ['table' => 'tasks', 'id' => 5, 'row' => null, 'check' => 'orphan'])));
        $this->assertSame([], ErrorText::details(new LifeboatException('target_unreachable', ['engine' => 'mysql'])));
        $this->assertSame([], ErrorText::details(new \RuntimeException('tasks.title')));
    }

    /** Final review I3 / ruling R52: text in a number column reads as its reason, never the value. */
    public function testDetailsNameTheNumberReasons(): void
    {
        $e = new LifeboatException('length_exceeded', ['findings' => [
            ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'position', 'id' => 3, 'reason' => 'not_integer'],
            ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'time_spent', 'id' => 4, 'reason' => 'not_number'],
            ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'title', 'id' => 5, 'reason' => 'SECRET-REASON'],
        ], 'truncated' => false]);
        $lines = ErrorText::details($e);

        $this->assertSame('tasks.position, row id 3 (not a whole number this column holds)', $lines[0]);
        $this->assertSame('tasks.time_spent, row id 4 (not a number, which this column needs)', $lines[1]);
        $this->assertSame('tasks.title, row id 5', $lines[2], 'a reason off the allow-list is dropped');
        $this->assertStringNotContainsString('longer than', ErrorText::code('length_exceeded', ['op' => 'move']), 'the wording covers a value that is not a number');
        $this->assertStringNotContainsString('longer than', ErrorText::code('length_exceeded'));
    }

    /** Final review I1 / ruling R51: a source table no installed plugin owns, named, in the move's own wording. */
    public function testUnownedSourceTableIsNamedAndWordedForTheMove(): void
    {
        $text = ErrorText::code('table_unowned', ['op' => 'move', 'tables' => ['bigboard_stale']]);
        $this->assertStringContainsString('Drop the leftover table', $text);
        $this->assertStringContainsString('reinstall', $text);
        $this->assertStringNotContainsString('has no schema for the target engine', $text);
        $this->assertSame($text, ErrorText::code('table_unowned', ['op' => 'move', 'table' => 'bigboard_stale']), 'the after-build refusal reads the same');
        $this->assertStringContainsString('no schema for the target engine', ErrorText::code('table_unowned', ['op' => 'move', 'plugin' => 'Gizmo', 'engine' => 'mysql']));

        $this->assertSame(['bigboard_stale', 'zz_old'], ErrorText::details(new LifeboatException('table_unowned', ['table' => 'bigboard_stale', 'tables' => ['bigboard_stale', "x'; DROP", 'zz_old']])));
        $this->assertSame(['bigboard_stale'], ErrorText::details(new LifeboatException('table_unowned', ['table' => 'bigboard_stale'])));
        $this->assertSame(['bigboard_stale'], ErrorText::details(new LifeboatException('table_unowned', ['table' => 'bigboard_stale', 'side' => 'skip_exists'])));
    }

    /** Final review M2: a schema file the builder will not load reads as that, for the move, naming the plugin. */
    public function testSchemaBuilderRefusalsReadAsSuchForTheMove(): void
    {
        foreach (['unexpected statement', 'plugin require', 'cache copy is a link'] as $reason) {
            $text = ErrorText::code('archive_invalid', ['op' => 'move', 'reason' => $reason]);
            $this->assertStringContainsString('schema file', $text, $reason);
            $this->assertStringNotContainsStringIgnoringCase('archive', $text, $reason);
        }
        $changed = ErrorText::code('archive_invalid', ['op' => 'move', 'reason' => 'cache copy changed']);
        $this->assertStringContainsString('data/lifeboat/schema-cache/', $changed);
        $this->assertStringNotContainsStringIgnoringCase('archive', $changed);
        $this->assertStringNotContainsStringIgnoringCase('archive', ErrorText::code('archive_invalid', ['op' => 'move', 'reason' => 'pdo_errmode']));
        // A move's I/O failure keeps its data/lifeboat/ wording; the restore keeps "damaged".
        $this->assertStringContainsString('data/lifeboat/', ErrorText::code('archive_invalid', ['op' => 'move', 'reason' => 'io', 'where' => 'lifeboat']));
        $this->assertStringContainsString('damaged', ErrorText::code('archive_invalid', ['reason' => 'unexpected statement']));

        $this->assertSame(['Agents'], ErrorText::details(new LifeboatException('archive_invalid', ['reason' => 'plugin require', 'plugin' => 'Agents'])));
        $this->assertSame([], ErrorText::details(new LifeboatException('archive_invalid', ['reason' => 'unexpected statement', 'plugin' => '../x'])));
    }

    public function testABackupThatMeetsInvalidUtf8NamesTheRowInsteadOfAnArchiveAndAPreflight(): void
    {
        $text = ErrorText::of(new LifeboatException('invalid_utf8', ['table' => 'tasks', 'row' => 2]), 'backup');
        $this->assertStringContainsString('current database', $text);
        $this->assertStringContainsString('table tasks, row 2', $text);
        $this->assertStringNotContainsString('pre-flight', $text);
        $this->assertStringNotContainsString('archive', $text);

        $unnamed = ErrorText::of(new LifeboatException('invalid_utf8', ['table' => 'bad name', 'row' => 2]), 'backup');
        $this->assertStringNotContainsString('bad name', $unnamed);
        $this->assertStringContainsString('No backup was made.', $unnamed);

        // Every other backup refusal keeps its shared wording.
        $this->assertSame(ErrorText::code('lease_held'), ErrorText::of(new LifeboatException('lease_held'), 'backup'));
    }
}
