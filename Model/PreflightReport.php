<?php
namespace Kanboard\Plugin\Lifeboat\Model;

/**
 * What a restore pre-flight found (spec: Flows → Restore, step 1), shown as a checklist before the admin confirms.
 *
 * A check is {id, ok, detail}. A failing check with detail level `warning` informs only. A failing check otherwise
 * blocks, and its id is the frozen error code the restore refuses with: `table_unowned` (lifted by acknowledging
 * exactly the unowned tables), `duplicate_casefold` and, for an archive from another engine, `length_exceeded`,
 * `nul_in_text` and `invalid_utf8` (detail `findings`: {code, table, column, id} each, plus a `reason` from REASONS
 * for some, at most 50 per code, and `truncated` when there were more). Names only: usernames,
 * table, column and setting names and integer row ids, never a value, token, hash or secret.
 */
final readonly class PreflightReport
{
    /** A value finding's reasons (allow-listed wherever a finding is shown). */
    public const REASONS = ['trailing_space', 'float_range', 'not_integer', 'not_number'];

    /**
     * @param list<array{id: string, ok: bool, detail: array}> $checks
     * @param array<string, ?string> $unownedTables archive table => the archive plugin that would own it (null: unknown)
     * @param list<string> $admins the archive's app admins (usernames)
     * @param list<string> $tokenUsers the archive's users with an API token or 2FA (usernames)
     * @param list<string> $credentialSettings credential-bearing settings set in the archive (names)
     * @param bool $noUsableAdmin the archive has no active admin with a local password
     * @param array<string, list<string>> $droppedColumns table => archive columns the target lacks
     * @param array{archive_id: string, created_at: int, kanboard_version: string, source_engine: string, includes_files: bool, files: int} $archive
     * @param array<string, list<string>> $singleColumns table => columns compared at single precision (a 4-byte float
     *     on either side; Decision 13, last clause)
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
        public array $singleColumns = [],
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
            'length_exceeded' => t('Every value fits its column here'),
            'nul_in_text' => t('No text value holds a NUL byte'),
            'invalid_utf8' => t('Every text value is valid UTF-8'),
            'files_in_webroot' => t('Attachments are not served by the web server'),
            'files_in_webroot_unknown' => t('Attachments are not served by the web server (could not check)'),
        ];
    }

    /**
     * Where a value check found something, one line per finding: "table.column, row id N", or without the id when
     * the row's key is not one integer (it may be a secret). Plain text: the caller escapes it.
     *
     * @param array{id: string, ok: bool, detail: array} $check
     * @return list<string>
     */
    public static function findingLines(array $check): array
    {
        $lines = [];
        foreach ($check['detail']['findings'] ?? [] as $f) {
            $where = $f['table'].'.'.$f['column'];
            $line = is_int($f['id']) ? t('%s, row id %d', $where, $f['id']) : t('%s, a row whose key is not shown', $where);
            $line .= match ($f['reason'] ?? null) {
                'trailing_space' => ' '.t('(ends in spaces this database would drop)'),
                'float_range' => ' '.t('(a number too large for this column, or not a number)'),
                'not_integer' => ' '.t('(not a whole number this column holds)'),
                'not_number' => ' '.t('(not a number, which this column needs)'),
                default => '',
            };
            $lines[] = $line;
        }
        if ($check['detail']['truncated'] ?? false) {
            $lines[] = t('(the first %d)', count($lines));
        }

        return $lines;
    }

    /**
     * Columns by table ("table: a, b"), one line per table: the single-precision columns of a restore or a move.
     * Plain text: the caller escapes it.
     *
     * @param array<string, list<string>> $columns
     * @return list<string>
     */
    public static function columnLines(array $columns): array
    {
        $lines = [];
        foreach ($columns as $table => $names) {
            $lines[] = $table.': '.implode(', ', array_map('strval', $names));
        }

        return $lines;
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
            'single_precision_columns' => $this->singleColumns,
        ];
    }
}
