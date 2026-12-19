<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $catalog = [
        [
            'name' => 'Design Studio',
            'description' => 'Create polished interface mockups and share design reviews with your team.',
            'launch_url' => 'https://example.com/apps/design-studio',
            'image_path' => '/assets/images/appzone/design-studio.svg',
            'price_cents' => 999,
        ],
        [
            'name' => 'Project Flow',
            'description' => 'Plan projects, coordinate tasks, and keep every team milestone on track.',
            'launch_url' => 'https://example.com/apps/project-flow',
            'image_path' => '/assets/images/appzone/project-flow.svg',
            'price_cents' => 699,
        ],
        [
            'name' => 'Insight Pro',
            'description' => 'Explore business metrics with clear dashboards and shareable reports.',
            'launch_url' => 'https://example.com/apps/insight-pro',
            'image_path' => '/assets/images/appzone/insight-pro.svg',
            'price_cents' => 1499,
        ],
    ];
    $now = gmdate('Y-m-d H:i:s');
    $find = $pdo->prepare('SELECT 1 FROM appzone_items WHERE name = :name LIMIT 1');
    $insert = $pdo->prepare(
        'INSERT INTO appzone_items
         (name, description, launch_url, image_path, price_cents, is_published, view_count, purchase_count, created_at, updated_at)
         VALUES (:name, :description, :launch_url, :image_path, :price_cents, 1, 0, 0, :created_at, :updated_at)'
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
            'image_path' => $app['image_path'],
            'price_cents' => $app['price_cents'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
