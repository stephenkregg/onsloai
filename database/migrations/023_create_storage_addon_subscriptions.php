<?php

declare(strict_types=1);

use App\Services\MembershipPlanService;

return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $statement = match ($driver) {
        'sqlite' => 'CREATE TABLE storage_addon_subscriptions (
            purchase_id TEXT PRIMARY KEY,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            package_key TEXT NOT NULL,
            storage_gigabytes INTEGER NOT NULL,
            amount_cents INTEGER NOT NULL,
            status TEXT NOT NULL,
            stripe_subscription_id TEXT UNIQUE,
            stripe_checkout_session_id TEXT UNIQUE,
            checkout_url TEXT,
            expires_at INTEGER,
            current_period_end TEXT,
            stripe_event_created INTEGER,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )',
        'mysql' => 'CREATE TABLE storage_addon_subscriptions (
            purchase_id CHAR(32) PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            package_key VARCHAR(32) NOT NULL,
            storage_gigabytes INT UNSIGNED NOT NULL,
            amount_cents INT UNSIGNED NOT NULL,
            status VARCHAR(32) NOT NULL,
            stripe_subscription_id VARCHAR(255) NULL UNIQUE,
            stripe_checkout_session_id VARCHAR(255) NULL UNIQUE,
            checkout_url TEXT NULL,
            expires_at BIGINT NULL,
            current_period_end DATETIME NULL,
            stripe_event_created BIGINT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            INDEX storage_addon_user_status (user_id, status),
            CONSTRAINT storage_addon_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'pgsql' => 'CREATE TABLE storage_addon_subscriptions (
            purchase_id CHAR(32) PRIMARY KEY,
            user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            package_key VARCHAR(32) NOT NULL,
            storage_gigabytes INTEGER NOT NULL,
            amount_cents INTEGER NOT NULL,
            status VARCHAR(32) NOT NULL,
            stripe_subscription_id VARCHAR(255) UNIQUE,
            stripe_checkout_session_id VARCHAR(255) UNIQUE,
            checkout_url TEXT,
            expires_at BIGINT,
            current_period_end TIMESTAMP,
            stripe_event_created BIGINT,
            created_at TIMESTAMP NOT NULL,
            updated_at TIMESTAMP NOT NULL
        )',
        default => throw new \RuntimeException('The configured database driver does not support storage subscriptions.'),
    };
    $pdo->exec($statement);
    if ($driver !== 'mysql') {
        $pdo->exec('CREATE INDEX storage_addon_user_status ON storage_addon_subscriptions (user_id, status)');
    }

    $activeMembers = $pdo->prepare(
        'SELECT user_id FROM memberships WHERE plan_key = :plan_key AND status IN (:active, :trialing)'
    );
    $activeMembers->execute(['plan_key' => 'pro', 'active' => 'active', 'trialing' => 'trialing']);
    $plans = new MembershipPlanService($pdo);
    $quota = $plans->get('pro')['storage_quota_bytes'];
    foreach ($activeMembers->fetchAll(PDO::FETCH_COLUMN) as $userId) {
        $plans->synchronizeStorageQuota((int) $userId, $quota);
    }
};
