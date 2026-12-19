<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $statement = match ($driver) {
        'sqlite' => 'CREATE TABLE calendar_access (
            calendar_id INTEGER NOT NULL REFERENCES user_calendars(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            created_at TEXT NOT NULL,
            PRIMARY KEY (calendar_id, user_id)
        )',
        'mysql' => 'CREATE TABLE calendar_access (
            calendar_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (calendar_id, user_id),
            CONSTRAINT calendar_access_calendar_fk FOREIGN KEY (calendar_id) REFERENCES user_calendars(id) ON DELETE CASCADE,
            CONSTRAINT calendar_access_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'pgsql' => 'CREATE TABLE calendar_access (
            calendar_id BIGINT NOT NULL REFERENCES user_calendars(id) ON DELETE CASCADE,
            user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            created_at TIMESTAMP NOT NULL,
            PRIMARY KEY (calendar_id, user_id)
        )',
        default => throw new RuntimeException('Unsupported migration database driver.'),
    };

    $pdo->exec($statement);
};
