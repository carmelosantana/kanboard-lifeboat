<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * The handlers behind mcp-tools.json: lifeboat_backups (reads) and lifeboat_run. McpServer has authenticated a named
 * token; every handler checks app admin again, as every web action does. The reads write nothing.
 *
 * A restore is never run from here: the unlock code must reach a person, re-auth needs their password or 2FA code,
 * and the copy replaces the very tokens the request came with. restoreLink() answers the page where a person does it.
 * No answer holds a key, path, file name, hash, account name or skipped file's name, and no argument takes a secret.
 */
class McpBackups extends Base
{
    public const MAX_LIMIT = 50;
    private const DEFAULT_LIMIT = 20;
    private const MAX_TABLES = 50;
    /** What a finished check can conclude about the backup itself; any other code is a check that could not be made. */
    private const VERDICTS = ['version_mismatch', 'plugin_version_mismatch', 'decrypt_failed', 'key_missing', 'fk_cycle', 'unencrypted_untrusted', 'archive_invalid'];

    public function backupStats(array $args): array
    {
        $this->requireAdmin();
        $newest = $this->archives()->page(1)[0] ?? null;
        $failure = $this->container['lifeboatLog']->latest('backup', outcome: 'fail');
        $exposure = $this->container['lifeboatExposure']->cached();

        return $this->archives()->summary() + [
            'newest' => $newest === null ? null : [
                'id' => (int) $newest['id'],
                'created_at' => self::time((int) $newest['created_at']),
                'age_seconds' => max(0, time() - (int) $newest['created_at']),
            ],
            'last_failure' => $failure === null ? null : [
                'at' => self::time((int) $failure['created_at']),
                'code' => $failure['detail']['code'] ?? 'error',
            ],
            'retention' => [
                'manual' => $this->container['lifeboatSettings']->retentionLocal(),
                'agent' => ArchiveModel::AGENT_KEEP,
                'safety' => ArchiveModel::SAFETY_KEEP,
            ],
            'exposure' => ['state' => $exposure['state'], 'checked_at' => $exposure['checked_at'] === null ? null : self::time($exposure['checked_at'])],
            'busy' => $this->status()->busy(),
        ];
    }

    public function listBackups(array $args): array
    {
        $this->requireAdmin();
        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;
        $offset = $args['offset'] ?? 0;
        if ($limit < 1 || $limit > self::MAX_LIMIT || $offset < 0) {
            throw new \InvalidArgumentException('limit is 1 to '.self::MAX_LIMIT.' and offset is 0 or more.');
        }
        $rows = $this->archives()->page($limit + 1, $offset);
        $skipped = $this->container['lifeboatLog']->skippedByArchive();
        $backups = array_map(fn (array $row): array => [
            'id' => (int) $row['id'],
            'created_at' => self::time((int) $row['created_at']),
            'kind' => $row['kind'],
            'size' => (int) $row['size'],
            'key_kind' => $row['key_kind'],
            'includes_files' => (int) $row['includes_files'] === 1,
            'kanboard_version' => $row['kanboard_version'],
            'engine' => $row['engine'],
            'file_present' => $this->archives()->present($row),
            'skipped_count' => $skipped[(int) $row['id']]['count'] ?? 0,
        ], array_slice($rows, 0, $limit));

        return ['backups' => $backups] + (count($rows) > $limit ? ['next_offset' => $offset + $limit] : []);
    }

    public function runStatus(array $args): array
    {
        $this->requireAdmin();

        return isset($args['run_id'])
            ? $this->status()->run($args['run_id'])
            : ['busy' => $this->status()->busy(), 'runs' => $this->status()->latest()];
    }

    public function restoreLink(array $args): array
    {
        $this->requireAdmin();
        $row = $this->backup($args['backup_id']);
        $id = (int) $row['id'];
        $passphrase = $row['key_kind'] === 'passphrase';
        $absolute = trim((string) $this->configModel->get('application_url')) !== '';

        return [
            'backup_id' => $id,
            'url' => $this->helper->url->to('LifeboatController', 'restore', ['plugin' => 'Lifeboat', 'source' => 'a'.$id], '', $absolute),
            'web_restore' => $this->reauth()->webRestoreAllowed() && $this->container['lifeboatEnv']->canFinishEarly(),
            'cli' => './cli lifeboat:restore '.$id.($passphrase ? ' --passphrase-stdin' : ''),
            'file_present' => $this->archives()->present($row),
            'person_needs' => [
                'An app admin signed in to Kanboard.',
                ...($passphrase ? ['The passphrase the backup was made with.'] : []),
                'Their own password or two-factor code, and the word RESTORE typed to confirm.',
                'To write down the one-time unlock code shown when the restore starts.',
            ],
            'warning' => 'A restore replaces the whole Kanboard, users and API tokens included, and signs everyone out. MCP tokens made since the backup stop working, and tokens revoked since then work again. Review MCP tokens afterwards.',
        ];
    }

