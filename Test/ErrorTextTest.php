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
}
