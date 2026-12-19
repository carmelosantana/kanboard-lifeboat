# Lifeboat (Kanboard plugin)

Encrypted backup and restore of a Kanboard database and its attachments, in PHP with PDO only (no `mysqldump`,
`pg_dump` or `sqlite3` binary). Works on SQLite, MySQL/MariaDB and Postgres.

Version 0.2.0 backs up and restores, restores an archive made on another engine, and moves a live install to
another engine (see [Moving to another database engine](#moving-to-another-database-engine)). Offsite copies
(S3, FTPS) are planned for a later version.

## Requirements

- Kanboard `>=1.2.47` and PHP `>=8.4`.
- PDO for your database, plus the OpenSSL, zip and zlib extensions. The curl extension is used for the
  archive exposure check. All are in the stock `kanboard/kanboard` image.
- For a restore from the web: PHP-FPM or LiteSpeed (see [Restore from the web](#restore-from-the-web)).

## Install

1. Copy the plugin to `plugins/Lifeboat` in your Kanboard directory (the folder name must be `Lifeboat`).
2. Make sure the web server's user can read it.
3. Open Kanboard as an administrator. Lifeboat creates its tables on first load.
4. Go to **Settings → Lifeboat**.

Lifeboat keeps everything under `data/lifeboat/` (archives, imports, temporary files, the instance key). Folders
are created with mode 0700 and files with mode 0600.

## Using it

Every Lifeboat page needs an application administrator, except the unlock form on the maintenance page (see
[The maintenance lease](#the-maintenance-lease-and-the-unlock-code)), which takes the one-time code instead. The
**Backups**, **Restore**, **Move database** and **Key** tabs live under Settings → Lifeboat.

- **Backups:** create a backup (with or without attachments, with an optional passphrase), download or delete
  an archive. Archives are named `lifeboat-<UTC timestamp>-<16 hex>.zip.lbx`. The last 5 manual backups and the
  last 3 safety backups are kept, and the last 3 made by agents (see [MCP tools](#mcp-tools)). In 0.2.0 these numbers are fixed; there is no setting for them.
- **Restore:** pick an archive, upload one, or use a file placed in `data/lifeboat/import/`. A pre-flight
  checklist runs first (free disk, same Kanboard version, plugins with tables at the same versions, a table
  owner for every table, an admin with a local password). It also lists archive columns this Kanboard lacks:
  their values are not restored. Before it copies anything, a restore takes a maintenance lease that shuts
  every other request out until it ends, waits up to 30 seconds for requests that were already running to
  finish, then takes a safety backup, so nothing changes between the safety backup and the copy. If a request
  is still running after 30 seconds, the restore stops before changing anything.
- **Key:** shows the instance key after re-authentication.

A restore, and showing the key, ask for your password again (or a 2FA code when you sign in without a local
password). An administrator with neither has to use the command line.

A backup holds password hashes, 2FA secrets and API tokens. Keep downloaded archives as safe as the database
itself.

## Command line

Run every command from the Kanboard directory, **as the web server's user** (`www-data`, `nginx`, `apache`, …),
never as root. The commands check who owns `data/lifeboat` (and `data/files`) and refuse to run as anyone else,
because files written by another user would be unreadable to the web server. In Docker:

```sh
docker compose exec --user <uid> kanboard ./cli lifeboat:backup
# or, on a host:
sudo -u www-data ./cli lifeboat:backup
```

| Command | Does |
| --- | --- |
| `./cli lifeboat:backup [--no-files] [--passphrase-stdin]` | Backs up and prints `archive <id> <file name> <bytes>`. |
| `./cli lifeboat:restore <archive> [--yes] [--passphrase-stdin \| --key-stdin] [--ack-skip=<t1,t2>] [--trust-unencrypted]` | Prints the pre-flight checklist, then restores. `<archive>` is an archive id or the name of a file in `data/lifeboat/import/`. Without `--yes` it asks you to type `yes` (on a terminal only). |
| `./cli lifeboat:migrate [--target-file=<file>] [--no-lease] [--yes]` | Moves the database to another engine (see [Moving to another database engine](#moving-to-another-database-engine)). Without `--target-file` it reads the target's settings as JSON on stdin, or asks for them at a terminal. |
| `./cli lifeboat:unlock` | Clears a maintenance lease left by a failed restore or move. |

Exit codes: 0 done, 1 failed, 2 refused before anything changed, 75 a maintenance lease or another Lifeboat run
is active. Errors go to stderr as `error: <code>`. After that:

- `lifeboat:backup` and `lifeboat:restore` print `table: <name>` when the error is about one table, or a worded
  line when `data/lifeboat/` cannot be created or written. The restore's pre-flight checklist goes to stdout and
  names each refused value's table, column and row id.
- `lifeboat:migrate` prints a sentence, then one indented line per row or table the error is about (table, column
  and row id, never the value). On stdout it adds `phase: <step>` and `target: <state>` (`untouched`,
  `created_empty` or `left_as_is`), and `lease: held` with how to clear it when the lease could not be released.

The error codes are fixed, so scripts can match them: `archive_invalid`, `decrypt_failed`, `key_missing`,
`version_mismatch`, `plugin_version_mismatch`, `table_unowned`, `length_exceeded`, `nul_in_text`, `invalid_utf8`,
`duplicate_casefold`, `fk_cycle`, `verify_failed`, `lease_held`, `reauth_required`, `web_restore_disabled`,
`target_is_source`, `target_not_empty`, `disk_space`, `destination_refused`, `protocol_unavailable`,
`unencrypted_untrusted`, `requests_running` and `target_unreachable`.

### Passphrases and keys on stdin

Secrets are never accepted as arguments, where `ps` and shell history would see them. `--passphrase-stdin` and
`--key-stdin` read the first line of stdin, which must be a pipe or a file. A terminal on stdin is refused, because
what you typed would echo.

```sh
# from a file only you can read
./cli lifeboat:backup --passphrase-stdin < passfile
# typed without echo
read -rs P; printf '%s\n' "$P" | ./cli lifeboat:restore 12 --passphrase-stdin --yes; unset P
# an archive made by another Kanboard, with that Kanboard's instance key (64 hex)
./cli lifeboat:restore lifeboat-20261125T120000Z-00112233445566ff.zip.lbx --key-stdin --yes < keyfile
```

## Moving to another database engine

Version 0.2.0 moves a live Kanboard between SQLite, MySQL/MariaDB and Postgres, in any direction: from
**Settings → Lifeboat → Move database**, or with `./cli lifeboat:migrate`. The new database is built and filled
before you switch, and the current one is never changed, so a rollback is not switching (or switching back).
Archive files stay in `data/lifeboat/` and each database keeps its own list of them, so after switching back the
old list may name an archive that retention removed while you ran on the new engine (its download answers 404), and
not list one made there.

### Before you start

- **The target.** For MySQL or Postgres, an empty database you created, with its host, port, name, user and
  password. Create a MySQL one as utf8mb4:
  `CREATE DATABASE kanboard_new CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`. For SQLite, a file name such as `kanboard-new.sqlite` (lowercase letters, digits, `.`, `_` and `-`,
  ending in `.sqlite`), created in Kanboard's `data/` directory; it must not exist yet, or be an empty file. A
  path is never accepted, and a link is refused.
- **SSL files are for the command line.** A MySQL target that needs a client key, certificate or CA file
  (`ssl_key`, `ssl_cert`, `ssl_ca`) can only be moved to with `./cli lifeboat:migrate`: the web form never takes a
  file path. Kanboard connects to Postgres without them, so Lifeboat refuses them for a Postgres target.
- **Large instances.** The pre-flight reads every value of the current database (or, for a cross-engine restore,
  of the whole archive) to check it against the target's columns, so it takes a while on a large Kanboard. A web
  move or restore is subject to the server's time limit: for a large Kanboard, use the command line. A web backup
  on PHP-FPM or LiteSpeed answers the page as soon as it starts and carries on past a proxy's request timeout; the
  page follows it and says how it ended.

### From the command line

Run it as the web server's user, from the Kanboard directory. Put the target's settings in a JSON file only you
can read (mode 0600; anything else is refused), or pipe the same JSON on stdin, or answer the prompts at a
terminal (the password is not shown):

```sh
umask 077
cat > /tmp/lifeboat-target.json <<'JSON'
{"driver": "postgres", "hostname": "db.internal", "port": "5432", "database": "kanboard_new",
 "username": "kanboard", "password": "…"}
JSON
./cli lifeboat:migrate --target-file=/tmp/lifeboat-target.json
rm /tmp/lifeboat-target.json
```

The keys are `driver` (`sqlite`, `mysql` or `postgres`), `hostname`, `port`, `username`, `password`, `database`,
`filename` (SQLite), and for MySQL `ssl_key`, `ssl_cert` and `ssl_ca`. There is no option for a URL or DSN, which
would end up in shell history and process lists, and an empty `--target-file=` is refused.

The command prints the target's identity (the server's and database's own name for it) and asks you to type
`yes` (`--yes` skips the question). With the lease it prints the one-time unlock code on stderr, then each step,
then how long the move took, the columns compared at single precision, the columns not copied, and the config
lines. An error prints as
`error: <code>` and a sentence on stderr, never the database server's message; a refused value names its table,
column and row id, never the value.

### From the web

**Settings → Lifeboat → Move database**: enter the target and check it; Lifeboat shows the identity to confirm.
Type the target's password again (it is never filled back into a page), your own password (or a 2FA code), and
choose whether to take the maintenance lease (on by default). The progress page shows the unlock code, the steps,
then how long it took, the columns compared at single precision, the columns not copied and the config lines. Like a web restore, it
needs PHP-FPM or LiteSpeed, and `define('LIFEBOAT_WEB_RESTORE', false)` turns it off (the command line still
works). If the page loses contact with Kanboard, it says so: the move may still be running, and its outcome is in
the `lifeboat_log` table.

### What it does

1. **Checks.** It connects, and refuses the database Kanboard is using now (`target_is_source`), a target that
   already has tables (`target_not_empty`) and one it cannot reach or log in to (`target_unreachable`, without
   the server's message). When the move starts, the identity is checked again, along with free disk space: a
   SQLite source is copied to `data/lifeboat/tmp/` first, and a SQLite target fills a file in `data/`, each
   needing the size of the current database (`disk_space`).
2. **The lease and the drain.** By default the move takes the same maintenance lease as a restore: every other
   request gets the maintenance page (503) and other `./cli` commands exit 75. It then waits up to 30 seconds
   for requests that were already running; if one is still running, the move stops before copying anything
   (`requests_running`). The admin's progress page keeps polling through the lease. Without the lease
   (`--no-lease`, or unticked in the wizard) the site stays up, and whatever is written after the snapshot does
   not reach the new database.
3. **The schema.** Kanboard's own migrations build the target's tables, for Kanboard and for every installed
   plugin that has tables. A plugin with tables here but no schema for the target engine stops the move before
   anything is written (`table_unowned`). So does a table in the current database that no installed plugin owns,
   such as one a removed plugin left behind: the error names it. Drop that table from the current database, or
   reinstall its plugin, then try again. Version 0.2.0 has no option to skip such a table.
4. **The copy.** Rows come from a consistent snapshot, are checked against the target's columns first (values
   that would not fit, text in a number column that MySQL or Postgres would refuse, NUL bytes for Postgres,
   invalid UTF-8, letter-case collisions for MySQL), and are verified by row counts and hashes before the copy
   commits. No value is ever shortened or stripped. A column the target has no place for (such as SQLite's legacy
   `users.is_admin`) is not copied: the report lists it under "Columns not copied". Lifeboat's own tables
   come along (archive list, log, settings), but not the maintenance lease. Sessions and "remember me" logins are
   not copied, so everyone logs in again after the switch.
5. **The config lines.** The lease is released and Lifeboat prints the settings to use.

A schema file Lifeboat will not load (a statement other than the ones Kanboard's migrations use) stops the move
before anything is copied, naming its plugin. If the cached copy of a schema file has changed, delete
`data/lifeboat/schema-cache/` and try again: Lifeboat writes it anew.

**Single precision.** A MySQL `FLOAT` or Postgres `real` column holds a 4-byte float, about 7 significant
digits. Where either side has one, values are compared at that precision, and the report lists those columns. A
value with more digits than that is rounded by the target database, not by Lifeboat. Kanboard's own float
columns (hours spent and estimated, currency rates) rarely need more.

### Switching

Lifeboat prints `define('DB_…', …);` lines for `config.php` and the same names as environment variables:

```php
define('DB_DRIVER', 'postgres');
define('DB_HOSTNAME', 'db.internal');
define('DB_PORT', 5432);
define('DB_USERNAME', 'kanboard');
define('DB_PASSWORD', '<password>');
define('DB_NAME', 'kanboard_new');
```

For SQLite they are `DB_DRIVER` and `DB_FILENAME` (the file's full path); for MySQL with SSL files, the
`DB_SSL_*` lines too. The password is always printed as `<password>`: put the real one in yourself. Kanboard
1.2.47 does not read `DATABASE_URL`, so no such line is printed. Replace your current `DB_*` settings with these
(in `config.php`, or in the container's environment), then restart Kanboard (PHP-FPM, or the container) and log
in again.

**Rolling back.** The current database was never changed (apart from the lease and one log row), so put your
previous `DB_*` settings back in `config.php` (or the environment) and restart. Anything written on the new
database since the switch stays there and is not carried back.

### When a move fails

- **Before the build** the target is untouched, or, for SQLite, the new file was created and is still empty,
  which the next attempt can use. A leftover table (`table_unowned`) is found here.
- **After the build** (for example a refused value in the pre-flight, or a failed verification) the target
  database is left as it is, with its tables built: Lifeboat never drops anything there. Before the next attempt,
  empty it or use a new one. For MySQL, `DROP DATABASE kanboard_new;` then
  `CREATE DATABASE kanboard_new CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;` (the user's grants on it
  stay); for Postgres, `DROP DATABASE kanboard_new;` and `CREATE DATABASE kanboard_new OWNER kanboard;`;
  for SQLite, delete the file from `data/` or choose a new name. The error names the phase (`phase: preflight`) and
  the target's state (`target: left_as_is`).
- **The lease.** It is released whatever happened. If it cannot be released, the page and the command say that
  Kanboard is still in maintenance: clear it with the unlock code on the maintenance page, or
  `./cli lifeboat:unlock`.
- **The log.** A move's log row holds the two engines, how long it took, the error code and phase on a failure,
  and a short hash of the target's identity: never its host, port, database name, user or password.

## The log

Every backup, restore, restore check an agent starts (`check`), move (`migrate`), download, delete, unlock and re-authentication is recorded in the
`lifeboat_log` table (codes and ids only, never paths, keys or codes; for a move, see
[When a move fails](#when-a-move-fails)). Version 0.2.0 has no log viewer: read the table with your
database client. When a page shows "error code: …", that is the code its row has. Restores, unlocks, downloads,
deletes, key display and re-authentication also reach Kanboard's own log as one line each.

## Keys

- **Instance key.** Every backup made without a passphrase is encrypted with this instance's 32-byte key, kept
  in `data/lifeboat/key` (created the first time Lifeboat needs it). Without it, those archives cannot be restored on another
  Kanboard, or on this one after `data/` is lost. Open **Settings → Lifeboat → Key** once and store the key
  somewhere else, such as a password manager.
- **`LIFEBOAT_KEY`.** When this environment variable is set (64 hex or 44 base64 characters, 32 bytes), it is
  used instead of the key file. An empty value counts as unset. The value must have no spaces or line breaks,
  not even a trailing newline. A malformed value is refused with `key_missing`.
  It is never silently ignored. With PHP-FPM, make sure the pool passes the variable on (`clear_env`, or an
  `env[LIFEBOAT_KEY]` line).
- **Passphrase.** A backup made with a passphrase opens with that passphrase anywhere. Lifeboat does not store
  it.
- A wrong or missing key or passphrase stops the restore before anything changes (`key_missing`,
  `decrypt_failed`).

## Restore from the web

- The web restore shows the one-time unlock code (below) and then lets the request continue in the background.
  That needs `fastcgi_finish_request` (PHP-FPM) or `litespeed_finish_request` (LiteSpeed). On other setups
  (mod_php, the CLI server) the code cannot be delivered before the copy starts, so the Restore tab says so and
  you restore with `./cli lifeboat:restore`.
- When it finishes, every session has ended, yours included, so the web restore shows no final report and no
  reminder about tokens. Log in with the archive's credentials, then regenerate the API and webhook tokens in
  Settings: the archive's are active now. `./cli lifeboat:restore` prints the report and that reminder.
- To turn the web restore off entirely, add `define('LIFEBOAT_WEB_RESTORE', false);` to `config.php`. The Restore
  tab then points to the command line. Backups and downloads still work.

## MCP tools

With [McpServer](https://github.com/carmelosantana/kanboard-mcp-server) 0.7.0 or later, agents can look after backups.
Both tools are on `/mcp/admin` and need an application administrator's token. Lifeboat works the same without McpServer.

| Tool | Action | What it does |
| --- | --- | --- |
| `lifeboat_backups` (read-only tokens too) | `stats` | Counts, sizes, the newest backup and its age, the last failure, retention, the last exposure answer, and whether a run is busy |
| | `list` | Backups, newest first, at most 50 a page |
| | `status` | One run by its `run_id`, or the latest run of each operation |
| | `restore_link` | The Restore page with a backup selected, and what the person will need |
| `lifeboat_run` | `create_backup` | Starts a backup with this instance's key |
| | `check_restore` | Starts a pre-flight: would this backup restore here? Nothing is changed |

- **A person restores.** The unlock code has to reach a person, the restore asks for their password or 2FA code, and it
  replaces the API tokens agents sign in with. After a restore, review the MCP tokens: ones revoked since the backup work
  again.
- **Runs.** `create_backup` and `check_restore` answer at once with a `run_id`. A run ends as `done`, `failed` with an
  error code, or `stopped` when its process died. A backup that would not restore here is a finished check with
  `restorable: false`. With `table_unowned`, a person can still restore it and skip those tables.
- **Retention.** The newest 3 backups made by agents are kept. They never push out a backup a person made.
- **What agents never see.** Backup contents, file names, keys, passphrases, account names and server paths. No tool
  takes a passphrase, deletes a backup or downloads one.
- **Server.** Starting a run needs PHP-FPM or LiteSpeed. Elsewhere the tools say so, and reads still work.
  `LIFEBOAT_WEB_RESTORE` set to `false` turns `check_restore` off too.

## The maintenance lease and the unlock code

- While a restore (or a move with the lease) runs, Kanboard answers every other request with a maintenance page
  (HTTP 503), the JSON-RPC API included. Other `./cli` commands exit 75. The admin's progress page still gets its
  status.
- When the lease is taken, Lifeboat shows a one-time unlock code: on the progress page for a web restore or move,
  and on stderr for `lifeboat:restore` and `lifeboat:migrate`. It is never stored or logged. Write it down.
- If the restore or move stops part-way (the host kills the request, a database error), the lease stays held. To
  clear it:
  - enter the unlock code on the maintenance page, or
  - run `./cli lifeboat:unlock` as the web server's user.
- Both refuse while a backup, restore or move is still running. Unlock attempts are logged and limited to 5 per 15 minutes per
  client.

## Unencrypted archives

An archive you unpacked or built by hand is a plain zip. It gives whoever made it full control of this Kanboard,
so it is refused unless you say you trust it:

1. Put it in `data/lifeboat/import/` named `lifeboat-<UTC Ymd>T<His>Z-<16 lowercase hex>.zip` (or `.zip.lbx`),
   for example `lifeboat-20261125T120000Z-00112233445566ff.zip`.
2. Run `./cli lifeboat:restore <that name> --trust-unencrypted --yes`.

The file's content decides whether it is encrypted, not its name. The restore log records that an unencrypted
archive was trusted. The web Restore tab has no such option and refuses unencrypted archives.

## Operations and limitations

- **Unlock throttle behind a reverse proxy.** The throttle keys on `REMOTE_ADDR` only. Behind a reverse proxy
  every client shares the proxy's address, so the limit becomes global: 5 wrong codes from anyone lock everyone out
  of the code form for 15 minutes. `./cli lifeboat:unlock` still works.
- **IPv6.** Clients are grouped by /64, so a holder of a /48 gets more attempts (and more log rows) than a single
  address.
- **Missing `lifeboat_lease` table.** If the table cannot be read, Lifeboat treats the lease as held, so the
  maintenance page stays up until the table is back (for example after the plugin's schema is re-applied).
- **Unreadable `data/lifeboat/run.lock`.** Lifeboat then assumes a run is in progress and refuses to unlock or
  start another run. Fix the file's owner or mode.
- **Session cookie.** A restore ends every session. The browser that ran a web restore also gets its session
  cookie expired, unless headers were already sent. In that case the stale cookie stays in the browser, but its
  session no longer exists.
- **mod_php.** The unlock code cannot be sent before the copy starts, so restore from the command line.
- **`db:migrate` and `db:version`.** These `./cli` commands are not held back during a maintenance lease. Do not
  run them while a restore is in progress.
- **File modes.** Restored attachments get mode 0600 and their directories 0755, owned by the user who ran the
  restore. Run the CLI as the web server's user.
- **Unlock code and progress lines.** `lifeboat:restore` writes the unlock code to stderr and progress lines to
  stdout. When the two go to separate pipes (`docker exec`, a log collector), the code line can appear among or
  after the progress lines.
- **Exposure check.** The Backups tab checks that the web server does not serve `data/lifeboat/` and shows one of
  three states:
  - **served:** the newest archive came back (HTTP 200 starting with the archive's `LBX1` header). A red warning,
    and a warning in the restore pre-flight. Lifeboat then makes no new manual, scheduled or agent backup until the web
    server stops serving `data/` (each backup checks again first, so the first backup is the one to look at). A
    restore, and the safety backup it makes, still go ahead;
  - **not served:** any other answer, including a page that answers every URL with a login page;
  - **could not check:** no application URL, no answer, or no curl extension.

  The result is kept for an hour and checked again after each backup or with **Check now**.
- **A hung PHP-FPM worker.** A web backup or restore holds `data/lifeboat/run.lock` while it runs. If its worker
  hangs instead of dying, the lock stays held, and both the unlock code and `./cli lifeboat:unlock` refuse
  (exit 75) because a run still looks active. Restart PHP-FPM (or the container) to free the lock, then unlock.
- **The unlock code in container logs.** `./cli lifeboat:restore` writes the code to stderr. `docker logs`,
  journald or a log collector may keep it. It works once only, but treat such logs accordingly.
- **Queue workers.** A Kanboard queue worker that runs a job during a maintenance lease exits 75 like other
  `./cli` commands, and the job it had reserved may be lost. A running worker also stops a restore ("other
  requests were still running"): stop `./cli worker` before restoring and restart it afterwards.
- **Long-running requests.** Every request and `./cli` command holds a shared lock on
  `data/lifeboat-inflight.lock` until it ends, and a restore waits for them. A process that cannot take the
  lock (a `./cli` run as another user that cannot read it, a data directory the web server cannot write) is
  turned away with exit 75 or the maintenance page, because a restore could not see it. A page that keeps a request open (a server-sent-event chat stream, for
  example) makes a restore stop with "other requests were still running". Close such pages first. A plugin
  that streams can let go of the lock once it no longer writes:
  `if (class_exists(\Kanboard\Plugin\Lifeboat\Core\Fs\InFlight::class)) { \Kanboard\Plugin\Lifeboat\Core\Fs\InFlight::leave(); }`
- **Killed runs.** If a backup or restore is killed outright (SIGKILL, the out-of-memory killer), its shutdown
  handler does not run, and a 0600 plaintext copy of the archive stays in `data/lifeboat/tmp/` until the next
  Lifeboat run empties it.
- **MySQL/MariaDB snapshots.** A consistent backup needs InnoDB tables (Kanboard's default). A MyISAM table is not
  covered by the snapshot and may change while it is read.
- **Restoring an old manual archive.** The archive being restored is never deleted by the safety backup's
  retention, but it still counts towards the 5 manual archives kept. Restoring an old one can therefore retire the
  oldest of the newer manual archives.

## Layout

- `Core/` is plain PHP that depends on PDO and PHP extensions only, never on Kanboard, so a standalone tool
  can reuse it. Kanboard glue wraps it.
- `Schema/` has one file per database engine.

## Tests

From the plugin harness:

- `./testing/run-plugin-tests.sh Lifeboat` runs the unit tests.
- `Test/e2e/mcp.sh <McpServer checkout>`, from this repository, runs every MCP action on a throwaway Kanboard.
- `bash testing/lifeboat/engine-tests.sh all` runs the engine tests on SQLite, MariaDB and Postgres.
- `bash testing/lifeboat/e2e.sh phase1` runs backup and restore end to end on each engine.
- `bash testing/lifeboat/e2e.sh phase2` moves each of the three dev Kanboards to the other two engines (all six
  directions), switches it over, logs in and compares every table's hash; `phase2-nul` checks that a NUL byte
  stops a SQLite → Postgres move in the pre-flight.

## License

MIT
