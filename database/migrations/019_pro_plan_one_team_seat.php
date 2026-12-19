<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $statement = $pdo->prepare(
        'UPDATE membership_plans
         SET team_seats = :team_seats, updated_at = :updated_at
         WHERE plan_key = :plan_key'
    );
    $statement->execute([
        'team_seats' => 1,
        'updated_at' => gmdate('Y-m-d H:i:s'),
        'plan_key' => 'pro',
    ]);
};
