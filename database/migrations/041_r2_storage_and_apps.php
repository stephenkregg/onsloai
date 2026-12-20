<?php

declare(strict_types=1);

// ONSLO Storage and Apps on Cloudflare R2 (two private buckets: storage and apps).
//   storage_drive_numbers      each host's last drive number, so numbers are never reused
//   storage_activity           uploads, downloads, moves and deletes, for Admin → Storage
//   storage_failed_operations  storage work that failed, for Admin → Storage
//   storage_bucket_moves       progress of moving files from the old bucket, copied then verified
//   applications               one row per app, with a permanent internal app ID (APP-xxxxxxxxxxxx)
//   application_versions       versions; a published version is immutable
//   application_files          every object an app keeps in the apps bucket
// Drive titles that were never renamed become "Storage Drive", "Storage Drive #2", ...
// Rollback: see docs/identity-rollback.md (Prompt 4 section).
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $id = match ($driver) {
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
        default => throw new RuntimeException('The configured database driver does not support R2 storage tables.'),
    };
    $ref = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
    $time = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'DATETIME' : 'TIMESTAMP');
    $text = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(255)';
    $key = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(760)';
    $long = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'TEXT' : 'TEXT');
    $short = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(32)';
    $int = $driver === 'mysql' ? 'INT' : 'INTEGER';
    $big = 'BIGINT';
    $cascade = static fn (string $table): string => $driver === 'mysql' ? '' : " REFERENCES {$table}(id) ON DELETE CASCADE";
    $nullOnDelete = static fn (string $table): string => $driver === 'mysql' ? '' : " REFERENCES {$table}(id) ON DELETE SET NULL";

    $pdo->exec("CREATE TABLE storage_drive_numbers (
        owner_user_id {$ref} PRIMARY KEY{$cascade('users')},
        last_number {$int} NOT NULL
    )");
    $pdo->exec('INSERT INTO storage_drive_numbers (owner_user_id, last_number)
        SELECT owner_user_id, MAX(drive_number) FROM storage_drives GROUP BY owner_user_id');

    $pdo->exec("CREATE TABLE storage_activity (
        id {$id},
        user_id {$ref} NULL{$nullOnDelete('users')},
        owner_user_id {$ref} NULL,
        drive_id {$ref} NULL,
        action {$short} NOT NULL,
        item {$key} NULL,
        bytes {$big} NOT NULL DEFAULT 0,
        created_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE INDEX storage_activity_time ON storage_activity (created_at)');
    $pdo->exec('CREATE INDEX storage_activity_owner ON storage_activity (owner_user_id, created_at)');

    $pdo->exec("CREATE TABLE storage_failed_operations (
        id {$id},
        user_id {$ref} NULL,
        operation {$short} NOT NULL,
        item {$key} NULL,
        error {$long} NOT NULL,
        created_at {$time} NOT NULL,
        resolved_at {$time} NULL
    )");
    $pdo->exec('CREATE INDEX storage_failed_operations_open ON storage_failed_operations (resolved_at, created_at)');

    $pdo->exec("CREATE TABLE storage_bucket_moves (
        id {$id},
        source_bucket {$text} NOT NULL,
        source_key {$key} NOT NULL,
        target_bucket {$text} NOT NULL,
        target_key {$key} NOT NULL,
        bytes {$big} NOT NULL DEFAULT 0,
        etag {$text} NULL,
        status {$short} NOT NULL,
        error {$long} NULL,
        updated_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE UNIQUE INDEX storage_bucket_moves_source ON storage_bucket_moves (source_bucket, source_key)');
    $pdo->exec('CREATE INDEX storage_bucket_moves_status ON storage_bucket_moves (status)');

    $pdo->exec("CREATE TABLE applications (
        id {$id},
        app_id {$short} NOT NULL,
        name {$text} NOT NULL,
        folder {$text} NOT NULL,
        owner_user_id {$ref} NULL{$nullOnDelete('users')},
        appzone_package_id {$ref} NULL,
        created_at {$time} NOT NULL,
        updated_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE UNIQUE INDEX applications_app_id ON applications (app_id)');
    $pdo->exec('CREATE INDEX applications_package ON applications (appzone_package_id)');

    $pdo->exec("CREATE TABLE application_versions (
        id {$id},
        application_id {$ref} NOT NULL{$cascade('applications')},
        version {$short} NOT NULL,
        status {$short} NOT NULL,
        package_key {$key} NULL,
        package_bytes {$big} NOT NULL DEFAULT 0,
        package_sha256 {$short} NULL,
        published_at {$time} NULL,
        created_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE UNIQUE INDEX application_versions_unique ON application_versions (application_id, version)');

    $pdo->exec("CREATE TABLE application_files (
        id {$id},
        application_id {$ref} NOT NULL{$cascade('applications')},
        version_id {$ref} NULL,
        kind {$short} NOT NULL,
        object_key {$key} NOT NULL,
        bytes {$big} NOT NULL DEFAULT 0,
        sha256 {$text} NULL,
        content_type {$text} NULL,
        created_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE UNIQUE INDEX application_files_key ON application_files (object_key)');
    $pdo->exec('CREATE INDEX application_files_app ON application_files (application_id, kind)');

    $pdo->exec("ALTER TABLE storage_drives ADD COLUMN file_count {$int} NULL");
    $pdo->exec("ALTER TABLE storage_drives ADD COLUMN counted_at {$time} NULL");

    $pdo->exec("UPDATE storage_drives SET title = 'Storage Drive' WHERE drive_number = 1 AND title IN ('My Drive', 'Drive 1')");
    $rename = $pdo->prepare('UPDATE storage_drives SET title = :new_title WHERE drive_number = :number AND title = :old_title');
    for ($number = 2; $number <= 5; $number++) {
        $rename->execute(['new_title' => 'Storage Drive #' . $number, 'number' => $number, 'old_title' => 'Drive ' . $number]);
    }
};
