<?php
namespace Kanboard\Plugin\Lifeboat\Schema;

use PDO;

const VERSION = 1;

/**
 * Archives are addressed by id only; filename is the random on-disk name under DATA_DIR/lifeboat/archives/.
 * No foreign keys to users: log and archive rows outlive the accounts they mention, and a restore never
 * touches these tables. lifeboat_lease holds at most the one row with id 1 (CHECK is enforced from
 * MySQL 8.0.16 and MariaDB 10.2; the lease model writes id 1 only either way).
 */
function version_1(PDO $pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS lifeboat_archives (
        id INT NOT NULL AUTO_INCREMENT,
        archive_id CHAR(32) NOT NULL UNIQUE,
        filename VARCHAR(255) NOT NULL UNIQUE,
        size BIGINT NOT NULL,
        sha256 CHAR(64) NOT NULL,
        created_at BIGINT NOT NULL,
        kind VARCHAR(16) NOT NULL,
        key_kind VARCHAR(16) NOT NULL,
        includes_files SMALLINT NOT NULL,
        kanboard_version VARCHAR(32) NOT NULL,
        engine VARCHAR(16) NOT NULL,
        created_by INT NULL,
        PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec('CREATE INDEX lifeboat_archives_created_at_idx ON lifeboat_archives(created_at)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS lifeboat_log (
        id INT NOT NULL AUTO_INCREMENT,
        created_at BIGINT NOT NULL,
        user_id INT NULL,
        action VARCHAR(32) NOT NULL,
        outcome VARCHAR(16) NOT NULL,
        detail TEXT NOT NULL,
        PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec('CREATE INDEX lifeboat_log_created_at_idx ON lifeboat_log(created_at)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS lifeboat_settings (
        name VARCHAR(64) NOT NULL,
        value TEXT NOT NULL,
        PRIMARY KEY(name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS lifeboat_lease (
        id INT NOT NULL,
        operation VARCHAR(16) NOT NULL,
        holder_user_id INT NULL,
        started_at BIGINT NOT NULL,
        unlock_hash VARCHAR(255) NOT NULL,
        PRIMARY KEY(id),
        CONSTRAINT lifeboat_lease_singleton CHECK (id = 1)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}
