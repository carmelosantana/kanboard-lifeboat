<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Base32\Base32;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\Reauth;
use Otp\GoogleAuthenticator;
use Otp\Otp;

/**
 * Re-auth before the high-impact actions (spec Decisions 2 and 15): the local password, else a current 2FA code
 * for admins without one (LDAP), else CLI only; throttled to 5 failures per 15 minutes per user. Plus the
 * LIFEBOAT_WEB_RESTORE switch.
 */
class ReauthTest extends LifeboatTestCase
{
    private const PASSWORD = 'correct horse battery';

    private function reauth(): Reauth
    {
        return $this->container['lifeboatReauth'];
    }

    /** A user created through core, with the given overrides written straight to the row. */
    private function user(string $name, array $overrides = []): int
    {
        $id = (int) $this->container['userModel']->create(['username' => $name, 'password' => self::PASSWORD, 'role' => 'app-admin']);
        $this->assertGreaterThan(0, $id);
        if ($overrides !== []) {
            $this->assertTrue($this->container['db']->table('users')->eq('id', $id)->update($overrides));
        }

        return $id;
    }

    private static function totpCode(string $secret, int $offset = 0): string
    {
        return (new Otp())->totp(Base32::decode($secret), (int) floor(time() / 30) + $offset);
    }

    private static function assertReauthRequired(callable $fn, string $message = ''): void
    {
        try {
            $fn();
            self::fail('no reauth_required '.$message);
        } catch (LifeboatException $e) {
            self::assertSame('reauth_required', $e->code(), $message);
        }
    }

    private function reauthRows(int $userId, string $outcome): array
    {
        return $this->container['db']->table('lifeboat_log')->eq('action', 'reauth')->eq('user_id', $userId)
            ->eq('outcome', $outcome)->asc('id')->findAll();
    }

    public function testPasswordRequired(): void
    {
        $id = $this->user('local-admin');
        $this->assertSame('password', $this->reauth()->mode($id));

        foreach (['', 'hunter2', self::PASSWORD.' ', strtoupper(self::PASSWORD)] as $bad) {
            self::assertReauthRequired(fn () => $this->reauth()->verify($id, $bad), "password '$bad'");
        }
        $this->assertCount(4, $this->reauthRows($id, 'fail'));

        $this->reauth()->verify($id, self::PASSWORD);
        $ok = $this->reauthRows($id, 'ok');
        $this->assertCount(1, $ok);
        $this->assertSame(['mode' => 'password'], json_decode($ok[0]['detail'], true));

        // No row and no system-log line ever carries the secret.
        $all = json_encode($this->logRows()).json_encode($this->log->lines);
        $this->assertStringNotContainsString(self::PASSWORD, $all);
        $this->assertStringNotContainsString('hunter2', $all);
        $this->assertContains(['info', 'Lifeboat: reauth fail'], $this->log->lines);
        $this->assertContains(['info', 'Lifeboat: reauth ok'], $this->log->lines);

        // A user with a local password re-auths with it, even with 2FA on; a TOTP code is not a password.
        $secret = GoogleAuthenticator::generateRandom();
        $both = $this->user('both-admin', ['twofactor_activated' => 1, 'twofactor_secret' => $secret]);
        $this->assertSame('password', $this->reauth()->mode($both));
        self::assertReauthRequired(fn () => $this->reauth()->verify($both, self::totpCode($secret)));
        $this->reauth()->verify($both, self::PASSWORD);

        // A disabled user is refused even with the right password.
        $disabled = $this->user('disabled-admin', ['is_active' => 0]);
        self::assertReauthRequired(fn () => $this->reauth()->verify($disabled, self::PASSWORD), 'disabled');

        // An unknown user id is refused.
        $this->assertSame('none', $this->reauth()->mode(9999));
        self::assertReauthRequired(fn () => $this->reauth()->verify(9999, self::PASSWORD), 'unknown user');
    }

    public function testTotpFallbackForLdapAdmin(): void
    {
        $secret = GoogleAuthenticator::generateRandom();
        $id = $this->user('ldap-admin', ['is_ldap_user' => 1, 'password' => '', 'twofactor_activated' => 1, 'twofactor_secret' => $secret]);
        $this->assertSame('totp', $this->reauth()->mode($id));

        // An LDAP user with a stale local hash is still not a password user.
        $stale = $this->user('ldap-stale', ['is_ldap_user' => 1, 'twofactor_activated' => 1, 'twofactor_secret' => $secret]);
        $this->assertSame('totp', $this->reauth()->mode($stale));
        self::assertReauthRequired(fn () => $this->reauth()->verify($stale, self::PASSWORD), 'stale local password');

        $current = self::totpCode($secret);
        $this->reauth()->verify($id, $current);
        $ok = $this->reauthRows($id, 'ok');
        $this->assertCount(1, $ok);
        $this->assertSame(['mode' => 'totp'], json_decode($ok[0]['detail'], true));

        // Five bad codes (the throttle's worth): empty, not digits, off by one, outside the drift, too long.
        $wrong = str_pad((string) (((int) $current + 1) % 1000000), 6, '0', STR_PAD_LEFT);
        foreach (['', 'abcdef', $wrong, self::totpCode($secret, 5), $current.'0'] as $bad) {
            self::assertReauthRequired(fn () => $this->reauth()->verify($id, $bad), "code '$bad'");
        }
        $this->assertCount(5, $this->reauthRows($id, 'fail'));
        $all = json_encode($this->logRows()).json_encode($this->log->lines);
        $this->assertStringNotContainsString($secret, $all);
        $this->assertStringNotContainsString($current, $all);

        // 2FA switched on without a stored secret never verifies.
        $noSecret = $this->user('ldap-nosecret', ['is_ldap_user' => 1, 'password' => '', 'twofactor_activated' => 1, 'twofactor_secret' => '']);
        $this->assertSame('totp', $this->reauth()->mode($noSecret));
        self::assertReauthRequired(fn () => $this->reauth()->verify($noSecret, '000000'), 'no secret');
    }

