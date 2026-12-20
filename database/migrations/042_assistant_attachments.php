<?php

declare(strict_types=1);

// Assistant upgrade:
//   ai_attachments  images, videos, camera photos and documents members attach, and pictures the Assistant creates
//   ai_shares       share links a member makes for one Assistant answer (read-only page, can be removed)
// Rollback: DROP TABLE ai_shares; DROP TABLE ai_attachments; and delete var/assistant/.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $id = match ($driver) {
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
        default => throw new RuntimeException('The configured database driver does not support Assistant attachments.'),
    };
    $ref = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
    $time = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'DATETIME' : 'TIMESTAMP');
    $text = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(255)';
    $short = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(32)';
    $users = $driver === 'mysql' ? '' : ' REFERENCES users(id) ON DELETE CASCADE';

    $pdo->exec("CREATE TABLE ai_attachments (
        id {$id},
        user_id {$ref} NOT NULL{$users},
        conversation_id {$ref} NULL,
        message_id {$ref} NULL,
        kind {$short} NOT NULL,
        file_name {$text} NOT NULL,
        mime {$text} NOT NULL,
        bytes BIGINT NOT NULL DEFAULT 0,
        path {$text} NOT NULL,
        prompt {$text} NULL,
        created_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE INDEX ai_attachments_message ON ai_attachments (message_id)');
    $pdo->exec('CREATE INDEX ai_attachments_user ON ai_attachments (user_id, created_at)');

    $pdo->exec("CREATE TABLE ai_shares (
        id {$id},
        token {$short} NOT NULL,
        user_id {$ref} NOT NULL{$users},
        message_id {$ref} NOT NULL,
        created_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE UNIQUE INDEX ai_shares_token ON ai_shares (token)');
    $pdo->exec('CREATE INDEX ai_shares_message ON ai_shares (message_id)');
};
