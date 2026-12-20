<?php

declare(strict_types=1);

namespace App\Auth\Policies;

use App\Services\MembershipPlanService;

final class PlanPolicy
{
    /** A feature switch from the member's plan: free_app_downloads, paid_app_downloads, team_messaging, support. */
    public static function feature(array $user, string $feature): bool
    {
        return (new MembershipPlanService(app_db()))->allows((int) $user['id'], $feature);
    }
}