    public function testNoneMeansCliOnly(): void
    {
        $id = $this->user('proxy-admin', ['is_ldap_user' => 1, 'password' => '']);
        $this->assertSame('none', $this->reauth()->mode($id));
        foreach (['', self::PASSWORD, '123456'] as $anything) {
            self::assertReauthRequired(fn () => $this->reauth()->verify($id, $anything), "'$anything'");
        }

        // No local password and no 2FA: a null password column is the same as an empty one.
        $null = $this->user('oauth-admin', ['password' => null]);
        $this->assertSame('none', $this->reauth()->mode($null));
        self::assertReauthRequired(fn () => $this->reauth()->verify($null, self::PASSWORD));
    }

    public function testThrottledAfterFive(): void
    {
        $id = $this->user('target-admin');
        $other = $this->user('other-admin');
        for ($i = 0; $i < Reauth::THROTTLE_MAX; $i++) {
            self::assertReauthRequired(fn () => $this->reauth()->verify($id, 'guess-'.$i));
        }
        $this->assertCount(5, $this->reauthRows($id, 'fail'));

        // The sixth try fails even with the right password, and is not counted as another failure.
        self::assertReauthRequired(fn () => $this->reauth()->verify($id, self::PASSWORD), 'throttled');
        $this->assertCount(5, $this->reauthRows($id, 'fail'));
        $this->assertCount(1, $this->reauthRows($id, 'throttled'));
        $this->assertCount(0, $this->reauthRows($id, 'ok'));

        // Another user's failures are their own.
        $this->reauth()->verify($other, self::PASSWORD);

        // Failures older than the window no longer count.
        $this->container['db']->table('lifeboat_log')->eq('action', 'reauth')->eq('user_id', $id)
            ->update(['created_at' => time() - Reauth::THROTTLE_WINDOW - 1]);
        $this->reauth()->verify($id, self::PASSWORD);
        $this->assertCount(1, $this->reauthRows($id, 'ok'));
    }

    public function testFailsClosedWhenTheLogCannotBeWritten(): void
    {
        $id = $this->user('audit-admin');
        $this->container['db']->getConnection()->exec(
            "CREATE TRIGGER lb_no_log BEFORE INSERT ON lifeboat_log BEGIN SELECT RAISE(ABORT, 'read only'); END"
        );
        // Neither a wrong nor a right password gets through when the attempt cannot be recorded.
        self::assertReauthRequired(fn () => $this->reauth()->verify($id, 'wrong'), 'wrong');
        self::assertReauthRequired(fn () => $this->reauth()->verify($id, self::PASSWORD), 'right');

        // Nor when the failures cannot be counted.
        $this->container['db']->getConnection()->exec('DROP TRIGGER lb_no_log');
        $this->container['db']->getConnection()->exec('ALTER TABLE lifeboat_log RENAME TO lifeboat_log_gone');
        self::assertReauthRequired(fn () => $this->reauth()->verify($id, self::PASSWORD), 'no table');
    }

    public function testSecretIsASensitiveParameter(): void
    {
        $param = (new \ReflectionMethod(Reauth::class, 'verify'))->getParameters()[1];
        $this->assertSame('secret', $param->getName());
        $this->assertNotEmpty($param->getAttributes(\SensitiveParameter::class));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWebRestoreSwitch(): void
    {
        $this->assertFalse(defined('LIFEBOAT_WEB_RESTORE'));
        $this->assertTrue($this->reauth()->webRestoreAllowed());
        $this->reauth()->assertWebRestoreAllowed();

        define('LIFEBOAT_WEB_RESTORE', false);
        $this->assertFalse($this->reauth()->webRestoreAllowed());
        try {
            $this->reauth()->assertWebRestoreAllowed();
            $this->fail('no web_restore_disabled');
        } catch (LifeboatException $e) {
            $this->assertSame('web_restore_disabled', $e->code());
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWebRestoreSwitchOnlyStrictFalseDisables(): void
    {
        define('LIFEBOAT_WEB_RESTORE', 0);
        $this->assertTrue($this->reauth()->webRestoreAllowed());
        $this->reauth()->assertWebRestoreAllowed();
    }
}
