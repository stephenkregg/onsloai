<?php

declare(strict_types=1);

namespace App\Auth\Policies;

use App\Services\TeamService;

/**
 * Storage drives. $drive must come from StorageDriveService::driveForUser(), which already refuses drives
 * the member can't see (other Host Members' drives, drives not shared with them, suspended members).
 */
final class StoragePolicy
{
    public static function view(array $user, array $drive): bool
    {
        return in_array((string) ($drive['access_permission'] ?? ''), ['owner', 'write', 'read'], true);
    }

    /** Owners, and Team Members given "write" who are not Viewers. */
    public static function write(array $user, array $drive): bool
    {
        return in_array((string) ($drive['access_permission'] ?? ''), ['owner', 'write'], true);
    }

    /** Only the owning Host Member (with a paid plan) shares a drive or changes its access. */
    public static function manage(array $user, array $drive): bool
    {
        return (int) ($drive['owner_user_id'] ?? 0) === (int) $user['id'] && (new TeamService(app_db()))->isPaidHost((int) $user['id']);
    }
}
