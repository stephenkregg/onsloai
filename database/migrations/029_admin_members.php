<?php

declare(strict_types=1);

// Admin Members: account status, last seen (for "Online"), an archive of deleted members,
// pop-up notices for members, and a log of admin actions.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    $statements = match ($driver) {
        'sqlite' => [
            "ALTER TABLE users ADD COLUMN account_status TEXT NOT NULL DEFAULT 'active'",
            'ALTER TABLE users ADD COLUMN last_seen_at TEXT NULL',
            'CREATE TABLE deleted_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                original_id INTEGER NOT NULL,
                user_id TEXT NOT NULL,
                email TEXT NOT NULL,
                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,
                member_type TEXT NOT NULL,
                snapshot_json TEXT NOT NULL,
                reason TEXT NOT NULL,
                deleted_by INTEGER NULL,
                deleted_at TEXT NOT NULL
            )',
            'CREATE TABLE user_notifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                sender_user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
                kind TEXT NOT NULL,
                title TEXT NOT NULL,
                body TEXT NOT NULL,
                created_at TEXT NOT NULL,
                read_at TEXT NULL
            )',
            'CREATE INDEX user_notifications_unread ON user_notifications (user_id, read_at)',
            'CREATE TABLE admin_audit_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER NULL,
                action TEXT NOT NULL,
                target_user_id TEXT NULL,
                detail TEXT NOT NULL,
                created_at TEXT NOT NULL
            )',
        ],
        'mysql' => [
            "ALTER TABLE users ADD COLUMN account_status VARCHAR(20) NOT NULL DEFAULT 'active'",
            'ALTER TABLE users ADD COLUMN last_seen_at DATETIME NULL',
            'CREATE TABLE deleted_users (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                original_id BIGINT UNSIGNED NOT NULL,
                user_id VARCHAR(32) NOT NULL,
                email VARCHAR(255) NOT NULL,
                first_name VARCHAR(255) NOT NULL,
                last_name VARCHAR(255) NOT NULL,
                member_type VARCHAR(40) NOT NULL,
                snapshot_json LONGTEXT NOT NULL,
                reason TEXT NOT NULL,
                deleted_by BIGINT UNSIGNED NULL,
                deleted_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE user_notifications (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                sender_user_id BIGINT UNSIGNED NULL,
                kind VARCHAR(40) NOT NULL,
                title VARCHAR(200) NOT NULL,
                body TEXT NOT NULL,
                created_at DATETIME NOT NULL,
                read_at DATETIME NULL,
                INDEX user_notifications_unread (user_id, read_at),
                CONSTRAINT user_notifications_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT user_notifications_sender_fk FOREIGN KEY (sender_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE admin_audit_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                admin_user_id BIGINT UNSIGNED NULL,
                action VARCHAR(60) NOT NULL,
                target_user_id VARCHAR(32) NULL,
                detail TEXT NOT NULL,
                created_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'pgsql' => [
            "ALTER TABLE users ADD COLUMN account_status VARCHAR(20) NOT NULL DEFAULT 'active'",
            'ALTER TABLE users ADD COLUMN last_seen_at TIMESTAMP NULL',
            'CREATE TABLE deleted_users (
                id BIGSERIAL PRIMARY KEY,
                original_id BIGINT NOT NULL,
                user_id VARCHAR(32) NOT NULL,
                email VARCHAR(255) NOT NULL,
                first_name VARCHAR(255) NOT NULL,
                last_name VARCHAR(255) NOT NULL,
                member_type VARCHAR(40) NOT NULL,
                snapshot_json TEXT NOT NULL,
                reason TEXT NOT NULL,
                deleted_by BIGINT NULL,
                deleted_at TIMESTAMP NOT NULL
            )',
            'CREATE TABLE user_notifications (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                sender_user_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
                kind VARCHAR(40) NOT NULL,
                title VARCHAR(200) NOT NULL,
                body TEXT NOT NULL,
                created_at TIMESTAMP NOT NULL,
                read_at TIMESTAMP NULL
            )',
            'CREATE INDEX user_notifications_unread ON user_notifications (user_id, read_at)',
            'CREATE TABLE admin_audit_log (
                id BIGSERIAL PRIMARY KEY,
                admin_user_id BIGINT NULL,
                action VARCHAR(60) NOT NULL,
                target_user_id VARCHAR(32) NULL,
                detail TEXT NOT NULL,
                created_at TIMESTAMP NOT NULL
            )',
        ],
        default => throw new RuntimeException('Unsupported database driver for admin members.'),
    };

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
};
