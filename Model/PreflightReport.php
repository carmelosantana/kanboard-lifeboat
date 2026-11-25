<?php
namespace Kanboard\Plugin\Lifeboat\Model;

/**
 * What a restore pre-flight found (spec: Flows → Restore, step 1), shown as a checklist before the admin confirms.
 *
 * A check is {id, ok, detail}. A failing check with detail level `warning` informs only. A failing check otherwise
 * blocks, and its id is the frozen error code the restore refuses with: `table_unowned` (lifted by acknowledging
 * exactly the unowned tables) and `duplicate_casefold`. Names only: usernames, table and setting names, never a
 * token, hash or secret.
 */
final readonly class PreflightReport
{
    /**
     * @param list<array{id: string, ok: bool, detail: array}> $checks
     * @param array<string, ?string> $unownedTables archive table => the archive plugin that would own it (null: unknown)
     * @param list<string> $admins the archive's app admins (usernames)
     * @param list<string> $tokenUsers the archive's users with an API token or 2FA (usernames)
     * @param list<string> $credentialSettings credential-bearing settings set in the archive (names)
     * @param bool $noUsableAdmin the archive has no active admin with a local password
     * @param array<string, list<string>> $droppedColumns table => archive columns the target lacks
     * @param array{archive_id: string, created_at: int, kanboard_version: string, source_engine: string, includes_files: bool, files: int} $archive
     */
    public function __construct(
        public array $checks,
        public array $unownedTables,
        public array $admins,
        public array $tokenUsers,
        public array $credentialSettings,
        public bool $noUsableAdmin,
        public array $droppedColumns,
        public array $archive,
    ) {
    }

    /** The checklist wording per check id, shared by the Restore tab and `./cli lifeboat:restore`. */
    public static function checkLabels(): array
    {
        return [
            'disk_space' => t('Free disk space for the restore'),
            'version' => t('Same Kanboard version'),
            'plugin_versions' => t('Plugins with tables at the same versions'),
            'table_unowned' => t('Every table has an owner here'),
            'no_usable_admin' => t('The archive has an admin with a local password'),
            'duplicate_casefold' => t('No values that collide by letter case'),
            'files_in_webroot' => t('Attachments are not served by the web server'),
            'files_in_webroot_unknown' => t('Attachments are not served by the web server (could not check)'),
        ];
    }

    /**
     * True while the restore must refuse. $ackSkippedTables lifts `table_unowned` only when it names exactly the
     * unowned tables (as a set); null acknowledges nothing.
     */
    public function blocking(?array $ackSkippedTables = null): bool
    {
        return $this->firstBlocking($ackSkippedTables) !== null;
    }

    /** @return ?array{id: string, ok: bool, detail: array} the first check that blocks the restore */
    public function firstBlocking(?array $ackSkippedTables = null): ?array
    {
        foreach ($this->checks as $check) {
            if ($check['ok'] || ($check['detail']['level'] ?? null) === 'warning') {
                continue;
            }
            if ($check['id'] === 'table_unowned' && $ackSkippedTables !== null && $this->acknowledges($ackSkippedTables)) {
                continue;
            }

            return $check;
        }
        if ($ackSkippedTables !== null && !$this->acknowledges($ackSkippedTables)) {
            // Nothing unowned, yet tables were acknowledged as skipped: refuse rather than guess what was meant.
            return ['id' => 'table_unowned', 'ok' => false, 'detail' => ['tables' => array_keys($this->unownedTables)]];
        }

        return null;
    }

    /** True when $tables is exactly the set of unowned tables. */
    public function acknowledges(array $tables): bool
    {
        $want = array_map('strval', array_keys($this->unownedTables));
        $got = array_values(array_unique(array_map(fn ($t) => is_string($t) ? $t : '', $tables)));
        sort($want, SORT_STRING);
        sort($got, SORT_STRING);

        return $want === $got;
    }

    public function toArray(): array
    {
        return [
            'archive' => $this->archive,
            'checks' => $this->checks,
            'unowned_tables' => $this->unownedTables,
            'admins' => $this->admins,
            'token_users' => $this->tokenUsers,
            'credential_settings' => $this->credentialSettings,
            'no_usable_admin' => $this->noUsableAdmin,
            'dropped_columns' => $this->droppedColumns,
        ];
    }
}
