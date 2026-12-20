<?php

declare(strict_types=1);

namespace App\Auth\Policies;

use App\Services\TeamService;

/**
 * Teams. A Host Member owns the team. Team Managers can invite, remove, suspend and change roles of
 * Members and Viewers, but never of the Host or other Managers. Nobody can act on themselves, and
 * every check looks the member up inside the actor's own team, so ids from another team never match.
 */
final class TeamPolicy
{
    public const ROLES = ['manager' => 'Manager', 'member' => 'Member', 'viewer' => 'Viewer'];

    /** The signed-in user is the Host of $teamId. */
    public static function host(array $user, int $teamId): bool
    {
        $membership = (new TeamService(app_db()))->membership((int) $user['id']);

        return $membership !== null && $membership['team_id'] === $teamId && $membership['role_key'] === 'host';
    }

    /** Host, or an active Team Manager, of $teamId. */
    public static function manage(array $user, int $teamId): bool
    {
        $membership = (new TeamService(app_db()))->membership((int) $user['id']);

        return $membership !== null && $membership['team_id'] === $teamId && $membership['status'] === 'active'
            && ($membership['role_key'] === 'host' || $membership['member_role'] === 'manager');
    }

    /** $member is a row from TeamService::member(). */
    public static function manageMember(array $user, array $member): bool
    {
        if ((int) $member['user_id'] === (int) $user['id'] || $member['role_key'] === 'host'
            || !self::manage($user, (int) $member['team_id'])) {
            return false;
        }

        return self::host($user, (int) $member['team_id']) || $member['member_role'] !== 'manager';
    }

    /** Only the Host can make someone a Manager. */
    public static function assignRole(array $user, array $member, string $role): bool
    {
        return isset(self::ROLES[$role]) && self::manageMember($user, $member)
            && ($role !== 'manager' || self::host($user, (int) $member['team_id']));
    }

    public static function viewActivity(array $user, int $teamId): bool
    {
        return self::manage($user, $teamId);
    }
}
