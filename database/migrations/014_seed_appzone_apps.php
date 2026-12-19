<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec("UPDATE appzone_items SET is_published = 0 WHERE launch_url IN ('/dashboard', '/settings')");

    $catalog = [
        [
            'name' => 'Wordbase',
            'description' => 'Write and organize documents, notes, and project plans.',
            'launch_url' => '/wordbase',
            'price_cents' => 0,
        ],
        [
            'name' => 'Spreadsheets',
            'description' => 'Organize tables, budgets, and calculations in your workspace.',
            'launch_url' => '/spreadsheets',
            'price_cents' => 0,
        ],
        [
            'name' => 'Codebase',
            'description' => 'Keep code projects and development notes organized.',
            'launch_url' => '/codebase',
            'price_cents' => 0,
        ],
        [
            'name' => 'Research Desk',
            'description' => 'A demo paid app listing for researching and organizing project references.',
            'launch_url' => 'https://example.com/apps/research-desk',
            'price_cents' => 499,
        ],
    ];
    $now = gmdate('Y-m-d H:i:s');
    $find = $pdo->prepare('SELECT 1 FROM appzone_items WHERE name = :name LIMIT 1');
    $insert = $pdo->prepare(
        'INSERT INTO appzone_items
         (name, description, launch_url, price_cents, is_published, view_count, purchase_count, created_at, updated_at)
         VALUES (:name, :description, :launch_url, :price_cents, 1, 0, 0, :created_at, :updated_at)'
    );

    foreach ($catalog as $app) {
        $find->execute(['name' => $app['name']]);
        if ($find->fetchColumn() !== false) {
            continue;
        }
        $insert->execute([
            'name' => $app['name'],
            'description' => $app['description'],
            'launch_url' => $app['launch_url'],
            'price_cents' => $app['price_cents'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
