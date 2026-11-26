<?php
namespace Kanboard\Plugin\Lifeboat\Model;

/**
 * What a finished move did (spec: Flows → Move, steps 3–5): the copied tables, how long it took, and the config
 * lines the admin sets to switch (the password always as `<password>`). The source is left as it was; rollback is
 * not switching.
 *
 * A move that fails throws instead, and the target database is left as it is: Lifeboat never drops anything there.
 * When the failure came after the target's schema was built (the `target` entry of the failure detail is
 * `left_as_is`), the admin points the next attempt at an empty database again.
 */
final readonly class MoveReport
{
    /**
     * @param list<string> $tables the tables copied, in insert order
     * @param float $elapsedSeconds from the start of the run to the verified commit
     * @param array{config: list<string>, env: list<string>} $configLines ConfigLines::for() of the target
     * @param list<string> $warnings e.g. foreign_key_settings (MySQL session settings not put back after the commit),
     *     lease_not_released
     * @param PreflightReport $preflight the value checks run against the built target (single-precision columns listed)
     */
    public function __construct(
        public string $sourceEngine,
        public string $targetEngine,
        public array $tables,
        public float $elapsedSeconds,
        public array $configLines,
        public array $warnings,
        public bool $leased,
        public PreflightReport $preflight,
    ) {
    }
}
