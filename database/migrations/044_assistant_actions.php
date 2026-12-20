<?php

declare(strict_types=1);

// Assistant actions waiting for the member's Confirm (send a message, change or cancel an event),
// and thumbs-up / thumbs-down feedback on answers.
// Rollback: DROP TABLE ai_pending_actions; DROP TABLE ai_feedback;
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $id = match ($driver) {
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
        default => throw new RuntimeException('The configured database driver does not support Assistant actions.'),
    };
    $ref = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
    $time = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'DATETIME' : 'TIMESTAMP');
    $short = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(40)';
    $text = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(500)';
    $users = $driver === 'mysql' ? '' : ' REFERENCES users(id) ON DELETE CASCADE';

    $pdo->exec("CREATE TABLE ai_pending_actions (
        id {$id},
        user_id {$ref} NOT NULL{$users},
        conversation_id {$ref} NULL,
        kind {$short} NOT NULL,
        payload TEXT NOT NULL,
        status {$short} NOT NULL,
        result {$text} NULL,
        created_at {$time} NOT NULL,
        resolved_at {$time} NULL
    )");
    $pdo->exec('CREATE INDEX ai_pending_actions_user ON ai_pending_actions (user_id, status)');

    $pdo->exec("CREATE TABLE ai_feedback (
        id {$id},
        user_id {$ref} NOT NULL{$users},
        message_id {$ref} NOT NULL,
        rating {$short} NOT NULL,
        created_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE UNIQUE INDEX ai_feedback_unique ON ai_feedback (user_id, message_id)');
};
