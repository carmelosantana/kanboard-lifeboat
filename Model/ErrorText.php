<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * The wording a person sees for each frozen error code. Pages never show an exception's own message (a
 * PDOException can carry row values) or its context, only this text. Plain text (Kanboard's e(), not t(), which
 * HTML-escapes): templates and flash messages escape it, and lifeboat.js shows the progress copy as textContent. Re-auth gets one message for every reason,
 * plus at most a "try again in 15 minutes" hint when throttled (Task 12 carry, ruling R27).
 *
 * Ruling R50: a move passes `op: move` and gets its own wording wherever the restore's would be wrong for it
 * (moveCode), and details() names the rows a refusal is about from allow-listed fields.
 *
 * Ruling R36: 0.1.0 has no log viewer, so a failure without its own wording shows the code its lifeboat_log row
 * carries (`database`, `error` or a code), and a setup I/O failure (archive_invalid {reason: io}) names
 * data/lifeboat/.
 */
final class ErrorText
{
    /** @param ?string $op `move` for a move's wording (ruling R50); null for the restore's and the others' */
    public static function of(\Throwable $e, ?string $op = null): string
    {
        if (!$e instanceof LifeboatException) {
            return $e instanceof \PDOException
                ? e('The database refused the operation (error code: database). Nothing else about the error is shown here.')
                : self::fallback('error');
        }

        return self::code($e->code(), ($op === null ? [] : ['op' => $op]) + $e->context());
    }

    /**
     * Ruling R50: the rows a refusal is about, one line each, built from allow-listed context fields only (table,
     * column, integer id, reason, read-order row, plugin, engine; each an identifier or an integer), never a value
     * or any other key. Value findings read as the restore's pre-flight lists them. Empty for anything else.
     *
     * @return list<string> plain text (templates and the CLI escape it)
     */
    public static function details(\Throwable $e): array
    {
        if (!$e instanceof LifeboatException) {
            return [];
        }
        $c = $e->context();
        $name = static fn ($v): ?string => is_string($v) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $v) === 1 ? $v : null;
        if (is_array($c['findings'] ?? null)) {
            $findings = [];
            foreach ($c['findings'] as $f) {
                $table = $name($f['table'] ?? null);
                $column = $name($f['column'] ?? null);
                if ($table === null || $column === null) {
                    continue;
                }
                $reason = in_array($f['reason'] ?? null, PreflightReport::REASONS, true) ? ['reason' => $f['reason']] : [];
                $findings[] = ['table' => $table, 'column' => $column, 'id' => is_int($f['id'] ?? null) ? $f['id'] : null] + $reason;
            }

            return PreflightReport::findingLines(['detail' => ['findings' => $findings, 'truncated' => ($c['truncated'] ?? false) === true]]);
        }
        if ($e->code() === 'table_unowned') {
            $plugin = $name($c['plugin'] ?? null);
            $engine = in_array($c['engine'] ?? null, ['sqlite', 'mysql', 'postgres'], true) ? $c['engine'] : null;
            if ($plugin !== null && $engine !== null) {
                return [e('%s has no schema for %s', $plugin, $engine)];
            }
            // Ruling R51: the source tables no installed plugin owns, one per line.
            if (is_array($c['tables'] ?? null)) {
                return array_values(array_filter(array_map($name, $c['tables'])));
            }
        }
        if ($e->code() === 'archive_invalid') {
            // Final review M2: the plugin whose schema file the builder would not load (none: Kanboard's own).
            $plugin = $name($c['plugin'] ?? null);

            return $plugin === null ? [] : [$plugin];
        }
        if ($e->code() === 'fk_cycle' && is_array($c['tables'] ?? null)) {
            $tables = array_values(array_filter(array_map($name, $c['tables'])));

            return $tables === [] ? [] : [implode(', ', $tables)];
        }
        $table = $name($c['table'] ?? null);
        if ($table === null) {
            return [];
        }
        if (is_array($c['columns'] ?? null) && is_int($c['row'] ?? null)) {
            $columns = array_values(array_filter(array_map($name, $c['columns'])));

            return $columns === []
                ? [e('%s, row %d in read order', $table, $c['row'])]
                : [e('%s (%s), row %d in read order', $table, implode(', ', $columns), $c['row'])];
        }
        if (is_int($c['id'] ?? null)) {
            return [e('%s, row id %d', $table, $c['id'])];
        }
        if (is_int($c['row'] ?? null)) {
            return [e('%s, row %d in read order', $table, $c['row'])];
        }

