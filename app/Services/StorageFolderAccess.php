<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOException;

/**
 * What a member may do in one storage folder. The single source for Storage, search and file
 * references: drive owners can do everything; others follow a per-folder override if one is
 * set, otherwise their drive access (write = everything, read = read + download).
 */
final class StorageFolderAccess
{
    public const PERMISSIONS = ['read', 'write', 'edit', 'rename', 'delete', 'share', 'download'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param array{id: int|string, access_permission?: string} $drive @return list<string> */
    public function permissions(array $drive, int $userId, string $folderName, array $all = self::PERMISSIONS): array
    {
        $access = (string) ($drive['access_permission'] ?? '');
        if ($access === 'owner') {
            return $all;
        }
        // A folder inside another folder follows the nearest folder above it that has its own settings.
        for ($path = $folderName; $path !== ''; $path = \App\Support\FolderPath::parent($path)) {
            $row = $this->override((int) $drive['id'], $path, $userId, $all);
            if ($row !== null) {
                return $row;
            }
        }

        return $access === 'write' ? $all : ($access === 'read' ? ['read', 'download'] : []);
    }

    public function can(array $drive, int $userId, string $folderName, string $permission): bool
    {
        return in_array($permission, $this->permissions($drive, $userId, $folderName), true);
    }

    /** @return list<string>|null null when the member simply follows their drive access */
    public function override(int $driveId, string $folderName, int $userId, array $all = self::PERMISSIONS): ?array
    {
        try {
            $statement = $this->pdo->prepare(
                'SELECT permissions FROM storage_folder_permissions WHERE drive_id = :drive_id AND folder_name = :folder_name AND user_id = :user_id'
            );
            $statement->execute(['drive_id' => $driveId, 'folder_name' => $folderName, 'user_id' => $userId]);
            $value = $statement->fetchColumn();
        } catch (PDOException) {
            return null;
        }

        return is_string($value) ? array_values(array_intersect($all, explode(',', $value))) : null;
    }
}
