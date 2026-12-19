<?php

declare(strict_types=1);

// Support tickets: members open tickets from Help; admins answer them in Super Admin → Support Tickets.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    $statements = match ($driver) {
        'sqlite' => [
            'CREATE TABLE support_tickets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                subject TEXT NOT NULL,
                category TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT \'new\',
                auto_replied INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                last_member_message_at TEXT NOT NULL,
                admin_read_at TEXT NULL,
                member_read_at TEXT NULL,
                closed_at TEXT NULL
            )',
            'CREATE INDEX support_tickets_status ON support_tickets (status, last_member_message_at)',
            'CREATE INDEX support_tickets_user ON support_tickets (user_id, updated_at)',
            'CREATE TABLE support_ticket_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ticket_id INTEGER NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
                sender_user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
                is_admin INTEGER NOT NULL DEFAULT 0,
                is_auto INTEGER NOT NULL DEFAULT 0,
                body TEXT NOT NULL,
                created_at TEXT NOT NULL
            )',
            'CREATE INDEX support_ticket_messages_ticket ON support_ticket_messages (ticket_id, created_at)',
        ],
        'mysql' => [
            'CREATE TABLE support_tickets (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                subject VARCHAR(200) NOT NULL,
                category VARCHAR(40) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT \'new\',
                auto_replied TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                last_member_message_at DATETIME NOT NULL,
                admin_read_at DATETIME NULL,
                member_read_at DATETIME NULL,
                closed_at DATETIME NULL,
                INDEX support_tickets_status (status, last_member_message_at),
                INDEX support_tickets_user (user_id, updated_at),
                CONSTRAINT support_tickets_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE support_ticket_messages (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                ticket_id BIGINT UNSIGNED NOT NULL,
                sender_user_id BIGINT UNSIGNED NULL,
                is_admin TINYINT(1) NOT NULL DEFAULT 0,
                is_auto TINYINT(1) NOT NULL DEFAULT 0,
                body TEXT NOT NULL,
                created_at DATETIME NOT NULL,
                INDEX support_ticket_messages_ticket (ticket_id, created_at),
                CONSTRAINT support_ticket_messages_ticket_fk FOREIGN KEY (ticket_id) REFERENCES support_tickets(id) ON DELETE CASCADE,
                CONSTRAINT support_ticket_messages_sender_fk FOREIGN KEY (sender_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'pgsql' => [
            'CREATE TABLE support_tickets (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                subject VARCHAR(200) NOT NULL,
                category VARCHAR(40) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT \'new\',
                auto_replied SMALLINT NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL,
                updated_at TIMESTAMP NOT NULL,
                last_member_message_at TIMESTAMP NOT NULL,
                admin_read_at TIMESTAMP NULL,
                member_read_at TIMESTAMP NULL,
                closed_at TIMESTAMP NULL
            )',
            'CREATE INDEX support_tickets_status ON support_tickets (status, last_member_message_at)',
            'CREATE INDEX support_tickets_user ON support_tickets (user_id, updated_at)',
            'CREATE TABLE support_ticket_messages (
                id BIGSERIAL PRIMARY KEY,
                ticket_id BIGINT NOT NULL REFERENCES support_tickets(id) ON DELETE CASCADE,
                sender_user_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
                is_admin SMALLINT NOT NULL DEFAULT 0,
                is_auto SMALLINT NOT NULL DEFAULT 0,
                body TEXT NOT NULL,
                created_at TIMESTAMP NOT NULL
            )',
            'CREATE INDEX support_ticket_messages_ticket ON support_ticket_messages (ticket_id, created_at)',
        ],
        default => throw new RuntimeException('Unsupported database driver for support tickets.'),
    };

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
};
