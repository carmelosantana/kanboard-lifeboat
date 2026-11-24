<?php
namespace Kanboard\Plugin\Lifeboat\Core;

/**
 * Which tables an archive holds (spec Decision 14). Lifeboat's own tables all start with `lifeboat_`: a backup
 * exports them (an archive is complete), a restore never deletes or inserts them, a move copies them minus the
 * lease.
 */
final class Policy
{
    /** Never in an archive and never copied: migration state, and every session and login token. */
    public const NEVER_COPIED = ['schema_version', 'plugin_schema_versions', 'sessions', 'remember_me'];

    public const LEASE_TABLE = 'lifeboat_lease';

    private const OWN_PREFIX = 'lifeboat_';

    public static function isOwnTable(string $t): bool
    {
        return str_starts_with($t, self::OWN_PREFIX);
    }
}
