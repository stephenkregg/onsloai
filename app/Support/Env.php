<?php

declare(strict_types=1);

namespace App\Support;

final class Env
{
    public static function load(string $path): void
    {
        foreach (self::parse($path) as $key => $value) {
            if (getenv($key) !== false) {
                continue;
            }
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    /**
     * Reads a .env file into key => value without changing this process's environment
     * (used to read the live site's settings from the builder site).
     *
     * @return array<string, string>
     */
    public static function parse(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $values = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            if (!str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if ($key === '' || array_key_exists($key, $values)) {
                continue;
            }

            $value = self::stripInlineComment(trim($value));
            if (strlen($value) >= 2 && (
                ($value[0] === '"' && $value[-1] === '"')
                || ($value[0] === "'" && $value[-1] === "'")
            )) {
                $value = substr($value, 1, -1);
            }
            $values[$key] = $value;
        }

        return $values;
    }

    private static function stripInlineComment(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return $value;
        }

        $length = strlen($value);
        $quote = null;
        $escaped = false;

        for ($index = 0; $index < $length; $index++) {
            $char = $value[$index];
            if ($escaped) {
                $escaped = false;
                continue;
            }

            if ($char === '\\') {
                $escaped = true;
                continue;
            }

            if (($char === '"' || $char === "'") && ($quote === null || $quote === $char)) {
                $quote = $quote === $char ? null : $char;
                continue;
            }

            if ($quote === null && $char === '#') {
                return trim(substr($value, 0, $index));
            }
        }

        return $value;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);

        return $value === false ? $default : $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }
}
