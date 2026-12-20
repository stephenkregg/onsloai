<?php

declare(strict_types=1);

namespace App\Auth\Policies;

final class AdminPolicy
{
    /** Platform administrators (admin_users.role_key = super_admin). */
    public static function access(array $user): bool
    {
        return (bool) ($user['is_admin'] ?? false);
    }
}
