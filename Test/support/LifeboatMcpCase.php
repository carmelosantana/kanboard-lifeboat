<?php
// Shared setup for the MCP tests: the six handlers as McpServer gets them, its after-response queue as a plain list
// the test runs by hand, and the four kinds of caller.

require_once __DIR__.'/LifeboatControllerCase.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\Lifeboat\Plugin;

abstract class LifeboatMcpCase extends LifeboatControllerCase
{
    protected const HANDLERS = [
        'backupStats' => [],
        'listBackups' => [],
        'runStatus' => [],
        'restoreLink' => ['backup_id' => 1],
        'createBackup' => [],
        'checkRestore' => ['backup_id' => 1],
    ];

    /** @var list<\Closure> work queued to run after the response */
    protected array $queue = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['mcpServerAfterResponse'] = $this->container->protect(function (\Closure $work): void {
            $this->queue[] = $work;
        });
        $this->container['lifeboatEnv']->files = $this->base.'/files';
        $this->assertSame(1, $this->container['projectModel']->create(['name' => 'Lifeboat MCP test']));
        $this->assertSame(1, $this->container['taskCreationModel']->create(['title' => 'archived title', 'project_id' => 1]));
    }

    protected function mcp(string $handler, array $args = []): array
    {
        return (new Plugin($this->container))->getMcpHandlers()[$handler]($args);
    }

    /** What McpServer does once the answer has gone out. */
    protected function finishRequest(): void
    {
        foreach (array_splice($this->queue, 0) as $work) {
            $work();
        }
    }

    /** Starts a run, finishes it and answers its status. */
    protected function runNow(string $handler, array $args = []): array
    {
        $id = $this->mcp($handler, $args)['run_id'];
        $this->finishRequest();

        return $this->mcp('runStatus', ['run_id' => $id]);
    }

    /** The message of the InvalidArgumentException a handler refuses with (McpServer shows it to the caller). */
    protected function refusal(string $handler, array $args = []): string
    {
        try {
            $this->mcp($handler, $args);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $this->fail("$handler was not refused");
    }

    protected function assertDenied(string $handler, array $args, string $who): void
    {
        try {
            $this->mcp($handler, $args);
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail("$handler was allowed for $who");
    }

    /** Every path under the Lifeboat root with its mode, size and times, and every lifeboat_* row. */
    protected function snapshot(): array
    {
        clearstatcache();
        $files = [];
        if (is_dir($this->root)) {
            $files['.'] = fileperms($this->root);
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
            foreach ($it as $path => $file) {
                $files[substr($path, strlen($this->root))] = [fileperms($path), filesize($path), filemtime($path), filectime($path)];
            }
            ksort($files);
        }
        $rows = [];
        foreach (['lifeboat_archives', 'lifeboat_log', 'lifeboat_settings', 'lifeboat_lease'] as $table) {
            $rows[$table] = $this->container['db']->table($table)->findAll();
        }

        return [$files, $rows];
    }
}
