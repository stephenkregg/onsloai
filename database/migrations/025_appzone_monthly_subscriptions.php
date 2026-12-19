<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    if ($driver === 'sqlite') {
        $pdo->exec('ALTER TABLE appzone_checkout_sessions ADD COLUMN stripe_subscription_id TEXT');
        $pdo->exec('ALTER TABLE appzone_checkout_sessions ADD COLUMN stripe_event_created INTEGER');
    } elseif ($driver === 'mysql') {
        $pdo->exec(
            'ALTER TABLE appzone_checkout_sessions
             ADD COLUMN stripe_subscription_id VARCHAR(255) NULL,
             ADD COLUMN stripe_event_created BIGINT NULL'
        );
    } elseif ($driver === 'pgsql') {
        $pdo->exec('ALTER TABLE appzone_checkout_sessions ADD COLUMN stripe_subscription_id VARCHAR(255)');
        $pdo->exec('ALTER TABLE appzone_checkout_sessions ADD COLUMN stripe_event_created BIGINT');
    } else {
        throw new RuntimeException('The configured database driver does not support AppZone subscriptions.');
    }

    $pdo->exec(
        'CREATE UNIQUE INDEX appzone_checkout_subscription_unique
         ON appzone_checkout_sessions (stripe_subscription_id)'
    );
};
