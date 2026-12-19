<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $statement = match ($driver) {
        'sqlite' => 'ALTER TABLE appzone_items ADD COLUMN image_path TEXT',
        'mysql' => 'ALTER TABLE appzone_items ADD COLUMN image_path VARCHAR(500) NULL',
        'pgsql' => 'ALTER TABLE appzone_items ADD COLUMN image_path VARCHAR(500)',
        default => throw new RuntimeException('Unsupported migration database driver.'),
    };
    $pdo->exec($statement);

    $pdo->exec(
        "UPDATE appzone_items
         SET image_path = CASE
             WHEN launch_url = '/developer' THEN '/assets/images/appzone/developer.svg'
             WHEN launch_url = '/codebase' THEN '/assets/images/appzone/codebase.svg'
             WHEN launch_url LIKE '%research-desk' THEN '/assets/images/appzone/research-desk.svg'
             WHEN launch_url = '/wordbase' THEN '/assets/images/appzone/wordbase.svg'
             WHEN launch_url = '/spreadsheets' THEN '/assets/images/appzone/spreadsheets.svg'
             ELSE '/assets/images/appzone/default.svg'
         END
         WHERE image_path IS NULL OR image_path = ''"
    );
};
