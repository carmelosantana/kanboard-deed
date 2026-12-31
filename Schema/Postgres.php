<?php

namespace Kanboard\Plugin\Deed\Schema;

use PDO;

const VERSION = 2;

function version_1(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS deed_domains (
            id SERIAL PRIMARY KEY,
            name VARCHAR(253) NOT NULL UNIQUE,
            project_id INTEGER NOT NULL DEFAULT 0,
            assignee_id INTEGER NOT NULL DEFAULT 0,
            created_by INTEGER NOT NULL,
            created_at BIGINT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            registrar TEXT,
            registered_at BIGINT,
            registry_expires_at BIGINT,
            registrar_expires_at BIGINT,
            statuses TEXT NOT NULL DEFAULT '[]',
            nameservers TEXT NOT NULL DEFAULT '[]',
            rdap_url TEXT,
            last_checked_at BIGINT,
            last_success_at BIGINT,
            next_check_at BIGINT NOT NULL DEFAULT 0,
            fail_count INTEGER NOT NULL DEFAULT 0,
            last_error TEXT,
            fingerprint TEXT
        )
        SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS deed_snapshots (
            id SERIAL PRIMARY KEY,
            domain_id INTEGER NOT NULL,
            observed_at BIGINT NOT NULL,
            data TEXT NOT NULL
        )
        SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS deed_renewals (
            id SERIAL PRIMARY KEY,
            domain_id INTEGER NOT NULL,
            cycle_expires_at BIGINT NOT NULL,
            task_id INTEGER NOT NULL,
            thresholds_sent TEXT NOT NULL DEFAULT '[]',
            closed_at BIGINT,
            UNIQUE (domain_id, cycle_expires_at)
        )
        SQL);

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS deed_cache (
            cache_key VARCHAR(255) PRIMARY KEY,
            url TEXT NOT NULL,
            body TEXT NOT NULL,
            etag TEXT,
            last_modified TEXT,
            fetched_at BIGINT NOT NULL,
            expires_at BIGINT NOT NULL,
            http_status INTEGER NOT NULL
        )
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
        'SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?'
    );
    $statement->execute([$table, $column]);

    return $statement->fetchColumn() !== false;
}
