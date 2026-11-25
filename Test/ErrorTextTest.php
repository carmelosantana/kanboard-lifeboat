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

    public function testDiskSpaceSaysWhere(): void
    {
        $this->assertStringContainsString('tmp', ErrorText::code('disk_space', ['where' => 'tmp']));
        $this->assertStringContainsString('archives', ErrorText::code('disk_space', ['where' => 'archives']));
        $this->assertStringContainsString('archives', ErrorText::code('disk_space', ['where' => 'out']));
    }

    public function testOtherExceptionsShowNoMessage(): void
    {
        $pdo = new \PDOException("SQLSTATE[23000]: duplicate 'alice@example.com'");
        $this->assertStringNotContainsString('alice', ErrorText::of($pdo));
        $this->assertStringNotContainsString('boom', ErrorText::of(new \RuntimeException('boom /srv/data')));
    }
}
