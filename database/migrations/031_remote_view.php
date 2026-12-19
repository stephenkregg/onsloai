<?php

declare(strict_types=1);

// Remote View: admins ask a member for permission (or override with a reason) to view their account.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    $statements = match ($driver) {
        'sqlite' => [
            'ALTER TABLE user_notifications ADD COLUMN ref_id INTEGER NULL',
            'CREATE TABLE remote_view_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                target_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                status TEXT NOT NULL,
                is_override INTEGER NOT NULL DEFAULT 0,
                reason TEXT NOT NULL,
                created_at TEXT NOT NULL,
                responded_at TEXT NULL,
                expires_at TEXT NOT NULL
            )',
            'CREATE INDEX remote_view_requests_target ON remote_view_requests (target_user_id, created_at)',
        ],
        'mysql' => [
            'ALTER TABLE user_notifications ADD COLUMN ref_id BIGINT UNSIGNED NULL',
            'CREATE TABLE remote_view_requests (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                admin_user_id BIGINT UNSIGNED NOT NULL,
                target_user_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(20) NOT NULL,
                is_override TINYINT(1) NOT NULL DEFAULT 0,
                reason TEXT NOT NULL,
                created_at DATETIME NOT NULL,
                responded_at DATETIME NULL,
                expires_at DATETIME NOT NULL,
                INDEX remote_view_requests_target (target_user_id, created_at),
                CONSTRAINT remote_view_admin_fk FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT remote_view_target_fk FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'pgsql' => [
            'ALTER TABLE user_notifications ADD COLUMN ref_id BIGINT NULL',
            'CREATE TABLE remote_view_requests (
                id BIGSERIAL PRIMARY KEY,
                admin_user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                target_user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                status VARCHAR(20) NOT NULL,
                is_override SMALLINT NOT NULL DEFAULT 0,
                reason TEXT NOT NULL,
                created_at TIMESTAMP NOT NULL,
                responded_at TIMESTAMP NULL,
                expires_at TIMESTAMP NOT NULL
            )',
            'CREATE INDEX remote_view_requests_target ON remote_view_requests (target_user_id, created_at)',
        ],
        default => throw new RuntimeException('Unsupported database driver for remote view.'),
    };

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
};
