<?php

declare(strict_types=1);

use App\Services\UserIdGenerator;

return static function (PDO $pdo): void {
    $users = $pdo->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $update = $pdo->prepare('UPDATE users SET user_id = :user_id WHERE id = :id');
    $generator = new UserIdGenerator($pdo);

    foreach ($users as $id) {
        $update->execute([
            'user_id' => $generator->generate(),
            'id' => (int) $id,
        ]);
    }
};
