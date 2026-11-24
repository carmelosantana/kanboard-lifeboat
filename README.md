# Lifeboat (Kanboard plugin)

Encrypted backup and restore of a Kanboard database and its attachments, and moves between SQLite,
MySQL/MariaDB and Postgres, all in PHP with PDO (no `mysqldump`, `pg_dump` or `sqlite3` binary).

> Status: 0.1.0 is in progress and not usable yet. This build creates its tables and nothing else.

## Requirements

- Kanboard `>=1.2.47` and PHP `>=8.4`.
- PDO for your database, plus the OpenSSL, zip, zlib and curl extensions (all in the stock
  `kanboard/kanboard` image).

## Layout

- `Core/` is plain PHP that depends on PDO and PHP extensions only, never on Kanboard, so a standalone tool
  can reuse it. Kanboard glue wraps it.
- `Schema/` has one file per database engine.

## Tests

From the plugin harness: `./testing/run-plugin-tests.sh Lifeboat`.

## License

MIT
