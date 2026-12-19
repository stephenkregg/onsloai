<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

final class AiTokenPackageService
{
    /** @return array<string, array{package_key: string, label: string, tokens: int, price_cents: int}> */
    public static function all(): array
    {
        return [
            'tokens_10000' => [
                'package_key' => 'tokens_10000',
                'label' => '10,000 tokens',
                'tokens' => 10000,
                'price_cents' => 1999,
            ],
            'tokens_20000' => [
                'package_key' => 'tokens_20000',
                'label' => '20,000 tokens',
                'tokens' => 20000,
                'price_cents' => 3999,
            ],
            'tokens_50000' => [
                'package_key' => 'tokens_50000',
                'label' => '50,000 tokens',
                'tokens' => 50000,
                'price_cents' => 3999,
            ],
            'tokens_100000' => [
                'package_key' => 'tokens_100000',
                'label' => '100,000 tokens',
                'tokens' => 100000,
                'price_cents' => 6999,
            ],
        ];
    }

    /** @return array{package_key: string, label: string, tokens: int, price_cents: int} */
    public static function get(string $packageKey): array
    {
        $package = self::all()[$packageKey] ?? null;
        if ($package === null) {
            throw new InvalidArgumentException('Choose a valid AI token package.');
        }

        return $package;
    }
}
