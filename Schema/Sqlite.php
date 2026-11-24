<?php
namespace Kanboard\Plugin\Lifeboat\Schema;

use PDO;

const VERSION = 1;

/**
 * Archives are addressed by id only; filename is the random on-disk name under DATA_DIR/lifeboat/archives/.
 * No foreign keys to users: log and archive rows outlive the accounts they mention, and a restore never
 * touches these tables. lifeboat_lease holds at most the one row with id 1.
 */
function version_1(PDO $pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS lifeboat_archives (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        archive_id CHAR(32) NOT NULL UNIQUE,
        filename VARCHAR(255) NOT NULL UNIQUE,
        size BIGINT NOT NULL,
        sha256 CHAR(64) NOT NULL,
        created_at INTEGER NOT NULL,
        kind VARCHAR(16) NOT NULL,
        key_kind VARCHAR(16) NOT NULL,
        includes_files SMALLINT NOT NULL,
        kanboard_version VARCHAR(32) NOT NULL,
        engine VARCHAR(16) NOT NULL,
        created_by INTEGER NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS lifeboat_archives_created_at_idx ON lifeboat_archives(created_at)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS lifeboat_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        created_at INTEGER NOT NULL,
        user_id INTEGER NULL,
        action VARCHAR(32) NOT NULL,
        outcome VARCHAR(16) NOT NULL,
        detail TEXT NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS lifeboat_log_created_at_idx ON lifeboat_log(created_at)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS lifeboat_settings (
        name VARCHAR(64) NOT NULL PRIMARY KEY,
        value TEXT NOT NULL
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS lifeboat_lease (
        id INTEGER NOT NULL PRIMARY KEY CHECK (id = 1),
        operation VARCHAR(16) NOT NULL,
        holder_user_id INTEGER NULL,
        started_at INTEGER NOT NULL,
        unlock_hash VARCHAR(255) NOT NULL
    )');
}
