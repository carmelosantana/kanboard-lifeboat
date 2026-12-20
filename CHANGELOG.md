# Changelog

## 0.4.2 — 2026-12-20

- While a backup made from the Backups page runs, a spinner and the current step now show beside the Create
  backup button: preparing, exporting the database, adding the attachments, encrypting, storing. They replace the
  one-item step list that appeared under the form and was gone when the backup finished. A failed or stopped
  backup swaps the spinner for a cross on the step it stopped at and keeps its message under the form.

## 0.4.1 — 2026-12-20

- Run archive and schema cleanup tests on PHP builds without GLOB_BRACE, including Alpine.
- No change to plugin behavior.

## 0.4.0 — 2026-12-19

- Agents can work with backups through McpServer 0.7.0: read stats, list backups, create one, check that one would
  restore, and follow the run. App admins only, on `/mcp/admin`. Restoring stays with a person: the agent gets a link
  to the Restore page with the backup selected.
- Backups made by agents have their own retention: the newest 3 are kept, and they never push out a backup a person
  made.
- A web backup that includes attachments is refused when the database names attachments but their directory is
  missing. It used to leave them out without saying so. The command line already refused.

## 0.3.5 — 2026-12-15

- Run re-authentication tests with both the legacy OTP library and Kanboard’s built-in TOTP helper.

## 0.3.4 — 2026-12-11

- Backups failed when a plugin had a SQLite full-text index (Primer, AgentChat): the index's shadow tables are no longer treated as data.
- A failed backup names the table and row instead of pointing at a restore archive.
- Settings entries read **Lifeboat · Backups**, **Lifeboat · Restore** and so on.
- Removed a PHP 8.5 deprecation (`curl_close`).

## 0.3.3 — 2026-12-10

- The Backups page follows a web backup to its end again. Since 0.3.2 every backup made from the page ended with
  "This page lost contact with Kanboard" a few seconds in, although the backup carried on and finished: the page
  looked for the status address on the step list, and the Backups page had it on the form, so it asked a wrong
  address and never got an answer it could read.
- A restore no longer runs out of PHP's memory, or past MySQL's `max_allowed_packet`, on tables with large rows
  (long comments, activity, pages). Rows are inserted about 4 MB at a time instead of 500 rows at a time; a
  restore of a production archive died at the 128 MB limit and then at the 16 MB packet limit.
- A failed status check no longer ends the following at once. A check that fails (a proxy's 502 or 504, a dropped
  connection, no answer in 20 seconds) is tried again, each wait longer than the last. After three in a row the
  Backups page says it lost contact, with the HTTP code when there is one, and keeps trying: it carries on when
  Kanboard answers again and reloads when the backup is done. The restore and move progress pages try again too,
  and still stop at once when the answer says the session has ended.

## 0.3.2 — 2026-12-09

- A backup no longer runs out of PHP's memory on a database with wide rows (long comments, large pages). Rows are
  read in pages of about 8 MB instead of 1000 rows at a time; a production backup died at the 128 MB limit.
- A backup made from the web no longer fails silently on a host that cuts long requests (nginx after 60 s,
  Cloudflare after 100 s). On PHP-FPM or LiteSpeed the page gets its answer as soon as the backup starts, and the
  backup carries on. The page follows its progress and reloads when it is done. If it fails, the page shows why;
  if the host stops it part-way, the page says so.
- A web backup that outlasts the page no longer writes a stale session at the end, which could make the next form
  fail its CSRF check.

## 0.3.1 — 2026-12-09

- A backup is refused when the web server is found to serve `data/lifeboat/`, where the archives and the key that
  opens them are kept. Before, this was only a warning. Each manual or scheduled backup checks again first. A restore's safety
  backup still runs, and "could not check" never refuses.
- Re-authentication attempts made at the same moment can no longer get past the five-attempts-in-15-minutes limit.

## 0.3.0 — 2026-11-30

- Backups, Restore, Move database and Key now use Harbor settings sections and have their own links in the Settings sidebar.
- Deleting a backup opens a confirmation that names the archive.

## 0.2.0 — 2026-11-26

Moves between database engines, and restores across them.

