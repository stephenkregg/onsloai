<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

final class StorageDriveService
{
    private const MAX_DRIVES = 5;
    /** Drive numbers are three digits (001-999), handed out in order and never reused. */
    public const MAX_DRIVE_NUMBER = 999;

    /** "Storage Drive", "Storage Drive #2", "Storage Drive #3", ... */
    public static function defaultTitle(int $driveNumber): string
    {
        return $driveNumber <= 1 ? 'Storage Drive' : 'Storage Drive #' . $driveNumber;
    }

    /**
     * Hands out the host's next drive number. The counter row is locked while it is
     * increased, so two requests at once can never get the same number, and numbers
     * of deleted drives are never handed out again.
     */
    public static function nextDriveNumber(PDO $pdo, int $ownerId): int
    {
        $exists = $pdo->prepare('SELECT last_number FROM storage_drive_numbers WHERE owner_user_id = :owner_user_id');
        $exists->execute(['owner_user_id' => $ownerId]);
        if ($exists->fetchColumn() === false) {
            $highest = $pdo->prepare('SELECT COALESCE(MAX(drive_number), 0) FROM storage_drives WHERE owner_user_id = :owner_user_id');
            $highest->execute(['owner_user_id' => $ownerId]);
            try {
                $pdo->prepare('INSERT INTO storage_drive_numbers (owner_user_id, last_number) VALUES (:owner_user_id, :last_number)')
                    ->execute(['owner_user_id' => $ownerId, 'last_number' => (int) $highest->fetchColumn()]);
            } catch (\PDOException) {
                // Another request created the counter first; use theirs.
            }
        }
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare('UPDATE storage_drive_numbers SET last_number = last_number + 1 WHERE owner_user_id = :owner_user_id')
                ->execute(['owner_user_id' => $ownerId]);
            $read = $pdo->prepare('SELECT last_number FROM storage_drive_numbers WHERE owner_user_id = :owner_user_id');
            $read->execute(['owner_user_id' => $ownerId]);
            $number = (int) $read->fetchColumn();
            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $exception) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        if ($number < 1 || $number > self::MAX_DRIVE_NUMBER) {
            throw new RuntimeException('No more drive numbers are available for this host.');
        }

