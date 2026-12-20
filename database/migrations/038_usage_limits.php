<?php

declare(strict_types=1);

// Storage and Assistant usage limits.
// usage_blocked_since: when the account first reached 100% of its storage or Assistant tokens (cleared once it's back under).
// deletion_flagged_at: set 30 days later if the member still hasn't upgraded, so an admin can review the account.
// Nothing is ever deleted automatically. Rollback: see docs/identity-rollback.md.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $time = match ($driver) {
        'sqlite' => 'TEXT',
        'mysql' => 'DATETIME',
        'pgsql' => 'TIMESTAMP',
        default => throw new RuntimeException('The configured database driver does not support usage limits.'),
    };
    $pdo->exec("ALTER TABLE users ADD COLUMN usage_blocked_since {$time} NULL");
    $pdo->exec("ALTER TABLE users ADD COLUMN deletion_flagged_at {$time} NULL");
};
