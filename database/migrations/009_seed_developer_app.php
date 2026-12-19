<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $catalog = [
        [
            'name' => 'ONSLO Developer',
            'description' => 'Developer documentation and package standards for ONSLO AI apps.',
            'launch_url' => '/developer',
            'price_cents' => 0,
        ],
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
    $insert = $pdo->prepare(
        'INSERT INTO appzone_items
         (name, description, launch_url, price_cents, is_published, view_count, purchase_count, created_at, updated_at)
         VALUES (:name, :description, :launch_url, :price_cents, :is_published, :view_count, :purchase_count, :created_at, :updated_at)'
    );

    foreach ($catalog as $entry) {
        $existing = $pdo->prepare('SELECT 1 FROM appzone_items WHERE name = :name LIMIT 1');
        $existing->execute(['name' => $entry['name']]);
        if ($existing->fetchColumn() !== false) {
            continue;
        }

        $insert->execute([
            'name' => $entry['name'],
            'description' => $entry['description'],
            'launch_url' => $entry['launch_url'],
            'price_cents' => $entry['price_cents'],
            'is_published' => 1,
            'view_count' => 0,
            'purchase_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
