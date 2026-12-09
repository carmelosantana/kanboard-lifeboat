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
 * per user, counted and recorded under DATA_DIR/lifeboat/reauth.lock before the secret, so parallel attempts
 * cannot share one count and a throttled user's correct secret still fails (logged once as
 * `reauth throttled`, which does not count). Every failure is a `reauth fail` row, every success `reauth ok`;
 * neither ever holds the secret. When the failures cannot be counted or either row cannot be written, the
 * answer is reauth_required (fail closed).
 */
class Reauth extends Base
{
    public const THROTTLE_MAX = 5;
    public const THROTTLE_WINDOW = 900;
    /** How long an attempt waits for another's count-and-record step (milliseconds) before failing closed. */
    public const LOCK_WAIT_MS = 2000;

    public function mode(int $userId): string
    {
        return self::modeOf($this->user($userId));
    }

    private static function modeOf(?array $user): string
    {
        if ($user === null) {
            return 'none';
        }
        // Mirrors core's DatabaseAuth (ruling R27): an LDAP or SSO-only user's stale local hash is not a password.
        if ((int) $user['is_ldap_user'] === 0 && (int) $user['disable_login_form'] === 0 && (string) $user['password'] !== '') {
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
        // Counting the failures and writing this attempt's pending fail row are one step under reauth.lock, so
        // parallel attempts cannot all count the same total before any of them is recorded. The lock is let go
        // before the secret is checked.
        $lock = $this->lock();
        try {
            [$user, $mode, $rowId, $detail] = $this->record($userId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $valid = $mode === 'password'
            ? password_verify($secret, (string) $user['password'])
            : $this->totpValid((string) $user['twofactor_secret'], $secret);

        if (!$valid) {
            try {
                $this->log()->settle($rowId, 'fail', $detail);
            } catch (\Throwable) {
                // The row already says fail; only the system-log line is lost.
            }
            throw new LifeboatException('reauth_required', ['reason' => 'wrong']);
        }
        $this->failClosed(fn () => $this->log()->settle($rowId, 'ok', ['mode' => $mode]));
    }

    /** @return resource the held reauth.lock; reauth_required (fail closed) when it cannot be had in time */
    private function lock()
    {
        try {
            $fh = @fopen($this->container['lifeboatPaths']->reauthLock(), 'c');
        } catch (\Throwable $e) {
            throw new LifeboatException('reauth_required', ['reason' => 'busy'], $e);
        }
        if ($fh === false) {
            throw new LifeboatException('reauth_required', ['reason' => 'busy']);
        }
        $deadline = hrtime(true) + self::LOCK_WAIT_MS * 1_000_000;
        while (!flock($fh, LOCK_EX | LOCK_NB)) {
            if (hrtime(true) >= $deadline) {
                fclose($fh);
                throw new LifeboatException('reauth_required', ['reason' => 'busy']);
            }
            usleep(20_000);
        }

        return $fh;
    }

    /**
     * Under reauth.lock: refuses a throttled, unknown, inactive or method-less user, else writes the pending fail
     * row (a success turns it into the ok row).
     *
     * @return array{0: array, 1: string, 2: int, 3: array}
     */
    private function record(int $userId): array
    {
        $since = time() - self::THROTTLE_WINDOW;
        try {
            $failures = $this->countRows('fail', $userId, $since);
        } catch (\Throwable $e) {
            throw new LifeboatException('reauth_required', [], $e);
        }
        if ($failures >= self::THROTTLE_MAX) {
            try {
                if ($this->countRows('throttled', $userId, $since) === 0) {
                    $this->log()->add('reauth', 'throttled', [], $userId);
                }
            } catch (\Throwable) {
            }
            throw new LifeboatException('reauth_required', ['reason' => 'throttled']);
        }

        $user = $this->user($userId);
        $mode = self::modeOf($user);
        $refused = match (true) {
            $user === null => 'unknown_user',
            (int) $user['is_active'] !== 1 => 'inactive',
            $mode === 'none' => 'no_method',
            default => null,
        };
        if ($refused !== null) {
            $this->failClosed(fn () => $this->log()->add('reauth', 'fail', ['mode' => $mode, 'reason' => $refused], $userId));
            throw new LifeboatException('reauth_required', ['reason' => $refused]);
        }

        // The fail row is written before the secret is looked at, so a concurrent attempt already counts it.
        $detail = ['mode' => $mode, 'reason' => 'wrong'];
        $rowId = $this->failClosed(fn () => $this->log()->pending('reauth', 'fail', $detail, $userId));

        return [$user, $mode, $rowId, $detail];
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

    /** Runs a required log write; when it fails the answer is reauth_required. */
    private function failClosed(callable $write): mixed
    {
        try {
            return $write();
        } catch (\Throwable $e) {
            throw new LifeboatException('reauth_required', ['reason' => 'log'], $e);
        }
    }

    private function countRows(string $outcome, int $userId, int $since): int
    {
        return (int) $this->db->table(LogModel::TABLE)->eq('action', 'reauth')->eq('outcome', $outcome)
            ->eq('user_id', $userId)->gte('created_at', $since)->count();
    }

    private function log(): LogModel
    {
        return $this->container['lifeboatLog'];
    }

    private function user(int $userId): ?array
    {
        $user = $this->db->table('users')->columns('id', 'is_active', 'is_ldap_user', 'disable_login_form', 'password', 'twofactor_activated', 'twofactor_secret')
            ->eq('id', $userId)->findOne();

        return is_array($user) ? $user : null;
    }
}
