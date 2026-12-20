<?php

declare(strict_types=1);

// Contacts app: each member's own address book. Only the owner can see their contacts.
// Rollback: DROP TABLE contacts;
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $id = match ($driver) {
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
        default => throw new RuntimeException('The configured database driver does not support Contacts.'),
    };
    $ref = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
    $time = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'DATETIME' : 'TIMESTAMP');
    $text = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(255)';
    $users = $driver === 'mysql' ? '' : ' REFERENCES users(id) ON DELETE CASCADE';

    $pdo->exec("CREATE TABLE contacts (
        id {$id},
        user_id {$ref} NOT NULL{$users},
        name {$text} NOT NULL,
        email {$text} NULL,
        phone {$text} NULL,
        company {$text} NULL,
        title {$text} NULL,
        address {$text} NULL,
        notes TEXT NULL,
        favorite INTEGER NOT NULL DEFAULT 0,
        member_user_id {$ref} NULL,
        created_at {$time} NOT NULL,
        updated_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE INDEX contacts_owner ON contacts (user_id, name)');
};
