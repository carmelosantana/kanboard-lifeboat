<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;

/**
 * Container key `lifeboatLog`: the lifeboat_log table, readable by admins only (spec: Security rules → Logs).
 *
 * A detail value that looks like an absolute path (starts with "/") or is longer than MAX_VALUE bytes is
 * dropped, at any depth; callers still never pass secrets, keys, tokens or presigned URLs. Security actions
 * also reach Kanboard's system logger, as "Lifeboat: <action> <outcome>" only (no detail), so a restore cannot
 * erase its own trail. A row that cannot be written throws, so a caller that must count rows (the unlock
 * throttle) can fail closed.
 */
class LogModel extends Base
{
    public const TABLE = 'lifeboat_log';
    public const MAX_VALUE = 512;
    public const SECURITY_ACTIONS = ['restore', 'migrate', 'unlock', 'destination', 'key', 'reauth'];

    public function add(string $action, string $outcome, array $detail = [], ?int $userId = null): void
    {
        if (!preg_match('/^[a-z_]{1,32}$/D', $action) || !preg_match('/^[a-z_]{1,16}$/D', $outcome)) {
            throw new \InvalidArgumentException('Malformed log action or outcome');
        }
        $clean = self::clean($detail);
        $inserted = $this->db->table(self::TABLE)->insert([
            'created_at' => time(),
            'user_id' => $userId,
            'action' => $action,
            'outcome' => $outcome,
            'detail' => $clean === [] ? '{}' : json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
        ]);
        if (!$inserted) {
            // PicoDb answers false instead of throwing on a constraint error (SQLSTATE 23000).
            throw new \RuntimeException('Cannot write the log row');
        }
        if (in_array($action, self::SECURITY_ACTIONS, true)) {
            $this->logger->info('Lifeboat: '.$action.' '.$outcome);
        }
    }

    private static function clean(array $detail): array
    {
        $out = [];
        foreach ($detail as $key => $value) {
            if (is_array($value)) {
                $out[$key] = self::clean($value);
            } elseif (is_string($value)) {
                if (!str_starts_with($value, '/') && strlen($value) <= self::MAX_VALUE) {
                    $out[$key] = $value;
                }
            } elseif ($value === null || is_scalar($value)) {
                $out[$key] = $value;
            }
            // Objects are dropped: only plain values belong in a log row.
        }

        return $out;
    }
}
