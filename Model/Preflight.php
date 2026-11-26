<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Copy\CopyPlan;
use Kanboard\Plugin\Lifeboat\Core\Copy\ValueChecks;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Core\Policy;

/**
 * The read-only restore pre-flight (spec: Flows → Restore, step 1; Decision 6). It runs on an archive that has
 * already decrypted and opened, and writes nothing.
 *
 * - Version gate (thrown at once): the archive's Kanboard version must equal the target's (version_mismatch), and
 *   each archive plugin with tables that the target has installed must be at the archive's version
 *   (plugin_version_mismatch; names compared case-insensitively). Lifeboat itself is exempt: its tables are never
 *   restored. An archive plugin the target lacks is not a mismatch: its tables show up as unowned. An archive
 *   from another engine passes the same two gates; per-engine schema numbers are never compared (Decision 6).
 * - table_unowned (blocking until acknowledged exactly): archive tables the target lacks, each with the archive
 *   plugin that would own it when that can be told (a missing plugin whose lowercase name prefixes the table, or
 *   the only missing plugin with tables), else null.
 * - Who gets control: the archive's app admins, its users with an API token or 2FA and its credential-bearing
 *   settings (api_token, webhook_token), by name only. no_usable_admin (warning) when no admin is active,
 *   non-LDAP and has a local password.
 * - duplicate_casefold (blocking, MySQL target only): unique columns (and the primary key) whose archive values
 *   collide once MySQL folds case and trailing spaces. mb_strtolower approximates utf8mb4_unicode_ci, which also
 *   folds accents: an accent-only collision is not caught here (the copy itself would then fail and roll back).
 * - Cross-engine only (the archive's source engine is not the target's): every planned table's archive rows go
 *   through ValueChecks before anything is written (Decision 13). length_exceeded, invalid_utf8 and, on a Postgres
 *   target, nul_in_text are each a check (blocking), whose detail lists up to ValueChecks::LIMIT findings
 *   {code, table, column, id}: never a value, and the id only for an integer key. Columns the target lacks are
 *   dropped, not scanned, and listed in the report (ruling R35).
 * - disk_space: free space under tmp/ must be twice the archive size (the plaintext copy plus staging); thrown by
 *   diskSpace(), which the restore runs before it decrypts.
 * - files_in_webroot (warning): realpath(FILES_DIR) lies inside the Kanboard root and the exposure probe (ruling
 *   R4: wired by Task 13) answers true. A probe that could not tell (null) gives files_in_webroot_unknown
 *   (warning) instead. Without a probe there is no such check.
 */
final class Preflight
{
    public const CREDENTIAL_SETTINGS = ['api_token', 'webhook_token'];
    private const ADMIN_ROLE = 'app-admin';

    /** @var \Closure(string): iterable<array<string, int|string|null>> */
    private readonly \Closure $rowsFor;
    /** @var ?\Closure(): ?bool */
    private readonly ?\Closure $exposed;

    /**
     * @param callable(string): iterable<array<string, int|string|null>> $rowsFor the archive's rows of a table
     * @param ?callable(): ?bool $exposed true when a file under FILES_DIR is served over HTTP, false when it is not,
     *     null when that could not be checked (ExposureCheck, Task 13)
     * @param ?array{id: string, ok: bool, detail: array} $diskCheck the diskSpace() row, listed first when given
     */
    public function __construct(callable $rowsFor, ?callable $exposed = null, private readonly ?array $diskCheck = null)
    {
        $this->rowsFor = \Closure::fromCallable($rowsFor);
        $this->exposed = $exposed === null ? null : \Closure::fromCallable($exposed);
    }

    /**
     * Free bytes under $dir must be at least twice $archiveBytes: decrypting writes a plaintext copy to tmp/ and
     * attachments are staged there too. Unknown free space (false) does not refuse.
     *
     * @param ?callable(string): (int|float|false) $freeBytes disk_free_space() unless a test says otherwise
     * @return array{id: string, ok: bool, detail: array}
     * @throws LifeboatException disk_space {where: tmp, need}
     */
    public static function diskSpace(int $archiveBytes, string $dir, ?callable $freeBytes = null): array
    {
        $need = 2 * max(0, $archiveBytes);
        $free = $freeBytes === null ? @disk_free_space($dir) : $freeBytes($dir);
        if ($free !== false && $free < $need) {
            throw new LifeboatException('disk_space', ['where' => 'tmp', 'need' => $need]);
        }

        return ['id' => 'disk_space', 'ok' => true, 'detail' => ['need' => $need]];
    }

