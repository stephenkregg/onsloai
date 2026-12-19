<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    $statements = match ($driver) {
        'sqlite' => [
            'CREATE TABLE storage_drives (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                drive_number INTEGER NOT NULL,
                title TEXT NOT NULL,
                drive_identifier TEXT NOT NULL UNIQUE,
                storage_key TEXT NOT NULL UNIQUE,
                quota_bytes INTEGER NOT NULL,
                used_bytes INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (owner_user_id, drive_number)
            )',
            'CREATE TABLE storage_drive_folders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                drive_id INTEGER NOT NULL REFERENCES storage_drives(id) ON DELETE CASCADE,
                folder_name TEXT NOT NULL,
                created_at TEXT NOT NULL,
                UNIQUE (drive_id, folder_name)
            )',
            'CREATE TABLE storage_blobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                storage_key TEXT NOT NULL,
                folder_name TEXT NOT NULL,
                file_name TEXT NOT NULL,
                contents BLOB NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (storage_key, folder_name, file_name)
            )',
            'CREATE TABLE team_phone_invitations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                team_id INTEGER NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
                invited_by INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                phone TEXT NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                created_at TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                accepted_at TEXT,
                accepted_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
                UNIQUE (team_id, phone)
            )',
        ],
        'mysql' => [
            'CREATE TABLE storage_drives (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                owner_user_id BIGINT UNSIGNED NOT NULL,
                drive_number SMALLINT UNSIGNED NOT NULL,
                title VARCHAR(64) NOT NULL,
                drive_identifier VARCHAR(64) NOT NULL UNIQUE,
                storage_key VARCHAR(64) NOT NULL UNIQUE,
                quota_bytes BIGINT UNSIGNED NOT NULL,
                used_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY storage_drive_number (owner_user_id, drive_number),
                CONSTRAINT storage_drives_owner_fk FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE storage_drive_folders (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                drive_id BIGINT UNSIGNED NOT NULL,
                folder_name VARCHAR(128) NOT NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY storage_drive_folder (drive_id, folder_name),
                CONSTRAINT storage_drive_folders_drive_fk FOREIGN KEY (drive_id) REFERENCES storage_drives(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE storage_blobs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                storage_key VARCHAR(64) NOT NULL,
                folder_name VARCHAR(128) NOT NULL,
                file_name VARCHAR(255) NOT NULL,
                contents LONGBLOB NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY storage_blob_path (storage_key, folder_name, file_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE team_phone_invitations (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                team_id BIGINT UNSIGNED NOT NULL,
                invited_by BIGINT UNSIGNED NOT NULL,
                phone VARCHAR(32) NOT NULL,
                token_hash CHAR(64) NOT NULL UNIQUE,
                created_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                accepted_at DATETIME NULL,
                accepted_by BIGINT UNSIGNED NULL,
                UNIQUE KEY team_phone_invitation (team_id, phone),
                CONSTRAINT team_phone_invitations_team_fk FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
                CONSTRAINT team_phone_invitations_inviter_fk FOREIGN KEY (invited_by) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT team_phone_invitations_acceptor_fk FOREIGN KEY (accepted_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'pgsql' => [
            'CREATE TABLE storage_drives (
                id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                owner_user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                drive_number SMALLINT NOT NULL,
                title VARCHAR(64) NOT NULL,
                drive_identifier VARCHAR(64) NOT NULL UNIQUE,
                storage_key VARCHAR(64) NOT NULL UNIQUE,
                quota_bytes BIGINT NOT NULL,
                used_bytes BIGINT NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL,
                updated_at TIMESTAMP NOT NULL,
                UNIQUE (owner_user_id, drive_number)
            )',
            'CREATE TABLE storage_drive_folders (
                id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                drive_id BIGINT NOT NULL REFERENCES storage_drives(id) ON DELETE CASCADE,
                folder_name VARCHAR(128) NOT NULL,
                created_at TIMESTAMP NOT NULL,
                UNIQUE (drive_id, folder_name)
            )',
            'CREATE TABLE storage_blobs (
                id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                storage_key VARCHAR(64) NOT NULL,
                folder_name VARCHAR(128) NOT NULL,
                file_name VARCHAR(255) NOT NULL,
                contents BYTEA NOT NULL,
                created_at TIMESTAMP NOT NULL,
                updated_at TIMESTAMP NOT NULL,
                UNIQUE (storage_key, folder_name, file_name)
            )',
            'CREATE TABLE team_phone_invitations (
                id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                team_id BIGINT NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
                invited_by BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                phone VARCHAR(32) NOT NULL,
                token_hash CHAR(64) NOT NULL UNIQUE,
                created_at TIMESTAMP NOT NULL,
                expires_at TIMESTAMP NOT NULL,
                accepted_at TIMESTAMP,
                accepted_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
                UNIQUE (team_id, phone)
            )',
        ],
        default => throw new RuntimeException('The configured database driver does not support shared storage.'),
    };

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    $accounts = $pdo->query(
        'SELECT u.id, u.user_id, s.storage_key, s.quota_bytes, s.used_bytes
         FROM users u JOIN storage_accounts s ON s.user_id = u.id
         ORDER BY u.id'
    )->fetchAll(PDO::FETCH_ASSOC);
    $insertDriveSql = 'INSERT INTO storage_drives
        (owner_user_id, drive_number, title, drive_identifier, storage_key, quota_bytes, used_bytes, created_at, updated_at)
        VALUES (:owner_user_id, 1, :title, :drive_identifier, :storage_key, :quota_bytes, :used_bytes, :created_at, :updated_at)';
    if ($driver === 'pgsql') {
        $insertDriveSql .= ' RETURNING id';
    }
    $insertDrive = $pdo->prepare($insertDriveSql);
    $selectFolders = $pdo->prepare('SELECT folder_name FROM storage_folders WHERE user_id = :user_id ORDER BY folder_name');
    $insertFolder = $pdo->prepare(
        'INSERT INTO storage_drive_folders (drive_id, folder_name, created_at)
         VALUES (:drive_id, :folder_name, :created_at)'
    );
    $now = gmdate('Y-m-d H:i:s');

    foreach ($accounts as $account) {
        $insertDrive->execute([
            'owner_user_id' => (int) $account['id'],
            'title' => 'My Drive',
            'drive_identifier' => 'USD-' . $account['user_id'] . '-001',
            'storage_key' => $account['storage_key'],
            'quota_bytes' => (int) $account['quota_bytes'],
            'used_bytes' => (int) $account['used_bytes'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $driveId = $driver === 'pgsql' ? (int) $insertDrive->fetchColumn() : (int) $pdo->lastInsertId();
        $selectFolders->execute(['user_id' => $account['id']]);
        foreach ($selectFolders->fetchAll(PDO::FETCH_COLUMN) as $folderName) {
            $insertFolder->execute([
                'drive_id' => $driveId,
                'folder_name' => $folderName,
                'created_at' => $now,
            ]);
        }
    }
};