- Move a live Kanboard to another engine (SQLite, MySQL/MariaDB, Postgres, in any direction) from Settings →
  Lifeboat → Move database or with `./cli lifeboat:migrate`. Lifeboat builds the target's tables with Kanboard's
  own migrations (and each installed plugin's), copies every row from a consistent snapshot, verifies row counts
  and hashes, and prints the `DB_*` lines to switch to it. The current database is never changed, so a rollback
  is not switching.
- The target is checked first: its identity is shown to confirm, and Lifeboat refuses the database Kanboard is
  using now (`target_is_source`), one that already has tables (`target_not_empty`) and one it cannot reach
  (`target_unreachable`, without the server's message). A SQLite target is a new file name in `data/`, never a
  path. The target's settings and password are kept nowhere; the log holds a short hash of its identity.
- The move takes the maintenance lease by default and waits for running requests (`--no-lease` skips both). The
  web move shows the unlock code, the steps, how long it took and the config lines, and like the web restore needs
  PHP-FPM or LiteSpeed and honours `LIFEBOAT_WEB_RESTORE`. MySQL targets with SSL files are command-line only.
- Restore an archive made on another engine. The pre-flight checks every value against the target's columns and
  names the table, column and row id of each problem: values longer than the column (`length_exceeded`, also for
  trailing spaces a MySQL CHAR would drop and floats a 4-byte column cannot hold), NUL bytes for Postgres
  (`nul_in_text`), invalid UTF-8 (`invalid_utf8`) and values MySQL would treat as duplicates by letter case
  (`duplicate_casefold`). On a MySQL or Postgres target it also refuses text in a number column (`length_exceeded`,
  reasons `not_integer` and `not_number`). No value is ever shortened or stripped. Sequences are reset after the
  copy.
- Floats in a 4-byte column (MySQL FLOAT, Postgres real) are compared at single precision, and the report lists
  those columns.
- A failed move whose lease cannot be released says so on the page and in the CLI, with how to unlock.
- The move lists the columns the target has no place for (such as SQLite's legacy `users.is_admin`) under
  "Columns not copied", on the page and in the CLI.
- A move refuses a source table no installed plugin owns (`table_unowned`) before it takes the lease or builds
  anything, and names the table. A move's refusals name the table, column and row id, invalid UTF-8 found while
  the snapshot is read included, and a schema file Lifeboat will not load names its plugin.
- Fixed: backups of a MySQL/MariaDB Kanboard read FLOAT columns at 6 significant digits, so 0.1.0 archives from
  MySQL may hold those values rounded (Kanboard's own values, such as hours, rarely have more digits). Postgres
  connections now read `real` and `double precision` at full precision too.
- New error code `target_unreachable`.

## 0.1.0 — 2026-11-25

First release: encrypted backup and same-engine restore on SQLite, MySQL/MariaDB and Postgres.

- Archive format: a zip with one JSON-lines file per table, the attachments and a manifest (row counts and
  SHA-256 per table and per file), encrypted with AES-256-GCM under the instance key or a passphrase. The
  manifest is the last entry. Reading an archive is strictly bounded (entry count, sizes, paths, names).
- Instance key in `data/lifeboat/key`, or `LIFEBOAT_KEY` from the environment. A Key tab shows it once after
  re-authentication.
- Backups from Settings → Lifeboat and from `./cli lifeboat:backup`, with or without attachments, with an
  optional passphrase, consistent snapshots and local retention (5 manual, 3 safety; fixed in this release).
  The archive directory is checked for web exposure; a served archive is a warning.
- Restore from an archive, an upload or `data/lifeboat/import/`, from the web or `./cli lifeboat:restore`:
  pre-flight checklist, maintenance lease with a one-time unlock code, a wait for running requests, safety
  backup, row copy in one transaction verified against the manifest before commit, attachments swapped whole,
  and every session ended afterwards. Executable attachment names (`.php`, `.phtml`, `.phar`, `.htaccess`) are
  refused.
- Maintenance lease: other web requests, the API and other `./cli` commands wait (503 / exit 75). It is cleared with
  the unlock code or with `./cli lifeboat:unlock`, and unlock attempts are throttled per client.
- Re-authentication (password, or a 2FA code without a local password) for restore and key display. Setting
  `LIFEBOAT_WEB_RESTORE` to false turns off the web restore. The web restore requires PHP-FPM or LiteSpeed.
- The CLI runs only as the web server's user, reads secrets only from piped stdin, and needs
  `--trust-unencrypted` for a plain zip.
- An audit log of backups, restores, downloads, deletes, unlocks and re-authentication, in the `lifeboat_log`
  table (no viewer yet). It never records paths, keys or codes.
- Schema version 1 on all three engines. `Core/` stays free of Kanboard code.