    /**
     * @param bool $crossEngine the archive comes from another engine than the target's: the value scan runs
     * @throws LifeboatException version_mismatch, plugin_version_mismatch; fk_cycle and archive_invalid from the
     *     copy plan
     */
    public function run(Manifest $m, Introspector $target, Environment $env, bool $crossEngine): PreflightReport
    {
        $checks = $this->diskCheck === null ? [] : [$this->diskCheck];
        if ($m->kanboardVersion !== $env->kanboardVersion()) {
            throw new LifeboatException('version_mismatch', ['archive' => $m->kanboardVersion, 'target' => $env->kanboardVersion()]);
        }
        $checks[] = ['id' => 'version', 'ok' => true, 'detail' => ['archive' => $m->kanboardVersion, 'target' => $env->kanboardVersion()]];
        $checks[] = ['id' => 'plugin_versions', 'ok' => true, 'detail' => ['plugins' => $this->pluginGate($m, $env)]];

        $unowned = $this->unowned($m, $target, $env);
        $checks[] = ['id' => 'table_unowned', 'ok' => $unowned === [], 'detail' => ['tables' => array_keys($unowned)]];
        $plan = CopyPlan::forTarget($target, $m, array_keys($unowned));

        [$admins, $tokenUsers, $noUsableAdmin] = $this->users($m);
        $checks[] = ['id' => 'no_usable_admin', 'ok' => !$noUsableAdmin, 'detail' => ['level' => 'warning']];
        $credentials = $this->credentialSettings($m);

        if ($env->driver() === 'mysql') {
            $checks[] = $this->caseFold($plan);
        }
        if ($crossEngine) {
            array_push($checks, ...$this->values($plan, $env->driver(), ValueChecks::mayHoldCharPadding($m)));
        }
        if ($this->exposed !== null && self::inside($env->filesDir(), $env->rootDir())) {
            $exposed = ($this->exposed)();
            $checks[] = $exposed === null
                ? ['id' => 'files_in_webroot_unknown', 'ok' => false, 'detail' => ['level' => 'warning']]
                : ['id' => 'files_in_webroot', 'ok' => !$exposed, 'detail' => ['level' => 'warning']];
        }

        return new PreflightReport($checks, $unowned, $admins, $tokenUsers, $credentials, $noUsableAdmin, $plan->droppedColumns, [
            'archive_id' => $m->archiveId,
            'created_at' => $m->createdAt,
            'kanboard_version' => $m->kanboardVersion,
            'source_engine' => $m->sourceEngine,
            'includes_files' => $m->includesFiles,
            'files' => count($m->files),
        ], self::singleColumns($plan));
    }

    /**
     * The move's pre-flight (spec: Flows → Move, step 3: "the same pre-flight"), against the built target before any
     * row is written: MySQL case folding and the value scan, whatever the engines. The version gates and the
     * archive's admins are a restore's: a move copies the running Kanboard's own data. Rows from a live source
     * never carry Postgres CHAR padding (the Normaliser trims it), so the trailing_space exception is off.
     */
    public function forMove(Manifest $m, CopyPlan $plan, string $targetEngine): PreflightReport
    {
        $checks = $this->diskCheck === null ? [] : [$this->diskCheck];
        if ($targetEngine === 'mysql') {
            $checks[] = $this->caseFold($plan);
        }
        array_push($checks, ...$this->values($plan, $targetEngine, false));

        return new PreflightReport($checks, [], [], [], [], false, $plan->droppedColumns, [
            'archive_id' => $m->archiveId,
            'created_at' => $m->createdAt,
            'kanboard_version' => $m->kanboardVersion,
            'source_engine' => $m->sourceEngine,
            'includes_files' => false,
            'files' => 0,
        ], self::singleColumns($plan));
    }

    /** @return array<string, list<string>> table => planned columns compared at single precision */
    private static function singleColumns(CopyPlan $plan): array
    {
        $single = [];
        foreach ($plan->floatPrecision as $table => $columns) {
            $names = array_keys(array_filter($columns, fn (string $p) => $p === 'single'));
            if ($names !== []) {
                $single[$table] = $names;
            }
        }

        return $single;
    }

    /** @return list<string> the archive plugins with tables that were checked against the target */
    private function pluginGate(Manifest $m, Environment $env): array
    {
        $installed = [];
        foreach ($env->plugins() as $p) {
            $installed[strtolower($p['name'])] = $p['version'];
        }
        $checked = [];
        foreach ($m->plugins as $p) {
            $key = strtolower($p['name']);
            if (!$p['has_tables'] || $key === 'lifeboat' || !isset($installed[$key])) {
                continue;
            }
            if ($installed[$key] !== $p['version']) {
                throw new LifeboatException('plugin_version_mismatch', ['plugin' => $p['name'], 'archive' => $p['version'], 'target' => $installed[$key]]);
            }
            $checked[] = $p['name'];
        }

        return $checked;
    }

    /** @return array<string, ?string> archive tables the target lacks => the plugin that would own each */
    private function unowned(Manifest $m, Introspector $target, Environment $env): array
    {
        $have = array_flip($target->tables());
        $installed = array_flip(array_map(fn ($p) => strtolower($p['name']), $env->plugins()));
        $missing = [];
        foreach ($m->plugins as $p) {
            if ($p['has_tables'] && !isset($installed[strtolower($p['name'])])) {
                $missing[] = $p['name'];
            }
        }
        $unowned = [];
        foreach ($m->tables as $t) {
            $name = $t['name'];
            if (isset($have[$name]) || in_array($name, Policy::NEVER_COPIED, true) || Policy::isOwnTable($name)) {
                continue;
            }
            $owner = null;
            foreach ($missing as $plugin) {
                if (str_starts_with(str_replace('_', '', $name), strtolower($plugin))) {
                    $owner = $plugin;
                    break;
                }
            }
            $unowned[$name] = $owner ?? (count($missing) === 1 ? $missing[0] : null);
        }
        ksort($unowned, SORT_STRING);

        return $unowned;
    }

