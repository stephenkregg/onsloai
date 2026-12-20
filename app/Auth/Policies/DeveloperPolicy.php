<?php

declare(strict_types=1);

namespace App\Auth\Policies;

use App\Services\NavigationService;
use App\Services\RoleService;

final class DeveloperPolicy
{
    /**
     * Admins and Authorized Developers can always use developer tools. While Admin → Members does not
     * require approval (the default), installing ONSLO Developer from AppZone is enough, as before.
     */
    public static function access(array $user): bool
    {
        if (AdminPolicy::access($user)) {
            return true;
        }
        $roles = new RoleService(app_db());
        if ($roles->has((int) $user['id'], RoleService::DEVELOPER)) {
            return true;
        }

        return !$roles->developerApprovalRequired() && NavigationService::developerIsInstalled(app_db(), (int) $user['id']);
    }

    /** Only the app's owner (or an admin) can change an AppZone app. */
    public static function manageApp(array $user, array $app): bool
    {
        return AdminPolicy::access($user)
            || (self::access($user) && isset($app['owner_user_id']) && (int) $app['owner_user_id'] === (int) $user['id']);
    }
}
