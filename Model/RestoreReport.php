<?php
namespace Kanboard\Plugin\Lifeboat\Model;

/**
 * What a finished restore did (spec: Flows → Restore, step 8). The pre-flight's credential lists come along, so
 * the report can offer to rotate the global API and webhook tokens.
 */
final readonly class RestoreReport
{
    /**
     * @param int|string $archive the restored archive: its lifeboat_archives id, or "import"
     * @param list<string> $tables the tables whose rows were replaced, in insert order
     * @param list<string> $skippedTables the unowned tables the admin acknowledged
     * @param list<string> $warnings e.g. foreign_key_settings (MySQL session settings not put back after the
     *     commit), lease_not_released
     */
    public function __construct(
        public int|string $archive,
        public int $safetyArchiveId,
        public array $tables,
        public array $skippedTables,
        public int $filesRestored,
        public array $warnings,
        public PreflightReport $preflight,
    ) {
    }
}