        return [$table];
    }

    public static function code(string $code, array $context = []): string
    {
        if (($context['op'] ?? null) === 'move' && ($move = self::moveCode($code, $context)) !== null) {
            return $move;
        }
        if (($context['op'] ?? null) === 'backup' && $code === 'invalid_utf8') {
            // A backup reads the live database: there is no archive and no pre-flight to point at, only the row.
            $table = is_string($context['table'] ?? null) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $context['table']) === 1
                ? $context['table'] : null;

            return $table !== null && is_int($context['row'] ?? null)
                ? e('A text value in the current database is not valid UTF-8, so it cannot be backed up as it is: table %s, row %d in read order. No backup was made.', $table, $context['row'])
                : e('A text value in the current database is not valid UTF-8, so it cannot be backed up as it is. No backup was made.');
        }

        return match ($code) {
            'archive_invalid' => match (true) {
                in_array($context['where'] ?? null, ['lifeboat', 'tmp'], true) => e('Lifeboat cannot create or write its directory, data/lifeboat/. Check that it exists and that the web server\'s user owns it and can write to it.'),
                ($context['reason'] ?? null) === 'files_dir' => e('The attachments directory is missing or cannot be read, and the database names files in it. Fix FILES_DIR, or back up without attachments.'),
                ($context['reason'] ?? null) === 'io' => e('A file could not be read or written. Check the free disk space, and that the web server\'s user can write to data/lifeboat/ and to the attachments directory.'),
                default => e('The archive is damaged, incomplete or not a Lifeboat archive.'),
            },
            'decrypt_failed' => e('The archive could not be decrypted with that key or passphrase.'),
            'key_missing' => e('This archive needs its key: enter the passphrase it was made with, or the instance key of the Kanboard that made it.'),
            'version_mismatch' => e('The archive was made by another Kanboard version, so it cannot be restored here.'),
            'plugin_version_mismatch' => e('A plugin with its own tables is installed here at another version than in the archive.'),
            'table_unowned' => e('The archive has tables no installed plugin owns. Tick each one to skip it.'),
            'length_exceeded' => e('A value in the archive does not fit its column in this database (too long, or not a number the column holds), and Lifeboat never shortens or converts one. The pre-flight lists the table, column and row id. Nothing was changed.'),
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
            'web_restore_disabled' => e('Restore from the web is turned off on this instance. Use the command line: ./cli lifeboat:restore'),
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
                'data' => e('There is not enough free disk space in data/ for the new SQLite database file.'),
                default => e('There is not enough free disk space.'),
            },
            'destination_refused' => ($context['reason'] ?? null) === 'served'
                ? e('No backup was made: the web server hands out files from data/lifeboat/, where the archives and their key are kept. Block web access to the data directory, then try again.')
                : e('That destination address is not allowed.'),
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
     * Ruling R50: a move's own wording where the restore's would speak of an archive, a pre-flight list, boxes to
     * tick or the restore. Null: the code reads the same for both.
     */
    private static function moveCode(string $code, array $context): ?string
    {
        return match ($code) {
            // Final review M2: the schema builder's refusals (TargetSchemaBuilder), not a damaged archive.
            'archive_invalid' => match ($context['reason'] ?? null) {
                'cache copy changed' => e('A schema file in Lifeboat\'s cache (data/lifeboat/schema-cache/) no longer matches what Lifeboat wrote. Delete that folder and try again; Lifeboat writes it anew. Nothing was copied.'),
                'unexpected statement', 'plugin require', 'cache copy is a link' => e('A schema file Lifeboat builds the target from (Kanboard\'s, or the plugin\'s listed below) holds a statement Lifeboat does not load. Nothing was copied.'),
                'pdo_errmode' => e('The target connection does not report database errors, so Lifeboat will not build on it. Nothing was copied.'),
                default => null,
            },
            'length_exceeded' => e('A value in the current database does not fit its column in the target database (too long, or not a number the column holds), and Lifeboat never shortens or converts one. The rows are listed below. Nothing was copied.'),
            'nul_in_text' => e('A text value in the current database holds a NUL byte, which the target database cannot store, and Lifeboat never removes one. The rows are listed below. Nothing was copied.'),
            'invalid_utf8' => e('A text value in the current database is not valid UTF-8, so it cannot be copied as it is. The rows are listed below. Nothing was copied.'),
            'duplicate_casefold' => e('Two values in the current database differ only by letter case, and the target database treats them as the same. The row is listed below. Nothing was copied.'),
            'table_unowned' => isset($context['plugin'])
                ? e('An installed plugin with its own tables has no schema for the target engine, so the move cannot build its tables there. Nothing was written.')
                // Ruling R51: a leftover table (its plugin removed); there is no skip in this version.
                : e('The current database has a table no installed plugin owns (listed below), so the move cannot build it on the target. Drop the leftover table from the current database, or reinstall its plugin, then try again. Nothing was copied.'),
            'verify_failed' => e('The copied data did not match the current database, so the copy was rolled back.'),
            'fk_cycle' => e('The database\'s foreign keys form a cycle the target database cannot load.'),
            'requests_running' => e('Other requests were still running after 30 seconds, so the move stopped before copying anything. Stop queue workers (./cli worker) and close long-running pages (such as a chat stream), then try again.'),
            'web_restore_disabled' => e('Moving the database from the web is turned off on this instance. Use the command line: ./cli lifeboat:migrate'),
            default => null,
        };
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

    /** A lease that could not be released after a restore or a move: Kanboard stays in maintenance until it is cleared. */
    public static function leaseHeld(): string
    {
        return e('Kanboard is still in maintenance: clear it with your unlock code on the maintenance page, or ./cli lifeboat:unlock.');
    }

    /** The CLI-only hint for a user with no password or 2FA to re-authenticate with (spec Decision 15). */
    public static function cliOnly(): string
    {
        return e('Your account has no local password or two-factor code to confirm your identity with, so this is available from the command line only.');
    }
}
