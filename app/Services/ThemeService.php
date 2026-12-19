<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Each member's ONSLO theme. Dark is the official appearance and the default for every member
 * until they choose otherwise. Stored as "theme" in user_preferences.preferences_json, so no
 * schema change is needed.
 */
final class ThemeService
{
    public const DARK = 'dark';
    public const LIGHT = 'light';
    public const THEMES = [self::DARK, self::LIGHT];
    public const DEFAULT = self::DARK;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function isValid(mixed $theme): bool
    {
        return is_string($theme) && in_array($theme, self::THEMES, true);
    }

    public function forUser(int $userId): string
    {
        $theme = (new PreferenceService($this->pdo))->get($userId, 'theme');

        return self::isValid($theme) ? $theme : self::DEFAULT;
    }

    public function save(int $userId, string $theme): void
    {
        if (!self::isValid($theme)) {
            throw new \InvalidArgumentException('Unknown theme.');
        }
        (new PreferenceService($this->pdo))->set($userId, ['theme' => $theme]);
    }
}
