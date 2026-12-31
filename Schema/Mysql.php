<?php

namespace Kanboard\Plugin\Deed\Schema;

use PDO;

const VERSION = 2;

function version_1(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS deed_domains (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            project_id INT NOT NULL DEFAULT 0,
            assignee_id INT NOT NULL DEFAULT 0,
            created_by INT NOT NULL,
            created_at BIGINT NOT NULL,
            status TEXT NOT NULL DEFAULT ('pending'),
            registrar TEXT,
            registered_at BIGINT,
            registry_expires_at BIGINT,
            registrar_expires_at BIGINT,
            statuses TEXT NOT NULL DEFAULT ('[]'),
            nameservers TEXT NOT NULL DEFAULT ('[]'),
            rdap_url TEXT,
            last_checked_at BIGINT,
            last_success_at BIGINT,
            next_check_at BIGINT NOT NULL DEFAULT 0,
            fail_count INT NOT NULL DEFAULT 0,
            last_error TEXT,
            fingerprint TEXT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS deed_snapshots (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            domain_id INT NOT NULL,
            observed_at BIGINT NOT NULL,
            data TEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS deed_renewals (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            domain_id INT NOT NULL,
            cycle_expires_at BIGINT NOT NULL,
            task_id INT NOT NULL,
            thresholds_sent TEXT NOT NULL DEFAULT ('[]'),
            closed_at BIGINT,
            UNIQUE (domain_id, cycle_expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS deed_cache (
            cache_key VARCHAR(255) COLLATE utf8mb4_bin PRIMARY KEY,
            url TEXT NOT NULL,
            body MEDIUMTEXT NOT NULL,
            etag TEXT,
            last_modified TEXT,
            fetched_at BIGINT NOT NULL,
            expires_at BIGINT NOT NULL,
            http_status INT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        SQL);
}

/** A random key that ties an interrupted renewal to the task it created. Empty on renewals from before version 2. */
function version_2(PDO $pdo): void
{
    if (!has_column($pdo, 'deed_renewals', 'recovery_key')) {
        $pdo->exec("ALTER TABLE deed_renewals ADD COLUMN recovery_key VARCHAR(32) NOT NULL DEFAULT ''");
    }
}

function has_column(PDO $pdo, string $table, string $column): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $statement->execute([$table, $column]);

    return $statement->fetchColumn() !== false;
}
