<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * Container key `lifeboatReauth`: proves the signed-in user is who the session says, before restore, migrate,
 * destination changes and key display (spec Decisions 2 and 15). It checks identity only; the controller checks
 * app admin.
 *
 * - `password`: a local password (`is_ldap_user = 0` and a non-empty hash), checked with password_verify.
 * - `totp`: otherwise, when 2FA is on, a current code through core's post-authentication provider.
 * - `none`: otherwise; verify() always refuses, so the high-impact actions are CLI-only for that user.
 *
 * A disabled or unknown user is refused. Throttle: THROTTLE_MAX `reauth fail` rows in THROTTLE_WINDOW seconds
 * per user, checked before the secret, so a throttled user's correct secret still fails (logged once as
 * `reauth throttled`, which does not count). Every failure is a `reauth fail` row, every success `reauth ok`;
 * neither ever holds the secret. When the failures cannot be counted or either row cannot be written, the
 * answer is reauth_required (fail closed).
 */
class Reauth extends Base
{
    public const THROTTLE_MAX = 5;
    public const THROTTLE_WINDOW = 900;

    public function mode(int $userId): string
    {
        return self::modeOf($this->user($userId));
    }

    private static function modeOf(?array $user): string
    {
        if ($user === null) {
            return 'none';
        }
        if ((int) $user['is_ldap_user'] === 0 && (string) $user['password'] !== '') {
            return 'password';
        }
        if ((int) $user['twofactor_activated'] === 1) {
            return 'totp';
        }

        return 'none';
    }

    /** Returns when $secret proves $userId's identity; otherwise throws reauth_required. */
    public function verify(int $userId, #[\SensitiveParameter] string $secret): void
    {
        try {
            $failures = (int) $this->db->table(LogModel::TABLE)->eq('action', 'reauth')->eq('outcome', 'fail')
                ->eq('user_id', $userId)->gte('created_at', time() - self::THROTTLE_WINDOW)->count();
        } catch (\Throwable $e) {
            throw new LifeboatException('reauth_required', [], $e);
        }
        if ($failures >= self::THROTTLE_MAX) {
            $this->record('throttled', [], $userId, false);
            throw new LifeboatException('reauth_required', ['reason' => 'throttled']);
        }

        $user = $this->user($userId);
        $mode = self::modeOf($user);
        $reason = match (true) {
            $user === null => 'unknown_user',
            (int) $user['is_active'] !== 1 => 'inactive',
            $mode === 'none' => 'no_method',
            $mode === 'password' && !password_verify($secret, (string) $user['password']) => 'wrong',
            $mode === 'totp' && !$this->totpValid((string) $user['twofactor_secret'], $secret) => 'wrong',
            default => null,
        };

        if ($reason !== null) {
            $this->record('fail', ['mode' => $mode, 'reason' => $reason], $userId, true);
            throw new LifeboatException('reauth_required', ['reason' => $reason]);
        }
        $this->record('ok', ['mode' => $mode], $userId, true);
    }

    public function webRestoreAllowed(): bool
    {
        return !defined('LIFEBOAT_WEB_RESTORE') || constant('LIFEBOAT_WEB_RESTORE') !== false;
    }

    /** The one call the restore and migrate actions make: throws web_restore_disabled when the switch is off. */
    public function assertWebRestoreAllowed(): void
    {
        if (!$this->webRestoreAllowed()) {
            throw new LifeboatException('web_restore_disabled');
        }
    }

    private function totpValid(string $userSecret, #[\SensitiveParameter] string $code): bool
    {
        if ($userSecret === '' || !preg_match('/^\d{6}$/D', $code)) {
            return false;
        }
        $provider = $this->authenticationManager->getPostAuthenticationProvider();
        $provider->setSecret($userSecret);
        $provider->setCode($code);

        try {
            return $provider->authenticate() === true;
        } finally {
            // The provider is a shared instance; leave nothing of this check on it.
            $provider->setSecret('');
            $provider->setCode('');
        }
    }

    /** Writes a reauth row; a required row that cannot be written fails closed with reauth_required. */
    private function record(string $outcome, array $detail, int $userId, bool $required): void
    {
        try {
            $this->container['lifeboatLog']->add('reauth', $outcome, $detail, $userId);
        } catch (\Throwable $e) {
            if ($required) {
                throw new LifeboatException('reauth_required', ['reason' => 'log'], $e);
            }
        }
    }

    private function user(int $userId): ?array
    {
        $user = $this->db->table('users')->columns('id', 'is_active', 'is_ldap_user', 'password', 'twofactor_activated', 'twofactor_secret')
            ->eq('id', $userId)->findOne();

        return is_array($user) ? $user : null;
    }
}
