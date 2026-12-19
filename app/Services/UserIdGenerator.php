<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

final class UserIdGenerator
{
    private const CHARACTER_SETS = [
        '0123456789',
        'ABCDEFGHIJKLMNOPQRSTUVWXYZ',
        'abcdefghijklmnopqrstuvwxyz',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function generate(): string
    {
        $check = $this->pdo->prepare('SELECT 1 FROM users WHERE user_id = :user_id LIMIT 1');

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $candidate = '';
            foreach (self::CHARACTER_SETS as $characters) {
                for ($position = 0; $position < 4; $position++) {
                    $candidate .= $characters[random_int(0, strlen($characters) - 1)];
                }
            }

            $characters = str_split($candidate);
            for ($index = count($characters) - 1; $index > 0; $index--) {
                $swapIndex = random_int(0, $index);
                [$characters[$index], $characters[$swapIndex]] = [$characters[$swapIndex], $characters[$index]];
            }
            $candidate = implode('', $characters);

            $check->execute(['user_id' => $candidate]);
            if ($check->fetchColumn() === false) {
                return $candidate;
            }
        }

        throw new RuntimeException('Unable to generate a unique public user ID.');
    }
}