    public function createBackup(array $args): array
    {
        $this->requireAdmin();
        if (!$this->runs()->available()) {
            throw new \InvalidArgumentException('This server cannot answer before a backup ends, so agents cannot start one here. A person can run ./cli lifeboat:backup on the server.');
        }
        $backup = $this->container['lifeboatBackup'];
        $userId = $this->userId();

        return $this->started(function () use ($args, $backup, $userId): string {
            $files = $backup->withAttachments($args['include_files'] ?? true);
            $backup->assertNotServed();

            return $this->runs()->start('backup', static fn ($lock, string $run): array => [
                'backup_id' => $backup->createStarted($files, 'agent', $userId, $lock, $run),
            ]);
        }) + ['note' => "The backup is encrypted with this instance's key. Another Kanboard can open it only with that key, which an admin sees on the Key tab."];
    }

    public function checkRestore(array $args): array
    {
        $this->requireAdmin();
        $row = $this->backup($args['backup_id']);
        $id = (int) $row['id'];
        if (!$this->reauth()->webRestoreAllowed()) {
            throw self::refusal(new LifeboatException('web_restore_disabled'));
        }
        if ($row['key_kind'] === 'passphrase') {
            throw new \InvalidArgumentException('This backup needs its passphrase, which agents never handle. A person can check it on the page restore_link returns.');
        }
        if (!$this->runs()->available()) {
            throw new \InvalidArgumentException('This server cannot answer before a check ends, so agents cannot start one here. A person can check the backup on the page restore_link returns.');
        }
        $userId = $this->userId();

        return $this->started(fn (): string => $this->runs()->start('check', fn ($lock, string $run): array => $this->check($id, $userId, $lock, $run)));
    }

    /** @param resource $lock */
    private function check(int $id, int $userId, $lock, string $run): array
    {
        $log = $this->container['lifeboatLog'];
        try {
            try {
                $report = self::report($this->container['lifeboatRestore']->preflight($id, null, heldLock: $lock));
            } catch (LifeboatException $e) {
                if (!in_array($e->code(), self::VERDICTS, true) || ($e->context()['reason'] ?? null) === 'io' || isset($e->context()['where'])) {
                    throw $e;
                }
                $report = ['restorable' => false, 'code' => $e->code()];
            }
        } catch (\Throwable $e) {
            $log->addSafely('check', 'fail', ['archive' => $id, 'code' => LogModel::errorCode($e), 'run' => $run], $userId);
            throw $e;
        }
        $log->addSafely('check', 'ok', ['archive' => $id, 'report' => $report, 'run' => $run], $userId);

        return ['backup_id' => $id, 'report' => $report];
    }

    /** Check ids and results, table names and counts: never an account's name or where a value sits. */
    private static function report(PreflightReport $report): array
    {
        $tables = array_map('strval', array_keys($report->unownedTables));
        $blocking = $report->firstBlocking();

        return [
            'restorable' => $blocking === null,
            'code' => $blocking['id'] ?? null,
            'checks' => array_map(static fn (array $check): array => [
                'id' => $check['id'],
                'result' => $check['ok'] ? 'ok' : (($check['detail']['level'] ?? null) === 'warning' ? 'warning' : 'failed'),
            ], $report->checks),
            'unowned_tables' => array_slice($tables, 0, self::MAX_TABLES),
            'unowned_tables_truncated' => count($tables) > self::MAX_TABLES,
            'admins' => count($report->admins),
            'token_users' => count($report->tokenUsers),
        ];
    }

    /** @param callable(): string $start */
    private function started(callable $start): array
    {
        try {
            return ['run_id' => $start(), 'state' => 'running'];
        } catch (LifeboatException $e) {
            throw self::refusal($e);
        }
    }

    /** A refusal the caller may read: the fixed code, with wording of its own that names no directory. */
    private static function refusal(LifeboatException $e): \InvalidArgumentException
    {
        $text = match (true) {
            $e->code() === 'lease_held' => 'another backup, check, restore or move is running. Try again when it has finished.',
            $e->code() === 'destination_refused' => 'the web server hands out the archive directory, so no backup is made. A person must block web access to the data directory first.',
            $e->code() === 'web_restore_disabled' => 'restoring from the web is turned off on this instance. A person can use ./cli lifeboat:restore on the server.',
            ($e->context()['reason'] ?? null) === 'files_dir' => 'the database names attachments but their directory is missing. A person must fix it, or pass include_files false for a backup without attachments.',
            ($e->context()['reason'] ?? null) === 'io' => 'Lifeboat cannot write its directory on the server. A person must check its owner and free space.',
            default => null,
        };

        return new \InvalidArgumentException($e->code().($text === null ? '' : ': '.$text));
    }

    private function backup(int $id): array
    {
        return $this->archives()->get($id) ?? throw new \InvalidArgumentException('No backup has that id. Use list to see the ids.');
    }

    private function requireAdmin(): void
    {
        if (!$this->userSession->isLogged() || !$this->userSession->isAdmin()) {
            throw new AccessDeniedException();
        }
    }

    private static function time(int $at): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $at);
    }

    private function userId(): int
    {
        return (int) $this->userSession->getId();
    }

    private function archives(): ArchiveModel
    {
        return $this->container['lifeboatArchives'];
    }

    private function reauth(): Reauth
    {
        return $this->container['lifeboatReauth'];
    }

    private function runs(): RunStarter
    {
        return $this->container['lifeboatRuns'];
    }

    private function status(): RunStatus
    {
        return $this->container['lifeboatRunStatus'];
    }
}
