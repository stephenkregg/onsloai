<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    if ($driver === 'sqlite') {
        $pdo->exec('ALTER TABLE appzone_items ADD COLUMN owner_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL');
        $pdo->exec('ALTER TABLE appzone_items ADD COLUMN is_premium INTEGER NOT NULL DEFAULT 0');
        $pdo->exec(
            'CREATE TABLE appzone_premium_subscriptions (
                purchase_id TEXT PRIMARY KEY,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                app_id INTEGER NOT NULL REFERENCES appzone_items(id) ON DELETE CASCADE,
                amount_cents INTEGER NOT NULL,
                status TEXT NOT NULL,
                stripe_subscription_id TEXT UNIQUE,
                stripe_checkout_session_id TEXT UNIQUE,
                checkout_url TEXT,
                expires_at INTEGER,
                stripe_event_created INTEGER,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
    } elseif ($driver === 'mysql') {
        $pdo->exec(
            'ALTER TABLE appzone_items
             ADD COLUMN owner_user_id BIGINT UNSIGNED NULL,
             ADD COLUMN is_premium TINYINT(1) NOT NULL DEFAULT 0,
             ADD INDEX appzone_items_owner (owner_user_id),
             ADD CONSTRAINT appzone_items_owner_fk FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE SET NULL'
        );
        $pdo->exec(
            'CREATE TABLE appzone_premium_subscriptions (
                purchase_id CHAR(32) PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                app_id BIGINT UNSIGNED NOT NULL,
                amount_cents BIGINT UNSIGNED NOT NULL,
                status VARCHAR(32) NOT NULL,
                stripe_subscription_id VARCHAR(255) NULL UNIQUE,
                stripe_checkout_session_id VARCHAR(255) NULL UNIQUE,
                checkout_url VARCHAR(2048) NULL,
                expires_at BIGINT NULL,
                stripe_event_created BIGINT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                INDEX appzone_premium_user_status (user_id, status),
                INDEX appzone_premium_app_status (app_id, status),
                CONSTRAINT appzone_premium_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT appzone_premium_app_fk FOREIGN KEY (app_id) REFERENCES appzone_items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } elseif ($driver === 'pgsql') {
        $pdo->exec('ALTER TABLE appzone_items ADD COLUMN owner_user_id BIGINT REFERENCES users(id) ON DELETE SET NULL');
        $pdo->exec('ALTER TABLE appzone_items ADD COLUMN is_premium BOOLEAN NOT NULL DEFAULT FALSE');
        $pdo->exec('CREATE INDEX appzone_items_owner ON appzone_items (owner_user_id)');
        $pdo->exec(
            'CREATE TABLE appzone_premium_subscriptions (
                purchase_id CHAR(32) PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                app_id BIGINT NOT NULL REFERENCES appzone_items(id) ON DELETE CASCADE,
                amount_cents BIGINT NOT NULL,
                status VARCHAR(32) NOT NULL,
                stripe_subscription_id VARCHAR(255) UNIQUE,
                stripe_checkout_session_id VARCHAR(255) UNIQUE,
                checkout_url VARCHAR(2048),
                expires_at BIGINT,
                stripe_event_created BIGINT,
                created_at TIMESTAMP NOT NULL,
                updated_at TIMESTAMP NOT NULL
            )'
        );
        $pdo->exec('CREATE INDEX appzone_premium_user_status ON appzone_premium_subscriptions (user_id, status)');
        $pdo->exec('CREATE INDEX appzone_premium_app_status ON appzone_premium_subscriptions (app_id, status)');
    } else {
        throw new RuntimeException('The configured database driver does not support AppZone premium listings.');
    }

    $pdo->exec("UPDATE appzone_items SET is_premium = TRUE WHERE name IN ('Research Desk', 'Design Studio', 'Project Flow', 'Insight Pro')");
};
