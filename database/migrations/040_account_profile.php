<?php

declare(strict_types=1);

// Account page: profile pictures. The picture itself lives in var/avatars/<user id>.jpg (private, never uploaded by
// deploys); this column records when it last changed so pages can show the new one. Rollback: docs/identity-rollback.md.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $time = match ($driver) {
        'sqlite' => 'TEXT',
        'mysql' => 'DATETIME',
        'pgsql' => 'TIMESTAMP',
        default => throw new RuntimeException('The configured database driver does not support profile pictures.'),
    };
    $pdo->exec("ALTER TABLE users ADD COLUMN avatar_updated_at {$time} NULL");
};
