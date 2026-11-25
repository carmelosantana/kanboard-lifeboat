# Changelog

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
