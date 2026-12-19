<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;

/**
 * Container key `lifeboatProgress`: the step list of a long web action, in DATA_DIR/lifeboat/progress/<op>.json
 * (0600, written to a temp file and renamed). The status endpoint returns it and lifeboat.js renders it.
 *
 * It holds step ids, the current step, the state (running, done, failed), and on failure a message (already
 * worded, never a raw exception message) and the outcome keys `database` and `lease` (restore), `lease` and
 * `target` (a move's target state), and the rows a refusal names (`lines`: table, column, id). A finished move adds
 * how long it took (`seconds`), its single-precision columns (`lines`) and the columns it did not copy (`dropped`). A run an agent started (backup, or
 * `check`, a restore pre-flight) also has its `run_id` and its result: `code`, `backup_id` and the check's bounded
 * `report`. Never a secret, a path, a host, a token or the unlock code. Reading creates nothing.
 */
final class Progress
{
    public const OPS = ['backup', 'restore', 'move', 'check'];
    public const STATES = ['running', 'done', 'failed'];
    private const DETAIL_KEYS = ['database', 'lease', 'target'];
    private const MAX_LINES = 60;
    private const STEP = '/^[a-z_]{1,32}$/D';
    public const RUN_ID = '/^[0-9a-f]{16}$/D';

    public function __construct(private readonly Paths $paths)
    {
    }

    /**
     * @param list<string> $steps
     * @param ?string $runId the id of a run an agent started
     */
    public function start(string $op, array $steps, ?string $runId = null): void
    {
        self::assertOp($op);
        if ($runId !== null && !preg_match(self::RUN_ID, $runId)) {
            throw new \InvalidArgumentException('Malformed run id');
        }
        foreach ($steps as $step) {
            self::assertStep($step);
        }
        $now = time();
        $this->write($op, ['op' => $op, 'steps' => array_values($steps), 'current' => $steps[0] ?? null, 'state' => 'running', 'started_at' => $now, 'updated_at' => $now] + ($runId === null ? [] : ['run_id' => $runId]));
    }

    public function step(string $op, string $step): void
    {
        self::assertStep($step);
        $data = $this->read($op);
        if ($data === null) {
            return;
        }
        $data['current'] = $step;
        $data['updated_at'] = time();
        $this->write($op, $data);
    }

    /**
     * @param array<string, string> $detail only `database`, `lease` and `target` are kept
     * @param list<string> $lines the rows a refusal is about (ErrorText::details: identifiers, never a value), or
     *     a finished move's single-precision columns, at most MAX_LINES of at most 200 characters each
     * @param ?int $seconds how long a finished run took
     * @param list<string> $dropped a finished move's columns not copied ("table: a, b"; ruling R35), as $lines
     * @param array{code?: string, backup_id?: int, report?: array} $result what a run an agent started came to
     */
    public function finish(string $op, string $state, ?string $message = null, array $detail = [], array $lines = [], ?int $seconds = null, array $dropped = [], array $result = []): void
    {
        if (!in_array($state, self::STATES, true) || $state === 'running') {
            throw new \InvalidArgumentException('Unknown progress state');
        }
        $data = $this->read($op) ?? ['op' => $op, 'steps' => [], 'current' => null, 'started_at' => time()];
        $data['state'] = $state;
        $data['updated_at'] = time();
        if ($message !== null) {
            $data['message'] = $message;
        }
        $kept = array_filter(
            array_intersect_key($detail, array_flip(self::DETAIL_KEYS)),
            fn ($v) => is_string($v) && preg_match('/^[a-z_]{1,32}$/D', $v),
        );
        if ($kept !== []) {
            $data['detail'] = $kept;
        }
        foreach (['lines' => $lines, 'dropped' => $dropped] as $key => $list) {
            $list = array_slice(array_values(array_filter($list, 'is_string')), 0, self::MAX_LINES);
            if ($list !== []) {
                $data[$key] = array_map(fn (string $l) => mb_substr($l, 0, 200), $list);
            }
        }
        if ($seconds !== null) {
            $data['seconds'] = max(0, $seconds);
        }
        if (is_string($result['code'] ?? null) && preg_match('/^[a-z_]{1,40}$/D', $result['code'])) {
            $data['code'] = $result['code'];
        }
        if (is_int($result['backup_id'] ?? null)) {
            $data['backup_id'] = $result['backup_id'];
        }
        if (is_array($result['report'] ?? null)) {
            $data['report'] = $result['report'];
        }
        $this->write($op, $data);
    }

    public function read(string $op): ?array
    {
        self::assertOp($op);
        $path = $this->paths->progressPath().'/'.$op.'.json';
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    /** @return array<string, ?array> every op's progress */
    public function all(): array
    {
        $out = [];
        foreach (self::OPS as $op) {
            $out[$op] = $this->read($op);
        }

        return $out;
    }

    private function write(string $op, array $data): void
    {
        self::assertOp($op);
        $dir = $this->paths->progress();
        $tmp = $dir.'/'.$op.'.'.bin2hex(random_bytes(6)).'.tmp';
        $fh = PrivateFile::create($tmp);
        try {
            PrivateFile::writeAll($fh, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } finally {
            fclose($fh);
        }
        if (!@rename($tmp, $dir.'/'.$op.'.json')) {
            @unlink($tmp);
            throw new \RuntimeException('Cannot write the progress file');
        }
    }

    private static function assertOp(string $op): void
    {
        if (!in_array($op, self::OPS, true)) {
            throw new \InvalidArgumentException('Unknown progress operation');
        }
    }

    private static function assertStep(string $step): void
    {
        if (!preg_match(self::STEP, $step)) {
            throw new \InvalidArgumentException('Malformed progress step');
        }
    }
}
