<?php

declare(strict_types=1);

// Platform shell: notification categories and links (the bell in the top header), and richer
// activity events (which app, what happened, where to open it). All new columns are nullable,
// so existing rows and older code keep working. (Both tables are already indexed on user and time.)
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    $statements = match ($driver) {
        'sqlite' => [
            'ALTER TABLE user_notifications ADD COLUMN category TEXT NULL',
            'ALTER TABLE user_notifications ADD COLUMN link_url TEXT NULL',
            'ALTER TABLE activity_events ADD COLUMN app_id TEXT NULL',
            'ALTER TABLE activity_events ADD COLUMN subject TEXT NULL',
            'ALTER TABLE activity_events ADD COLUMN link_url TEXT NULL',
        ],
        'mysql' => [
            'ALTER TABLE user_notifications ADD COLUMN category VARCHAR(40) NULL, ADD COLUMN link_url VARCHAR(500) NULL',
            'ALTER TABLE activity_events ADD COLUMN app_id VARCHAR(80) NULL, ADD COLUMN subject VARCHAR(255) NULL, ADD COLUMN link_url VARCHAR(500) NULL',
        ],
        'pgsql' => [
            'ALTER TABLE user_notifications ADD COLUMN category VARCHAR(40) NULL',
            'ALTER TABLE user_notifications ADD COLUMN link_url VARCHAR(500) NULL',
            'ALTER TABLE activity_events ADD COLUMN app_id VARCHAR(80) NULL',
            'ALTER TABLE activity_events ADD COLUMN subject VARCHAR(255) NULL',
            'ALTER TABLE activity_events ADD COLUMN link_url VARCHAR(500) NULL',
        ],
        default => throw new RuntimeException('Unsupported database driver for the platform shell.'),
    };

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
};