    /** @return array{0: list<string>, 1: list<string>, 2: bool} admins, token or 2FA users, no usable admin */
    private function users(Manifest $m): array
    {
        $admins = [];
        $tokenUsers = [];
        $usable = false;
        if ($m->table('users') !== null) {
            foreach (($this->rowsFor)('users') as $u) {
                $name = (string) ($u['username'] ?? '');
                $isAdmin = ($u['role'] ?? null) === self::ADMIN_ROLE;
                if ($isAdmin) {
                    $admins[] = $name;
                    $usable = $usable || ((int) ($u['is_active'] ?? 1) === 1 && (int) ($u['is_ldap_user'] ?? 0) === 0 && (string) ($u['password'] ?? '') !== '');
                }
                if ((string) ($u['api_access_token'] ?? '') !== '' || (int) ($u['twofactor_activated'] ?? 0) === 1) {
                    $tokenUsers[] = $name;
                }
            }
        }
        sort($admins, SORT_STRING);
        sort($tokenUsers, SORT_STRING);

        return [$admins, $tokenUsers, !$usable];
    }

    /** @return list<string> */
    private function credentialSettings(Manifest $m): array
    {
        $found = [];
        if ($m->table('settings') !== null) {
            foreach (($this->rowsFor)('settings') as $s) {
                $option = $s['option'] ?? null;
                if (in_array($option, self::CREDENTIAL_SETTINGS, true) && (string) ($s['value'] ?? '') !== '') {
                    $found[] = $option;
                }
            }
        }
        sort($found, SORT_STRING);

        return array_values(array_unique($found));
    }

    /**
     * The first unique key (primary key included) of a planned table whose archive values collide under MySQL's
     * case and trailing-space folding. A key with a NULL part never collides (unique indexes allow many NULLs).
     *
     * @return array{id: string, ok: bool, detail: array}
     */
    private function caseFold(CopyPlan $plan): array
    {
        foreach ($plan->tables as $table) {
            $info = $plan->info[$table];
            $keys = $info->uniqueColumns;
            if ($info->primaryKey !== []) {
                $keys[] = $info->primaryKey;
            }
            $keys = array_values(array_filter($keys, fn (array $cols) => array_diff($cols, $plan->columns[$table]) === []));
            if ($keys === []) {
                continue;
            }
            $seen = array_fill(0, count($keys), []);
            $ordinal = 0;
            foreach (($this->rowsFor)($table) as $row) {
                $ordinal++;
                foreach ($keys as $k => $cols) {
                    $parts = [];
                    foreach ($cols as $c) {
                        $v = $row[$c] ?? null;
                        if ($v === null) {
                            continue 2;
                        }
                        $parts[] = is_string($v) ? mb_strtolower(rtrim($v, ' '), 'UTF-8') : (string) $v;
                    }
                    $folded = implode("\x00", $parts);
                    if (isset($seen[$k][$folded])) {
                        return ['id' => 'duplicate_casefold', 'ok' => false, 'detail' => ['table' => $table, 'columns' => $cols, 'row' => $ordinal]];
                    }
                    $seen[$k][$folded] = true;
                }
            }
        }

        return ['id' => 'duplicate_casefold', 'ok' => true, 'detail' => []];
    }

    /**
     * The cross-engine value scan over every planned table: one check per code the target can raise, each listing
     * at most ValueChecks::LIMIT findings, with `truncated` true when there were more.
     *
     * @return list<array{id: string, ok: bool, detail: array}>
     */
    private function values(CopyPlan $plan, string $engine, bool $charPadding): array
    {
        $codes = $engine === 'postgres' ? ['length_exceeded', 'nul_in_text', 'invalid_utf8'] : ['length_exceeded', 'invalid_utf8'];
        $found = array_fill_keys($codes, []);
        $truncated = array_fill_keys($codes, false);
        foreach ($plan->tables as $table) {
            // One more than the list keeps, so a cut-off list is told from one of exactly LIMIT.
            foreach (ValueChecks::scan($plan->info[$table], ($this->rowsFor)($table), $engine, $charPadding, ValueChecks::LIMIT + 1) as $finding) {
                if (count($found[$finding['code']]) < ValueChecks::LIMIT) {
                    $found[$finding['code']][] = $finding;
                } else {
                    $truncated[$finding['code']] = true;
                }
            }
        }
        $checks = [];
        foreach ($found as $code => $findings) {
            $checks[] = ['id' => $code, 'ok' => $findings === [], 'detail' => $findings === [] ? [] : ['findings' => $findings, 'truncated' => $truncated[$code]]];
        }

        return $checks;
    }

    private static function inside(string $dir, string $root): bool
    {
        $dir = realpath($dir);
        $root = realpath($root);

        return $dir !== false && $root !== false && ($dir === $root || str_starts_with($dir, rtrim($root, '/').'/'));
    }
}
