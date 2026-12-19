<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;

/**
 * Container key `lifeboatRunStatus`: how a run stands, for an agent. It reads the progress files, whether a run holds
 * the lock, and the log (an agent's run whose progress file the next one has overwritten), and writes nothing.
 *
 * States: running, done, failed, stopped (the progress says running but no run holds the lock: its process died) and
 * unknown (no such run, or too old for the log's newest rows). Codes only: the pages' wording names directories.
 */
class RunStatus extends Base
{
    /** @return array{run_id: string, state: string, operation?: string, step?: ?string, started_at?: string, updated_at?: string, code?: string, backup_id?: int, report?: array} */
    public function run(string $id): array
    {
        if (preg_match(Progress::RUN_ID, $id)) {
            foreach (['backup', 'check'] as $op) {
                $data = $this->progress()->read($op);
                if (($data['run_id'] ?? null) !== $id) {
                    continue;
                }
                $data = $this->settled($op, $data);
                if (($data['run_id'] ?? null) === $id) {
                    return self::view($op, $data);
                }
            }
            if (($row = $this->container['lifeboatLog']->run($id)) !== null) {
                return self::view((string) $row['action'], self::fromLog($row));
            }
        }

        return ['run_id' => $id, 'state' => 'unknown'];
    }

    /** @return list<array> the last run of each operation, whoever started it */
    public function latest(): array
    {
        $out = [];
        foreach (Progress::OPS as $op) {
            $data = $this->progress()->read($op);
            if ($data !== null) {
                $out[] = self::view($op, $this->settled($op, $data));
            }
        }

        return $out;
    }

    /** True while any run, a person's included, holds the run lock. */
    public function busy(): bool
    {
        return RunLock::heldByARun($this->container['lifeboatPaths']->runLockPath());
    }

    /**
     * A run writes its outcome before it lets go of the lock, so "running" with the lock free is read once more; what
     * still says running has died, unless its outcome reached the log alone.
     */
    private function settled(string $op, array $data): array
    {
        if ($data['state'] !== 'running' || $this->busy()) {
            return $data;
        }
        $data = $this->progress()->read($op) ?? $data;
        if ($data['state'] !== 'running') {
            return $data;
        }
        $row = isset($data['run_id']) ? $this->container['lifeboatLog']->run($data['run_id']) : null;

        return ($row === null ? ['state' => 'stopped'] : self::fromLog($row)) + $data;
    }

    private static function fromLog(array $row): array
    {
        $detail = $row['detail'];

        return ['run_id' => $detail['run'], 'state' => $row['outcome'] === 'ok' ? 'done' : 'failed', 'updated_at' => (int) $row['created_at']]
            + (isset($detail['archive']) ? ['backup_id' => $detail['archive']] : [])
            + array_intersect_key($detail, ['code' => true, 'report' => true]);
    }

    private static function view(string $op, array $data): array
    {
        $out = isset($data['run_id']) ? ['run_id' => $data['run_id']] : [];
        $out += ['operation' => $op, 'state' => $data['state']];
        if (isset($data['current'])) {
            $out['step'] = $data['current'];
        }
        foreach (['started_at', 'updated_at'] as $key) {
            if (isset($data[$key])) {
                $out[$key] = gmdate('Y-m-d\TH:i:s\Z', (int) $data[$key]);
            }
        }

        return $out + array_intersect_key($data, ['code' => true, 'backup_id' => true, 'report' => true]);
    }

    private function progress(): object
    {
        return $this->container['lifeboatProgress'];
    }
}
