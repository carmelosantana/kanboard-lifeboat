<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * The wording a person sees for each frozen error code. Pages never show an exception's own message (a
 * PDOException can carry row values) or its context, only this text. Plain text (Kanboard's e(), not t(), which
 * HTML-escapes): templates and flash messages escape it, and lifeboat.js shows the progress copy as textContent. Re-auth gets one message for every reason,
 * plus at most a "try again in 15 minutes" hint when throttled (Task 12 carry, ruling R27).
 *
 * Ruling R36: 0.1.0 has no log viewer, so a failure without its own wording shows the code its lifeboat_log row
 * carries (`database`, `error` or a code), and a setup I/O failure (archive_invalid {reason: io}) names
 * data/lifeboat/.
 */
final class ErrorText
{
    public static function of(\Throwable $e): string
    {
        if (!$e instanceof LifeboatException) {
            return $e instanceof \PDOException
                ? e('The database refused the operation (error code: database). Nothing else about the error is shown here.')
                : self::fallback('error');
        }

        return self::code($e->code(), $e->context());
    }

    public static function code(string $code, array $context = []): string
    {
        return match ($code) {
            'archive_invalid' => match (true) {
                in_array($context['where'] ?? null, ['lifeboat', 'tmp'], true) => e('Lifeboat cannot create or write its directory, data/lifeboat/. Check that it exists and that the web server\'s user owns it and can write to it.'),
                ($context['reason'] ?? null) === 'io' => e('A file could not be read or written. Check the free disk space, and that the web server\'s user can write to data/lifeboat/ and to the attachments directory.'),
                default => e('The archive is damaged, incomplete or not a Lifeboat archive.'),
            },
            'decrypt_failed' => e('The archive could not be decrypted with that key or passphrase.'),
            'key_missing' => e('This archive needs its key: enter the passphrase it was made with, or the instance key of the Kanboard that made it.'),
            'version_mismatch' => e('The archive was made by another Kanboard version, so it cannot be restored here.'),
            'plugin_version_mismatch' => e('A plugin with its own tables is installed here at another version than in the archive.'),
            'table_unowned' => e('The archive has tables no installed plugin owns. Tick each one to skip it.'),
            'length_exceeded' => e('A value in the archive is longer than its column allows in this database, and Lifeboat never shortens one. The pre-flight lists the table, column and row id. Nothing was changed.'),
            'nul_in_text' => e('A text value in the archive holds a NUL byte, which this database cannot store, and Lifeboat never removes one. The pre-flight lists the table, column and row id. Nothing was changed.'),
            'invalid_utf8' => e('A text value in the archive is not valid UTF-8. The pre-flight lists the table, column and row id. Nothing was changed.'),
            'duplicate_casefold' => e('Two values in the archive differ only by letter case, and the target database treats them as the same.'),
            'fk_cycle' => e('The archive\'s foreign keys form a cycle this database cannot load.'),
            'verify_failed' => e('The copied data did not match the archive, so the restore was rolled back.'),
            'lease_held' => e('Another backup, restore or move is running. Try again when it has finished.'),
            'requests_running' => e('Other requests were still running after 30 seconds, so the restore stopped before changing anything. Stop queue workers (./cli worker) and close long-running pages (such as a chat stream), then try again.'),
            'reauth_required' => ($context['reason'] ?? null) === 'throttled'
                ? e('Your identity could not be confirmed. Too many attempts: try again in 15 minutes.')
                : e('Your identity could not be confirmed.'),
            'web_restore_disabled' => ($context['op'] ?? null) === 'move'
                ? e('Moving the database from the web is turned off on this instance. Use the command line: ./cli lifeboat:migrate')
                : e('Restore from the web is turned off on this instance. Use the command line: ./cli lifeboat:restore'),
            'target_is_source' => ($context['reason'] ?? null) === 'identity_changed'
                ? e('The target database is not the one you confirmed. Check the connection and confirm the target again.')
                : e('The target database is the database Kanboard is using now.'),
            'target_not_empty' => ($context['reason'] ?? null) === 'file'
                ? e('The target file already exists and is not empty (or is a link or a folder). Choose a new file name.')
                : e('The target database already has tables. Point the move at an empty database.'),
            'target_unreachable' => e('Lifeboat could not connect to the target database. Check the host, port, database name, user and password. Nothing else about the error is shown here.'),
            'disk_space' => match ($context['where'] ?? null) {
                'tmp' => e('There is not enough free disk space for Lifeboat\'s temporary files (data/lifeboat/tmp).'),
                'out', 'archives' => e('There is not enough free disk space for the archive (data/lifeboat/archives).'),
                default => e('There is not enough free disk space.'),
            },
            'destination_refused' => e('That destination address is not allowed.'),
            'protocol_unavailable' => e('This server\'s curl cannot use that protocol.'),
            'unencrypted_untrusted' => e('That file is not an encrypted Lifeboat archive (.lbx). An unencrypted archive can only be restored from the command line.'),
            default => self::fallback($code),
        };
    }

    private static function fallback(string $code): string
    {
        return e('The operation failed (error code: %s).', preg_match('/^[a-z_]{1,40}$/D', $code) ? $code : 'error');
    }

    /**
     * A move target's settings that are not a target's (MoveService::settingsFrom, Connection's checks): one
     * wording for every case, since the checks' own messages are not for the page.
     */
    public static function moveSettings(): string
    {
        return e('The connection settings are not valid. For MySQL or Postgres: a host name or IP address, a port in digits, and a database name and user without spaces, quotes, backslashes, "=" or ";" (SSL files are for MySQL only, on the command line). For SQLite: a file name such as kanboard-new.sqlite.');
    }

    /** What a failed move left on the target (MoveService's target_state). */
    public static function targetState(string $state): string
    {
        return match ($state) {
            'created_empty' => e('The target file was created and is still empty; the next attempt can use it.'),
            'left_as_is' => e('The target database is left as it is, with its tables built: empty it, or choose a new database or file name, before the next attempt.'),
            default => e('The target database was not changed.'),
        };
    }

    /** The CLI-only hint for a user with no password or 2FA to re-authenticate with (spec Decision 15). */
    public static function cliOnly(): string
    {
        return e('Your account has no local password or two-factor code to confirm your identity with, so this is available from the command line only.');
    }
}
