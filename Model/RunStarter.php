<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * Container key `lifeboatRuns`: a backup or restore check an agent starts over MCP. start() takes the run lock and
 * writes the progress inside the request, so a run that cannot start is refused at once; the work goes to McpServer's
 * after-response queue (`mcpServerAfterResponse`), which runs it in normal execution. Never a shutdown function: after
 * a fatal in one PHP skips the rest, and BackupService's and RestoreService's own clean-up of tmp/ would not run.
 *
 * The outcome is written before the lock is let go, so a reader that sees the lock free and reads the progress again
 * has the outcome (RunStatus). A worker that dies drops the lock with its process; the next run sweeps tmp/.
 */
class RunStarter extends Base
{
    /** False where the answer could not go out before the work: no after-response queue, or a SAPI that cannot finish early. */
    public function available(): bool
    {
        return isset($this->container['mcpServerAfterResponse']) && $this->container['lifeboatEnv']->canFinishEarly();
    }

    /**
     * @param string $op a Progress operation: backup or check
     * @param callable(resource, string): array $work gets the held run lock (never releases it) and the run id, and
     *     answers the run's result (Progress::finish)
     * @return string the run id
     * @throws LifeboatException lease_held when another run holds the lock; archive_invalid {reason: io} when
     *     data/lifeboat/ cannot be written
     */
    public function start(string $op, callable $work): string
    {
        if (!$this->available()) {
            throw new \LogicException('This request cannot start a run');
        }
        $run = bin2hex(random_bytes(8));
        $lock = RunLock::acquire($this->container['lifeboatPaths']->runLock(), $op);
        try {
            try {
                $this->container['lifeboatProgress']->start($op, [$op], $run);
            } catch (\RuntimeException $e) {
                throw $e instanceof LifeboatException ? $e : new LifeboatException('archive_invalid', ['reason' => 'io', 'where' => 'lifeboat'], $e);
            }
            // A client that hangs up must not stop the run.
            ignore_user_abort(true);
            $this->container['mcpServerAfterResponse'](function () use ($op, $work, $run, $lock): void {
                $this->work($op, $work, $run, $lock);
            });
        } catch (\Throwable $e) {
            $this->finish($op, $run, 'failed', ['code' => LogModel::errorCode($e)]);
            RunLock::release($lock);
            throw $e;
        }

        return $run;
    }

    /** @param resource $lock */
    private function work(string $op, callable $work, string $run, $lock): void
    {
        try {
            // McpServer has ended the response on PHP-FPM; on LiteSpeed it only flushed it.
            $this->container['lifeboatEnv']->finishResponse();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $this->finish($op, $run, 'done', $work($lock, $run));
        } catch (\Throwable $e) {
            $this->finish($op, $run, 'failed', ['code' => LogModel::errorCode($e)]);
        } finally {
            RunLock::release($lock);
        }
    }

    /** A progress file that cannot be written never keeps the lock: the log row carries the outcome too. */
    private function finish(string $op, string $run, string $state, array $result): void
    {
        try {
            $progress = $this->container['lifeboatProgress'];
            if (($progress->read($op)['run_id'] ?? null) === $run) {
                $progress->finish($op, $state, result: $result);
            }
        } catch (\Throwable) {
        }
    }
}
