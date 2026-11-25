# Lifeboat (Kanboard plugin)

Encrypted backup and restore of a Kanboard database and its attachments, in PHP with PDO only (no `mysqldump`,
`pg_dump` or `sqlite3` binary). Works on SQLite, MySQL/MariaDB and Postgres.

Version 0.1.0 backs up and restores on the same database engine. Moves between engines and offsite copies
(S3, FTPS) are planned for later versions; an archive from another engine is refused (`version_mismatch`).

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
**Backups**, **Restore** and **Key** tabs live under Settings → Lifeboat.

- **Backups:** create a backup (with or without attachments, with an optional passphrase), download or delete
  an archive. Archives are named `lifeboat-<UTC timestamp>-<16 hex>.zip.lbx`. The last 5 manual backups and the
  last 3 safety backups are kept. In 0.1.0 these numbers are fixed; there is no setting for them.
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
| `./cli lifeboat:unlock` | Clears a maintenance lease left by a failed restore. |

Exit codes: 0 done, 1 failed, 2 refused before anything changed, 75 a maintenance lease or another Lifeboat run
is active. Errors go to stderr as `error: <code>`, followed by `table: <name>` when the error is about one table,
or by a worded line when `data/lifeboat/` cannot be created or written.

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

## The log

Every backup, restore, download, delete, unlock and re-authentication is recorded in the `lifeboat_log` table
(codes and ids only, never paths, keys or codes). Version 0.1.0 has no log viewer: read the table with your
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

## The maintenance lease and the unlock code

- While a restore runs, Kanboard answers every other request with a maintenance page (HTTP 503), the JSON-RPC API
  included. Other `./cli` commands exit 75.
- When the lease is taken, Lifeboat shows a one-time unlock code: on the progress page for a web restore, and on
  stderr for `lifeboat:restore`. It is never stored or logged. Write it down.
- If the restore stops part-way (the host kills the request, a database error), the lease stays held. To clear it:
  - enter the unlock code on the maintenance page, or
  - run `./cli lifeboat:unlock` as the web server's user.
- Both refuse while a restore is still running. Unlock attempts are logged and limited to 5 per 15 minutes per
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
    and a warning in the restore pre-flight; it does not stop a restore;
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
- `bash testing/lifeboat/engine-tests.sh all` runs the engine tests on SQLite, MariaDB and Postgres.
- `bash testing/lifeboat/e2e.sh phase1` runs backup and restore end to end on each engine.

## License

MIT
