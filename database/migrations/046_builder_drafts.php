<?php

declare(strict_types=1);

// Website builder (admin-only Assistant mode): file changes the AI has drafted in a chat,
// waiting for the admin to review and save them to a claude/ branch on GitHub.
// Rollback: DROP TABLE ai_builder_drafts;
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $id = match ($driver) {
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
        default => throw new RuntimeException('The configured database driver does not support builder drafts.'),
    };
    $ref = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
    $time = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'DATETIME' : 'TIMESTAMP');
    $path = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(300)';
    $long = $driver === 'mysql' ? 'LONGTEXT' : 'TEXT';
    $short = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(80)';

    $pdo->exec("CREATE TABLE ai_builder_drafts (
        id {$id},
        user_id {$ref} NOT NULL,
        draft_key {$short} NOT NULL,
        path {$path} NOT NULL,
        content {$long} NULL,
        original {$long} NULL,
        is_delete INTEGER NOT NULL DEFAULT 0,
        saved_branch {$short} NULL,
        updated_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE UNIQUE INDEX ai_builder_drafts_file ON ai_builder_drafts (draft_key, path)');
};
