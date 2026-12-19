<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOException;

/**
 * Each member's preferences (user_preferences.preferences_json), shared by every app: theme,
 * sidebar state, notification choices, app settings. Reads are cached for the request, and a
 * write changes only the keys it names, so apps never overwrite each other's settings.
 *
 * Keys are dotted, e.g. "shell.sidebar_collapsed" or "notifications.messages".
 */
final class PreferenceService
{
    /** @var array<int, array<string, mixed>> */
    private static array $cache = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function get(int $userId, string $key, mixed $default = null): mixed
    {
        $value = $this->all($userId);
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    /** @param array<string, mixed> $values dotted key => value; null removes the key */
    public function set(int $userId, array $values): void
    {
        $statement = $this->pdo->prepare('SELECT preferences_json FROM user_preferences WHERE user_id = :user_id');
        $statement->execute(['user_id' => $userId]);
        $json = $statement->fetchColumn();
        $preferences = $json === false ? [] : json_decode((string) $json, true);
        $preferences = is_array($preferences) ? $preferences : [];

        foreach ($values as $key => $value) {
            $parts = explode('.', (string) $key);
            $last = array_pop($parts);
            $node = &$preferences;
            foreach ($parts as $part) {
                if (!isset($node[$part]) || !is_array($node[$part])) {
                    $node[$part] = [];
                }
                $node = &$node[$part];
            }
            if ($value === null) {
                unset($node[$last]);
            } else {
                $node[$last] = $value;
            }
            unset($node);
        }

        $encoded = json_encode($preferences, JSON_THROW_ON_ERROR);
        $now = gmdate('Y-m-d H:i:s');
        if ($json === false) {
            $this->pdo->prepare('INSERT INTO user_preferences (user_id, preferences_json, created_at, updated_at) VALUES (:user_id, :json, :now, :now2)')
                ->execute(['user_id' => $userId, 'json' => $encoded, 'now' => $now, 'now2' => $now]);
        } else {
            $this->pdo->prepare('UPDATE user_preferences SET preferences_json = :json, updated_at = :now WHERE user_id = :user_id')
                ->execute(['json' => $encoded, 'now' => $now, 'user_id' => $userId]);
        }
        self::$cache[$userId] = $preferences;
    }

    /** @return array<string, mixed> */
    public function all(int $userId): array
    {
        if (!isset(self::$cache[$userId])) {
            try {
                $statement = $this->pdo->prepare('SELECT preferences_json FROM user_preferences WHERE user_id = :user_id');
                $statement->execute(['user_id' => $userId]);
                $decoded = json_decode((string) $statement->fetchColumn(), true);
                self::$cache[$userId] = is_array($decoded) ? $decoded : [];
            } catch (PDOException) {
                self::$cache[$userId] = [];
            }
        }

        return self::$cache[$userId];
    }

    /** Forget cached values (tests, or after another service wrote preferences directly). */
    public static function flush(): void
    {
        self::$cache = [];
    }
}