        return $number;
    }
    private const BYTES_PER_GIGABYTE = 1073741824;

    private readonly TeamService $teams;

    public function __construct(
        private readonly PDO $pdo,
        private readonly StorageProvisioner $storage
    ) {
        $this->teams = new TeamService($pdo);
    }

    /** @return list<array<string, mixed>> */
    public function drivesForUser(int $userId): array
    {
        $activeHostId = $this->teams->activeTeamHostIdForUser($userId);
        if ($this->isTeamMember($userId)) {
            if ($activeHostId === null) {
                return [];
            }
            $statement = $this->pdo->prepare(
                'SELECT d.*, u.user_id AS owner_public_id, u.first_name AS owner_first_name,
                        u.last_name AS owner_last_name, a.permission_key AS access_permission
                 FROM storage_drives d JOIN users u ON u.id = d.owner_user_id
                 JOIN storage_drive_access a ON a.drive_id = d.id AND a.user_id = :user_id
                 WHERE d.owner_user_id = :host_user_id
                 ORDER BY d.drive_number'
            );
            $statement->execute(['user_id' => $userId, 'host_user_id' => $activeHostId]);
        } else {
            $statement = $this->pdo->prepare(
                'SELECT d.*, u.user_id AS owner_public_id, u.first_name AS owner_first_name,
                        u.last_name AS owner_last_name, :owner_permission AS access_permission
                 FROM storage_drives d JOIN users u ON u.id = d.owner_user_id
                 WHERE d.owner_user_id = :user_id
                 ORDER BY d.drive_number'
            );
            $statement->execute(['owner_permission' => 'owner', 'user_id' => $userId]);
        }
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $viewer = $this->isViewer($userId);
        foreach ($rows as &$row) {
            $row['is_shared'] = (int) $row['owner_user_id'] !== $userId;
            if ($viewer && $row['is_shared'] && $row['access_permission'] === 'write') {
                $row['access_permission'] = 'read';
            }
        }
        unset($row);

        return $rows;
    }

    public function driveForUser(int $userId, int $driveId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT d.*, u.user_id AS owner_public_id, u.first_name AS owner_first_name, u.last_name AS owner_last_name
             FROM storage_drives d JOIN users u ON u.id = d.owner_user_id
             WHERE d.id = :drive_id'
        );
        $statement->execute(['drive_id' => $driveId]);
        $drive = $statement->fetch(PDO::FETCH_ASSOC);
        if ($drive === false) {
            throw new \InvalidArgumentException('That drive is not available to your account.');
        }
        $ownerId = (int) $drive['owner_user_id'];
        if ($ownerId === $userId && !$this->isTeamMember($userId)) {
            $drive['access_permission'] = 'owner';
        } else {
            $activeHostId = $this->teams->activeTeamHostIdForUser($userId);
            $permission = null;
            if ($activeHostId !== null && $ownerId === $activeHostId) {
                $access = $this->pdo->prepare(
                    'SELECT permission_key FROM storage_drive_access
                     WHERE drive_id = :drive_id AND user_id = :user_id'
                );
                $access->execute(['drive_id' => $driveId, 'user_id' => $userId]);
                $permission = $access->fetchColumn();
            }
            if (!is_string($permission)) {
                throw new \InvalidArgumentException('That drive is not available to your account.');
            }
            // Team Viewers can open shared drives but never change them.
            $drive['access_permission'] = $permission === 'write' && $this->isViewer($userId) ? 'read' : $permission;
        }
        $drive['is_shared'] = $ownerId !== $userId;

        return $drive;
    }

    public function canWriteDrive(array $drive): bool
    {
        return in_array((string) ($drive['access_permission'] ?? ''), ['owner', 'write'], true);
    }

    public function canManageDrive(int $userId, array $drive): bool
    {
        return (int) $drive['owner_user_id'] === $userId
            && $this->teams->isPaidHost($userId);
    }

    /** @return list<array{id: int, name: string, email: string, permission: string}> */
    public function teamAccessForDrive(int $hostUserId, int $driveId): array
    {
        $this->assertOwnedDrive($hostUserId, $driveId);
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.first_name, u.last_name, u.email, a.permission_key
             FROM teams t
             JOIN team_members tm ON tm.team_id = t.id AND tm.role_key = :member_role
             JOIN users u ON u.id = tm.user_id
             LEFT JOIN storage_drive_access a ON a.drive_id = :drive_id AND a.user_id = u.id
             WHERE t.host_user_id = :host_user_id
             ORDER BY u.first_name, u.last_name, u.id'
        );
        $statement->execute([
            'member_role' => 'member',
            'drive_id' => $driveId,
            'host_user_id' => $hostUserId,
        ]);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => trim((string) $row['first_name'] . ' ' . (string) $row['last_name']),
            'email' => (string) $row['email'],
            'permission' => is_string($row['permission_key']) ? $row['permission_key'] : 'none',
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function setDriveAccess(int $hostUserId, int $driveId, int $memberUserId, ?string $permission): void
    {
        if ($permission !== null && !in_array($permission, ['read', 'write'], true)) {
            throw new \InvalidArgumentException('Choose read-only, edit, or no access.');
        }
        $this->assertOwnedDrive($hostUserId, $driveId);
        $member = $this->pdo->prepare(
            'SELECT 1 FROM teams t
             JOIN team_members tm ON tm.team_id = t.id AND tm.user_id = :member_user_id AND tm.role_key = :member_role
             WHERE t.host_user_id = :host_user_id'
        );
        $member->execute([
            'member_user_id' => $memberUserId,
            'member_role' => 'member',
            'host_user_id' => $hostUserId,
        ]);
        if ($member->fetchColumn() === false) {
            throw new \InvalidArgumentException('Storage can only be shared with a member of your team.');
        }
        if ($permission !== null && !$this->teams->isPaidHost($hostUserId)) {
            throw new \InvalidArgumentException('An active paid Host Member plan is required to share storage.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'DELETE FROM storage_drive_access WHERE drive_id = :drive_id AND user_id = :user_id'
            )->execute(['drive_id' => $driveId, 'user_id' => $memberUserId]);
            if ($permission !== null) {
                $now = gmdate('Y-m-d H:i:s');
                $this->pdo->prepare(
                    'INSERT INTO storage_drive_access
                     (drive_id, user_id, permission_key, created_at, updated_at)
                     VALUES (:drive_id, :user_id, :permission_key, :created_at, :updated_at)'
                )->execute([
                    'drive_id' => $driveId,
                    'user_id' => $memberUserId,
                    'permission_key' => $permission,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<string> */
    public function folders(int $driveId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT folder_name FROM storage_drive_folders WHERE drive_id = :drive_id ORDER BY folder_name'
        );
        $statement->execute(['drive_id' => $driveId]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    public function renameDrive(int $userId, int $driveId, string $title): void
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        if ($title === '' || mb_strlen($title) > 64) {
            throw new \InvalidArgumentException('Drive titles must be between 1 and 64 characters.');
        }
        $drive = $this->driveForUser($userId, $driveId);
        if ((int) $drive['owner_user_id'] !== $userId) {
            throw new \InvalidArgumentException('Only the drive owner can rename it.');
        }
        $statement = $this->pdo->prepare(
            'UPDATE storage_drives SET title = :title, updated_at = :updated_at WHERE id = :id'
        );
        $statement->execute(['title' => $title, 'updated_at' => gmdate('Y-m-d H:i:s'), 'id' => $drive['id']]);
    }

    public function createDrive(int $userId, int $sourceDriveId, int $sizeGigabytes): int
    {
        if ($sizeGigabytes < 1 || $sizeGigabytes > 100000) {
            throw new \InvalidArgumentException('Enter a drive allocation of at least 1 GB.');
        }
        $source = $this->driveForUser($userId, $sourceDriveId);
        $ownerId = (int) $source['owner_user_id'];
        if ($ownerId !== $userId || !$this->teams->isPaidHost($ownerId)) {
            throw new \InvalidArgumentException('An active paid Host Member plan is required to split storage.');
        }

        $count = $this->pdo->prepare('SELECT COUNT(*) FROM storage_drives WHERE owner_user_id = :owner_user_id');
        $count->execute(['owner_user_id' => $ownerId]);
        if ((int) $count->fetchColumn() >= self::MAX_DRIVES) {
            throw new \InvalidArgumentException('A Host Member can have up to five drives.');
        }
        $sizeBytes = $sizeGigabytes * self::BYTES_PER_GIGABYTE;
        if ((int) $source['quota_bytes'] - (int) $source['used_bytes'] < $sizeBytes) {
            throw new \InvalidArgumentException('The selected drive does not have enough unused allocation to split.');
        }

        $driveNumber = self::nextDriveNumber($this->pdo, $ownerId);
        $publicIdStatement = $this->pdo->prepare('SELECT user_id FROM users WHERE id = :owner_user_id');
        $publicIdStatement->execute(['owner_user_id' => $ownerId]);
        $publicId = $publicIdStatement->fetchColumn();
        if (!is_string($publicId) || $driveNumber > self::MAX_DRIVE_NUMBER) {
            throw new RuntimeException('Unable to allocate a new storage drive.');
        }

        $storageKey = $this->storage->createForDrive($publicId, $driveNumber);
        $now = gmdate('Y-m-d H:i:s');
        $driveId = 0;
        $this->pdo->beginTransaction();
        try {
            $reduce = $this->pdo->prepare(
                'UPDATE storage_drives
                 SET quota_bytes = quota_bytes - :size, updated_at = :updated_at
                 WHERE id = :id AND quota_bytes - :size_check >= used_bytes'
            );
            $reduce->execute([
                'size' => $sizeBytes,
                'updated_at' => $now,
                'id' => $source['id'],
                'size_check' => $sizeBytes,
            ]);
            if ($reduce->rowCount() !== 1) {
                throw new \InvalidArgumentException('The selected drive no longer has enough free capacity.');
            }

            $sql = 'INSERT INTO storage_drives
                (owner_user_id, drive_number, title, drive_identifier, storage_key, quota_bytes, used_bytes, created_at, updated_at)
                VALUES (:owner_user_id, :drive_number, :title, :drive_identifier, :storage_key, :quota_bytes, 0, :created_at, :updated_at)';
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $sql .= ' RETURNING id';
            }
            $insert = $this->pdo->prepare($sql);
            $insert->execute([
                'owner_user_id' => $ownerId,
                'drive_number' => $driveNumber,
                'title' => self::defaultTitle($driveNumber),
                'drive_identifier' => 'USD-' . $publicId . '-' . str_pad((string) $driveNumber, 3, '0', STR_PAD_LEFT),
                'storage_key' => $storageKey,
                'quota_bytes' => $sizeBytes,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $driveId = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                ? (int) $insert->fetchColumn()
                : (int) $this->pdo->lastInsertId();
            $folder = $this->pdo->prepare(
                'INSERT INTO storage_drive_folders (drive_id, folder_name, created_at)
                 VALUES (:drive_id, :folder_name, :created_at)'
            );
            foreach (StorageProvisioner::DEFAULT_FOLDERS as $folderName) {
                $folder->execute([
                    'drive_id' => $driveId,
                    'folder_name' => $folderName,
                    'created_at' => $now,
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->storage->removeForUser($storageKey);
            throw $exception;
        }

        return $driveId;
    }

    private function assertOwnedDrive(int $userId, int $driveId): void
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM storage_drives WHERE id = :drive_id AND owner_user_id = :user_id'
        );
        $statement->execute(['drive_id' => $driveId, 'user_id' => $userId]);
        if ($statement->fetchColumn() === false) {
            throw new \InvalidArgumentException('Only the drive owner can manage its access.');
        }
    }

    private function isViewer(int $userId): bool
    {
        $membership = $this->teams->membership($userId);

        return $membership !== null && $membership['role_key'] === 'member' && $membership['member_role'] === 'viewer';
    }

    private function isTeamMember(int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM team_members WHERE user_id = :user_id AND role_key = :role_key'
        );
        $statement->execute(['user_id' => $userId, 'role_key' => 'member']);

        return $statement->fetchColumn() !== false;
    }
}
