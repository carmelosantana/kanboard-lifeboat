<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * The wording a person sees for each frozen error code. Pages never show an exception's own message (a
 * PDOException can carry row values) or its context, only this text. Re-auth gets one message for every reason,
 * plus at most a "try again in 15 minutes" hint when throttled (Task 12 carry, ruling R27).
 */
final class ErrorText
{
    public static function of(\Throwable $e): string
    {
        if (!$e instanceof LifeboatException) {
            return $e instanceof \PDOException
                ? t('The database refused the operation. Nothing about the error is shown here; the Lifeboat log has its code.')
                : t('The operation failed. The Lifeboat log has its code.');
        }

        return self::code($e->code(), $e->context());
    }

    public static function code(string $code, array $context = []): string
    {
        return match ($code) {
            'archive_invalid' => t('The archive is damaged, incomplete or not a Lifeboat archive.'),
            'decrypt_failed' => t('The archive could not be decrypted with that key or passphrase.'),
            'key_missing' => t('This archive needs its key: enter the passphrase it was made with, or the instance key of the Kanboard that made it.'),
            'version_mismatch' => t('The archive was made by another Kanboard version or database engine, so it cannot be restored here.'),
            'plugin_version_mismatch' => t('A plugin with its own tables is installed here at another version than in the archive.'),
            'table_unowned' => t('The archive has tables no installed plugin owns. Tick each one to skip it.'),
            'length_exceeded' => t('A value in the archive is longer than the target column allows.'),
            'nul_in_text' => t('A text value in the archive holds a NUL byte, which the target database refuses.'),
            'invalid_utf8' => t('A text value in the archive is not valid UTF-8.'),
            'duplicate_casefold' => t('Two values in the archive differ only by letter case, and the target database treats them as the same.'),
            'fk_cycle' => t('The archive\'s foreign keys form a cycle this database cannot load.'),
            'verify_failed' => t('The copied data did not match the archive, so the restore was rolled back.'),
            'lease_held' => t('Another backup, restore or move is running. Try again when it has finished.'),
            'reauth_required' => ($context['reason'] ?? null) === 'throttled'
                ? t('Your identity could not be confirmed. Too many attempts: try again in 15 minutes.')
                : t('Your identity could not be confirmed.'),
            'web_restore_disabled' => t('Restore from the web is turned off on this instance. Use the command line: ./cli lifeboat:restore'),
            'target_is_source' => t('The target database is the database Kanboard is using now.'),
            'target_not_empty' => t('The target database already has tables.'),
            'disk_space' => match ($context['where'] ?? null) {
                'tmp' => t('There is not enough free disk space for Lifeboat\'s temporary files (data/lifeboat/tmp).'),
                'out', 'archives' => t('There is not enough free disk space for the archive (data/lifeboat/archives).'),
                default => t('There is not enough free disk space.'),
            },
            'destination_refused' => t('That destination address is not allowed.'),
            'protocol_unavailable' => t('This server\'s curl cannot use that protocol.'),
            'unencrypted_untrusted' => t('That file is not an encrypted Lifeboat archive (.lbx). An unencrypted archive can only be restored from the command line.'),
            default => t('The operation failed. The Lifeboat log has its code.'),
        };
    }

    /** The CLI-only hint for a user with no password or 2FA to re-authenticate with (spec Decision 15). */
    public static function cliOnly(): string
    {
        return t('Your account has no local password or two-factor code to confirm your identity with, so this is available from the command line only.');
    }
}
