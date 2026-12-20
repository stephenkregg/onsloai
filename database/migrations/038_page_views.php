<?php

declare(strict_types=1);

// Page views for System Overview: one row per page per hour (no visitor data, no IP addresses).
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $time = match ($driver) {
        'sqlite' => 'TEXT',
        'mysql' => 'DATETIME',
        default => 'TIMESTAMP',
    };
    $pdo->exec(
        "CREATE TABLE page_view_hours (
            hour_start {$time} NOT NULL,
            path VARCHAR(190) NOT NULL,
            views INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (hour_start, path)
        )"
    );
};
