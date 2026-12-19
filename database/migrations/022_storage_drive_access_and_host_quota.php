<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $statements = match ($driver) {
        'sqlite' => [
            'CREATE TABLE storage_drive_access (
                drive_id INTEGER NOT NULL REFERENCES storage_drives(id) ON DELETE CASCADE,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                permission_key TEXT NOT NULL CHECK (permission_key IN (\'read\', \'write\')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (drive_id, user_id)
            )',
            'CREATE INDEX storage_drive_access_user ON storage_drive_access (user_id, drive_id)',
        ],
        'mysql' => [
            'CREATE TABLE storage_drive_access (
                drive_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                permission_key VARCHAR(16) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (drive_id, user_id),
                INDEX storage_drive_access_user (user_id, drive_id),
                CONSTRAINT storage_drive_access_drive_fk FOREIGN KEY (drive_id) REFERENCES storage_drives(id) ON DELETE CASCADE,
                CONSTRAINT storage_drive_access_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'pgsql' => [
            'CREATE TABLE storage_drive_access (
                drive_id BIGINT NOT NULL REFERENCES storage_drives(id) ON DELETE CASCADE,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                permission_key VARCHAR(16) NOT NULL CHECK (permission_key IN (\'read\', \'write\')),
                created_at TIMESTAMP NOT NULL,
                updated_at TIMESTAMP NOT NULL,
                PRIMARY KEY (drive_id, user_id)
            )',
            'CREATE INDEX storage_drive_access_user ON storage_drive_access (user_id, drive_id)',
        ],
        default => throw new \RuntimeException('The configured database driver does not support storage access permissions.'),
    };

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    $pdo->prepare(
        'UPDATE membership_plans
         SET storage_quota_bytes = :quota_bytes, updated_at = :updated_at
         WHERE plan_key = :plan_key'
    )->execute([
        'quota_bytes' => 20 * 1073741824,
        'updated_at' => gmdate('Y-m-d H:i:s'),
        'plan_key' => 'pro',
    ]);

    $activeMembers = $pdo->prepare(
        'SELECT user_id FROM memberships WHERE plan_key = :plan_key AND status = :status'
    );
    $activeMembers->execute(['plan_key' => 'pro', 'status' => 'active']);
    foreach ($activeMembers->fetchAll(PDO::FETCH_COLUMN) as $userId) {
        $userId = (int) $userId;
        $pdo->prepare(
            'UPDATE storage_accounts SET quota_bytes = :quota_bytes, updated_at = :updated_at
             WHERE user_id = :user_id'
        )->execute([
            'quota_bytes' => 20 * 1073741824,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'user_id' => $userId,
        ]);
        $primary = $pdo->prepare(
            'SELECT id, used_bytes FROM storage_drives
             WHERE owner_user_id = :user_id AND drive_number = 1'
        );
        $primary->execute(['user_id' => $userId]);
        $drive = $primary->fetch(PDO::FETCH_ASSOC);
        if ($drive === false) {
            throw new \RuntimeException('The primary storage drive is not configured.');
        }
        $secondary = $pdo->prepare(
            'SELECT COALESCE(SUM(quota_bytes), 0) FROM storage_drives
             WHERE owner_user_id = :user_id AND drive_number <> 1'
        );
        $secondary->execute(['user_id' => $userId]);
        $pdo->prepare(
            'UPDATE storage_drives SET quota_bytes = :quota_bytes, updated_at = :updated_at WHERE id = :id'
        )->execute([
            'quota_bytes' => max((int) $drive['used_bytes'], 20 * 1073741824 - (int) $secondary->fetchColumn()),
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'id' => $drive['id'],
        ]);
    }
};
