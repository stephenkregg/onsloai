<?php

declare(strict_types=1);

// Assistant projects: members group chats into named projects they can rename.
//   ai_projects                  one row per project
//   ai_conversations.project_id  the project a chat belongs to (empty = no project)
// Rollback: DROP TABLE ai_projects; ALTER TABLE ai_conversations DROP COLUMN project_id;
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $id = match ($driver) {
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
        default => throw new RuntimeException('The configured database driver does not support Assistant projects.'),
    };
    $ref = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
    $time = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'DATETIME' : 'TIMESTAMP');
    $text = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(80)';
    $users = $driver === 'mysql' ? '' : ' REFERENCES users(id) ON DELETE CASCADE';

    $pdo->exec("CREATE TABLE ai_projects (
        id {$id},
        user_id {$ref} NOT NULL{$users},
        name {$text} NOT NULL,
        created_at {$time} NOT NULL,
        updated_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE INDEX ai_projects_user ON ai_projects (user_id, name)');
    $pdo->exec("ALTER TABLE ai_conversations ADD COLUMN project_id {$ref} NULL");
    $pdo->exec('CREATE INDEX ai_conversations_project ON ai_conversations (project_id)');
};
