<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Storage folder paths. A folder inside another folder is stored by its path: "Projects/2027/Designs".
 * Each name uses letters, numbers, spaces, - and _ (up to 64 characters); up to 8 levels; 128 characters in all.
 */
final class FolderPath
{
    public const MAX_DEPTH = 8;
    public const MAX_LENGTH = 128;
    private const SEGMENT = '/\A[A-Za-z0-9 _-]{1,64}\z/';

    public static function isValidName(string $name): bool
    {
        return preg_match(self::SEGMENT, $name) === 1 && trim($name) === $name && $name !== '.' && $name !== '..';
    }

    public static function isValid(string $path): bool
    {
        if ($path === '' || strlen($path) > self::MAX_LENGTH) {
            return false;
        }
        $segments = explode('/', $path);
        if (count($segments) > self::MAX_DEPTH) {
            return false;
        }
        foreach ($segments as $segment) {
            if (!self::isValidName($segment)) {
                return false;
            }
        }

        return true;
    }

    public static function assertValid(string $path): void
    {
        if (!self::isValid($path)) {
            throw new RuntimeException('Folder names may contain letters, numbers, spaces, hyphens, and underscores only.');
        }
    }

    /** "Projects/2027" → "Projects"; top-level folders → "" */
    public static function parent(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? '' : substr($path, 0, $slash);
    }

    /** "Projects/2027" → "2027" */
    public static function name(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? $path : substr($path, $slash + 1);
    }

    /** "Projects/2027" → "Projects" */
    public static function root(string $path): string
    {
        $slash = strpos($path, '/');

        return $slash === false ? $path : substr($path, 0, $slash);
    }

    public static function join(string $parent, string $name): string
    {
        return $parent === '' ? $name : $parent . '/' . $name;
    }

    public static function depth(string $path): int
    {
        return substr_count($path, '/') + 1;
    }

    /** True when $path is $ancestor itself or anywhere inside it. */
    public static function isWithin(string $path, string $ancestor): bool
    {
        return $path === $ancestor || str_starts_with($path, $ancestor . '/');
    }

    /**
     * The folder and every folder inside it, from a drive's folder list; parents before children.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    public static function tree(array $folders, string $path): array
    {
        $tree = array_values(array_filter($folders, static fn (string $folder): bool => self::isWithin($folder, $path)));
        usort($tree, static fn (string $a, string $b): int => [self::depth($a), $a] <=> [self::depth($b), $b]);

        return $tree;
    }

    /**
     * Folders directly inside $parent ("" = the top level).
     *
     * @param list<string> $folders
     * @return list<string>
     */
    public static function children(array $folders, string $parent): array
    {
        return array_values(array_filter(
            $folders,
            static fn (string $folder): bool => self::parent($folder) === $parent
        ));
    }

    /** Moves a path from one parent to another: rebase("A/B/C", "A/B", "X/B") = "X/B/C". */
    public static function rebase(string $path, string $from, string $to): string
    {
        return $path === $from ? $to : $to . substr($path, strlen($from));
    }
}
