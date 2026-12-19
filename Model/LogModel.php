<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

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
    public const SECURITY_ACTIONS = ['restore', 'migrate', 'unlock', 'destination', 'key', 'reauth', 'download', 'delete'];

    public function add(string $action, string $outcome, array $detail = [], ?int $userId = null): void
    {
        $this->insert($action, $outcome, $detail, $userId);
        $this->announce($action, $outcome);
    }

    /**
     * add() for a caller whose own outcome must not depend on the log: a row that cannot be written becomes one
     * system-logger line ("cannot write the log row for <action> <outcome>"), and nothing ever throws.
     */
    public function addSafely(string $action, string $outcome, array $detail, ?int $userId): void
    {
        try {
            $this->add($action, $outcome, $detail, $userId);
        } catch (\Throwable) {
            try {
                $this->logger->error('Lifeboat: cannot write the log row for '.$action.' '.$outcome);
            } catch (\Throwable) {
            }
        }
    }

    /** The code a failure is logged and shown with: never the exception's own message (a PDOException can carry row values). */
    public static function errorCode(\Throwable $e): string
    {
        return match (true) {
            $e instanceof LifeboatException => $e->code(),
            $e instanceof \PDOException => 'database',
            default => 'error',
        };
    }

    /**
     * Writes a row now, with the outcome to keep if the caller never gets further (a pessimistic `fail`), without
     * announcing it to the system logger; settle() later sets the real outcome and announces that. Answers the
     * row id. Throws, like add(), when the row cannot be written.
     */
    public function pending(string $action, string $outcome, array $detail, ?int $userId): int
    {
        $this->insert($action, $outcome, $detail, $userId);
        $id = (int) $this->db->getLastId();
        if ($id < 1) {
            throw new \RuntimeException('Cannot read the log row id');
        }

        return $id;
    }

    /** Sets a pending row's outcome and detail, then announces it; throws when the row cannot be updated. */
    public function settle(int $id, string $outcome, array $detail = []): void
    {
        self::assertNames('reauth', $outcome);
        $row = $this->db->table(self::TABLE)->columns('action')->eq('id', $id)->findOne();
        if (!is_array($row) || !$this->db->table(self::TABLE)->eq('id', $id)->update(['outcome' => $outcome, 'detail' => self::encode($detail)])) {
            throw new \RuntimeException('Cannot update the log row');
        }
        $this->announce((string) $row['action'], $outcome);
    }

    /** The newest $action row (by $userId and with $outcome when given) with its detail decoded, or null. */
    public function latest(string $action, ?int $userId = null, ?string $outcome = null): ?array
    {
        $query = $this->db->table(self::TABLE)->eq('action', $action);
        if ($userId !== null) {
            $query->eq('user_id', $userId);
        }
        if ($outcome !== null) {
            $query->eq('outcome', $outcome);
        }
        $row = $query->desc('id')->findOne();
        if (!is_array($row)) {
            return null;
        }
        $row['detail'] = json_decode((string) $row['detail'], true) ?: [];

        return $row;
    }

    /** The row of the run an agent started as $runId, its detail decoded, among the newest $limit backups and checks. */
    public function run(string $runId, int $limit = 200): ?array
    {
        foreach ($this->db->table(self::TABLE)->in('action', ['backup', 'check'])->desc('id')->limit($limit)->findAll() as $row) {
            $detail = json_decode((string) $row['detail'], true) ?: [];
            if (($detail['run'] ?? null) === $runId) {
                return ['detail' => $detail] + $row;
            }
        }

        return null;
    }

    /**
     * The files each backup left out (ruling R19), from the newest `backup ok` rows: archive id => {skipped:
     * list<{path, rule}>, count}. Backups that skipped nothing are not listed.
     *
     * @return array<int, array{skipped: list<array>, count: int}>
     */
    public function skippedByArchive(int $limit = 200): array
    {
        $out = [];
        $rows = $this->db->table(self::TABLE)->eq('action', 'backup')->eq('outcome', 'ok')->desc('id')->limit($limit)->findAll();
        foreach ($rows as $row) {
            $detail = json_decode((string) $row['detail'], true);
            $count = (int) ($detail['skipped_count'] ?? 0);
            if (is_array($detail) && $count > 0 && is_int($detail['archive'] ?? null) && !isset($out[$detail['archive']])) {
                $out[$detail['archive']] = ['skipped' => array_values(array_filter((array) ($detail['skipped'] ?? []), 'is_array')), 'count' => $count];
            }
        }

        return $out;
    }

    private function insert(string $action, string $outcome, array $detail, ?int $userId): void
    {
        self::assertNames($action, $outcome);
        $inserted = $this->db->table(self::TABLE)->insert([
            'created_at' => time(),
            'user_id' => $userId,
            'action' => $action,
            'outcome' => $outcome,
            'detail' => self::encode($detail),
        ]);
        if (!$inserted) {
            // PicoDb answers false instead of throwing on a constraint error (SQLSTATE 23000).
            throw new \RuntimeException('Cannot write the log row');
        }
    }

    private function announce(string $action, string $outcome): void
    {
        if (in_array($action, self::SECURITY_ACTIONS, true)) {
            $this->logger->info('Lifeboat: '.$action.' '.$outcome);
        }
    }

    private static function assertNames(string $action, string $outcome): void
    {
        if (!preg_match('/^[a-z_]{1,32}$/D', $action) || !preg_match('/^[a-z_]{1,16}$/D', $outcome)) {
            throw new \InvalidArgumentException('Malformed log action or outcome');
        }
    }

    private static function encode(array $detail): string
    {
        $clean = self::clean($detail);

        return $clean === [] ? '{}' : json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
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
