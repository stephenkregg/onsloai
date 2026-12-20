<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Central authorization, in the style of Laravel's Gate.
 *
 *   Gate::define('team.manage', [TeamPolicy::class, 'manage']);
 *   Gate::allows($user, 'storage.write', $drive);   // true / false
 *   Gate::authorize($user, 'team.member.remove', $member); // throws AuthorizationException
 *
 * Abilities are registered in app/Auth/abilities.php. Every check runs on the server; the browser
 * only ever sends ids, and policies look the real records up and compare them with the signed-in account.
 * There is deliberately no "admins can do anything" shortcut: platform admins get admin abilities,
 * not access to members' private files or teams.
 */
final class Gate
{
    /** @var array<string, callable> */
    private static array $abilities = [];
    private static bool $loaded = false;

    public static function define(string $ability, callable $check): void
    {
        self::$abilities[$ability] = $check;
    }

    /** @param array<string, mixed>|null $user the signed-in user (current_user()) or null for visitors */
    public static function allows(?array $user, string $ability, mixed ...$arguments): bool
    {
        self::load();
        if ($user === null || !isset(self::$abilities[$ability])) {
            return false; // unknown abilities are denied, never allowed by accident
        }

        return (bool) (self::$abilities[$ability])($user, ...$arguments);
    }

    public static function denies(?array $user, string $ability, mixed ...$arguments): bool
    {
        return !self::allows($user, $ability, ...$arguments);
    }

    /** @throws AuthorizationException */
    public static function authorize(?array $user, string $ability, mixed ...$arguments): void
    {
        if (!self::allows($user, $ability, ...$arguments)) {
            throw new AuthorizationException();
        }
    }

    /** @return list<string> */
    public static function abilities(): array
    {
        self::load();

        return array_keys(self::$abilities);
    }

    private static function load(): void
    {
        if (!self::$loaded) {
            self::$loaded = true;
            require __DIR__ . '/abilities.php';
        }
    }
}
