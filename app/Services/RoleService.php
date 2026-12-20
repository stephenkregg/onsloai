<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/** Platform roles beyond Host/Team membership. Today: "developer" (Authorized Developers). */
final class RoleService
{
    public const DEVELOPER = 'developer';
    public const ROLES = [self::DEVELOPER => 'Authorized Developer'];
    private const APPROVAL_SETTING = 'developer_approval_required';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function has(int $userId, string $role): bool
    {
        try {
            $statement = $this->pdo->prepare('SELECT 1 FROM user_roles WHERE user_id = :user_id AND role_key = :role');
            $statement->execute(['user_id' => $userId, 'role' => $role]);

            return $statement->fetchColumn() !== false;
        } catch (\PDOException) {
            return false;
        }
    }

    /** @return list<string> */
    public function rolesFor(int $userId): array
    {
        try {
            $statement = $this->pdo->prepare('SELECT role_key FROM user_roles WHERE user_id = :user_id ORDER BY role_key');
            $statement->execute(['user_id' => $userId]);

            return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
        } catch (\PDOException) {
            return [];
        }
    }

    public function grant(int $userId, string $role, ?int $grantedBy): void
    {
        if (!isset(self::ROLES[$role])) {
            throw new \InvalidArgumentException('Unknown role.');
        }
        if ($this->has($userId, $role)) {
            return;
        }
        $this->pdo->prepare('INSERT INTO user_roles (user_id, role_key, granted_by, created_at) VALUES (:user_id, :role, :by, :now)')
            ->execute(['user_id' => $userId, 'role' => $role, 'by' => $grantedBy, 'now' => gmdate('Y-m-d H:i:s')]);
    }

    public function revoke(int $userId, string $role): void
    {
        $this->pdo->prepare('DELETE FROM user_roles WHERE user_id = :user_id AND role_key = :role')
            ->execute(['user_id' => $userId, 'role' => $role]);
    }

    public function developerApprovalRequired(): bool
    {
        try {
            $statement = $this->pdo->prepare('SELECT value_text FROM platform_settings WHERE setting_key = :key');
            $statement->execute(['key' => self::APPROVAL_SETTING]);

            return $statement->fetchColumn() === '1';
        } catch (\PDOException) {
            return false;
        }
    }

    public function setDeveloperApprovalRequired(bool $required): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare('UPDATE platform_settings SET value_text = :value, updated_at = :now WHERE setting_key = :key');
        $update->execute(['value' => $required ? '1' : '0', 'now' => $now, 'key' => self::APPROVAL_SETTING]);
        if ($update->rowCount() === 0) {
            $this->pdo->prepare('INSERT INTO platform_settings (setting_key, value_text, updated_at) VALUES (:key, :value, :now)')
                ->execute(['key' => self::APPROVAL_SETTING, 'value' => $required ? '1' : '0', 'now' => $now]);
        }
    }
}
