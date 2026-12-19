<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

final class StoragePackageService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array{package_key: string, label: string, storage_gigabytes: int, price_cents: int, billing_interval: string}> */
    public static function all(): array
    {
        return [
            ['package_key' => 'storage_50gb', 'label' => '50 GB', 'storage_gigabytes' => 50, 'price_cents' => 6999, 'billing_interval' => 'month'],
            ['package_key' => 'storage_100gb', 'label' => '100 GB', 'storage_gigabytes' => 100, 'price_cents' => 12999, 'billing_interval' => 'month'],
            ['package_key' => 'storage_250gb', 'label' => '250 GB', 'storage_gigabytes' => 250, 'price_cents' => 24999, 'billing_interval' => 'month'],
            ['package_key' => 'storage_500gb', 'label' => '500 GB', 'storage_gigabytes' => 500, 'price_cents' => 46999, 'billing_interval' => 'month'],
        ];
    }

    /** @return array{package_key: string, label: string, storage_gigabytes: int, price_cents: int, billing_interval: string} */
    public static function get(string $packageKey): array
    {
        foreach (self::all() as $package) {
            if ($package['package_key'] === $packageKey) {
                return $package;
            }
        }

        throw new \InvalidArgumentException('Choose a valid storage package.');
    }

    /** @return list<array<string, mixed>> */
    public function subscriptionsForUser(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT package_key, storage_gigabytes, amount_cents, status, current_period_end, created_at
             FROM storage_addon_subscriptions
             WHERE user_id = :user_id
             ORDER BY created_at DESC, purchase_id DESC'
        );
        $statement->execute(['user_id' => $userId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
