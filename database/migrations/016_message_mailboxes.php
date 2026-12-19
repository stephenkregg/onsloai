<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $type = match ($driver) {
        'sqlite' => 'TEXT',
        'mysql' => 'DATETIME',
        'pgsql' => 'TIMESTAMP',
        default => throw new RuntimeException('The configured database driver does not support Messenger mailboxes.'),
    };

    foreach (['sender_trashed_at', 'sender_deleted_at', 'recipient_trashed_at', 'recipient_deleted_at'] as $column) {
        $pdo->exec("ALTER TABLE messages ADD COLUMN {$column} {$type} NULL");
    }
};
