<?php
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use PHPUnit\Framework\TestCase;

class LifeboatExceptionTest extends TestCase
{
    // Frozen: templates, the CLI and tests map these strings. Adding one is a plan change, not a refactor.
    private const FROZEN = [
        'archive_invalid', 'decrypt_failed', 'key_missing', 'version_mismatch', 'plugin_version_mismatch',
        'table_unowned', 'length_exceeded', 'nul_in_text', 'invalid_utf8', 'duplicate_casefold', 'fk_cycle',
        'verify_failed', 'lease_held', 'reauth_required', 'web_restore_disabled', 'target_is_source',
        'target_not_empty', 'disk_space', 'destination_refused', 'protocol_unavailable', 'unencrypted_untrusted',
        'requests_running', // R38, appended
        'target_unreachable', // R43, appended
    ];

    public function testCodesAreFrozen(): void
    {
        $this->assertSame(self::FROZEN, LifeboatException::CODES);
    }

    public function testCarriesCodeAndContext(): void
    {
        foreach (self::FROZEN as $code) {
            $e = new LifeboatException($code, ['table' => 'tasks', 'column' => 'title', 'id' => 7]);
            $this->assertInstanceOf(\RuntimeException::class, $e);
            $this->assertSame($code, $e->code());
            $this->assertSame(['table' => 'tasks', 'column' => 'title', 'id' => 7], $e->context());
        }
        $this->assertSame([], (new LifeboatException('lease_held'))->context());
    }

    public function testUnknownCodeRejected(): void
    {
        foreach (['', 'nope', 'LEASE_HELD', 'lease_held '] as $code) {
            try {
                new LifeboatException($code);
                $this->fail("accepted unknown code '$code'");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
