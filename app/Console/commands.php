<?php

declare(strict_types=1);

/**
 * The website's own commands (php bin/console ...). Shared by bin/console and the Admin Terminal.
 *
 * @param list<string> $argv
 * @param resource $out
 * @param resource $err
 * @param resource $in
 */
return static function (array $argv, $out, $err, $in, PDO $pdo, string $root): int {
    $command = $argv[1] ?? '';

    if ($command === 'usage:sweep') {
        // Daily cron: flag accounts that have been at 100% of storage or Assistant tokens for 30 days.
        $flagged = (new App\Services\UsageLimitService($pdo))->sweep();
        fwrite($out, "Flagged {$flagged} account(s) for deletion review.\n");

        return 0;
    }
    if ($command === 'migrate') {
        $migrations = (new App\Database\Migrator($pdo))->migrate($root . '/database/migrations');
        if ($migrations === []) {
            fwrite($out, "Database is already up to date.\n");
            return (0);
        }
        foreach ($migrations as $migration) {
            fwrite($out, "Migrated: {$migration}\n");
        }
        return (0);
    }

    if ($command === 'key:generate') {
        fwrite($out, 'APP_KEY=base64:' . base64_encode(random_bytes(32)) . PHP_EOL);
        return (0);
    }

    if ($command === 'admin:bootstrap') {
        $email = App\Support\Env::get('GARWIN_ADMIN_EMAIL', 'support@onsloai.com');
        $password = App\Support\Env::get('GARWIN_ADMIN_PASSWORD');
        if ($password === null || $password === '') {
            fwrite($err, "Set GARWIN_ADMIN_PASSWORD in the ignored .env file before bootstrapping.\n");
            return (2);
        }

        $storage = new App\Services\StorageProvisioner($root);
        $registration = new App\Services\RegistrationService(
            $pdo,
            new App\Services\UserIdGenerator($pdo),
            $storage
        );
        $created = (new App\Services\AdminBootstrapService($pdo, $registration))->bootstrap($email, $password);
        fwrite($out, $created ? "Super Admin account provisioned.\n" : "Super Admin account is already provisioned.\n");
        return (0);
    }

    if ($command === 'admin:set-password') {
        // Sets the password for an admin account (default support@onsloai.com), creating the admin if needed.
        // The password is typed at a prompt, so it is not saved in the shell history.
        $email = strtolower(trim((string) ($argv[2] ?? 'support@onsloai.com')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            fwrite($err, "That is not a valid email address. Nothing was changed.\n");
            return (2);
        }
        $stty = static function (string $mode): bool {
            $code = 1;
            if (function_exists('exec')) {
                @exec('stty ' . $mode . ' 2>/dev/null', $unused, $code);
            }

            return $code === 0;
        };
        $hidden = stream_isatty($in) && $stty('-echo');
        fwrite($out, "New password for {$email}: ");
        $password = rtrim((string) fgets($in), "\r\n");
        if ($hidden) {
            $stty('echo');
            fwrite($out, "\nType it again: ");
            $stty('-echo');
            $again = rtrim((string) fgets($in), "\r\n");
            $stty('echo');
            fwrite($out, "\n");
            if (!hash_equals($password, $again)) {
                fwrite($err, "The passwords did not match. Nothing was changed.\n");
                return (2);
            }
        }
        if (strlen($password) < 10 || strlen($password) > 1024) {
            fwrite($err, "Use a password between 10 and 1024 characters. Nothing was changed.\n");
            return (2);
        }

        $find = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $find->execute(['email' => $email]);
        $userId = $find->fetchColumn();
        if ($userId === false) {
            $registration = new App\Services\RegistrationService(
                $pdo,
                new App\Services\UserIdGenerator($pdo),
                new App\Services\StorageProvisioner($root)
            );
            (new App\Services\AdminBootstrapService($pdo, $registration))->bootstrap($email, $password);
            fwrite($out, "Admin account created for {$email}.\n");
            return (0);
        }

        $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id')
            ->execute(['hash' => password_hash($password, $algorithm), 'id' => $userId]);
        $isAdmin = $pdo->prepare('SELECT 1 FROM admin_users WHERE user_id = :id');
        $isAdmin->execute(['id' => $userId]);
        if ($isAdmin->fetchColumn() === false) {
            $pdo->prepare('INSERT INTO admin_users (user_id, role_key, created_at) VALUES (:id, :role, :created_at)')
                ->execute(['id' => $userId, 'role' => 'super_admin', 'created_at' => gmdate('Y-m-d H:i:s')]);
        }
        (new App\Services\AdminAccountService($pdo))->applyAdminPlan((int) $userId);
        $pdo->commit();
        fwrite($out, "Password updated. {$email} is an admin.\n");
        return (0);
    }

    if ($command === 'demo:seed') {
        // Adds realistic demo accounts (paid Host Members with teams, Team Members, and free members).
        $amount = (int) ($argv[2] ?? 100);
        $storage = new App\Services\StorageProvisioner($root);
        $registration = new App\Services\RegistrationService($pdo, new App\Services\UserIdGenerator($pdo), $storage);
        $stats = (new App\Services\DemoUserService($pdo, $registration, $storage))->createRealistic($amount);
        fwrite($out, sprintf(
            "Created %d demo users: %d paid Host Members, %d Team Members, %d free members, %d who cancelled a paid plan.\n",
            $stats['created'],
            $stats['hosts'],
            $stats['members'],
            $stats['free'],
            $stats['cancelled']
        ));
        return (0);
    }

    if ($command === 'storage:check-r2') {
        // Checks the Cloudflare R2 settings in .env and whether every drive has its folder in the bucket.
        // Shows only the length of each key, never the key itself.
        $expected = ['R2_ACCOUNT_ID' => 32, 'R2_ACCESS_KEY_ID' => 32, 'R2_SECRET_ACCESS_KEY' => 64];
        foreach (['R2_ACCOUNT_ID', 'R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_ENV', 'R2_STORAGE_BUCKET', 'R2_APPS_BUCKET', 'R2_OLD_BUCKET', 'R2_BUCKET'] as $name) {
            $value = (string) App\Support\Env::get($name, '');
            $note = match (true) {
                $value === '' && in_array($name, ['R2_OLD_BUCKET', 'R2_BUCKET'], true) => 'not set (optional)',
                $value === '' => 'MISSING',
                isset($expected[$name]) && strlen($value) !== $expected[$name] => 'WRONG LENGTH (should be ' . $expected[$name] . ')',
                default => 'ok',
            };
            $shown = in_array($name, ['R2_ACCOUNT_ID', 'R2_BUCKET', 'R2_STORAGE_BUCKET', 'R2_APPS_BUCKET', 'R2_OLD_BUCKET', 'R2_ENV'], true) && $value !== '' ? " ({$value})" : '';
            fwrite($out, str_pad($name, 22) . strlen($value) . " characters{$shown} - {$note}\n");
        }
        fwrite($out, str_pad('APP_STORAGE_DRIVER', 22) . (App\Support\Env::get('APP_STORAGE_DRIVER', 'local') ?: 'local') . "\n\n");

        $result = (new App\Services\R2StorageDriver())->readiness($pdo);
        fwrite($out, ($result['ready'] ? 'READY: ' : 'NOT READY: ') . $result['detail'] . "\n");
        if (!$result['ready']) {
            fwrite($out, 'Fix: ' . $result['fix'] . "\n");
        }
        return ($result['ready'] ? 0 : 1);
    }

    if ($command === 'storage:move-buckets') {
        // Copies drive files from the old R2 bucket (R2_OLD_BUCKET) into the storage bucket under <R2_ENV>/drives/.
        // Every copy is checked against its original; nothing is deleted. Runs until finished.
        $service = new App\Services\R2BucketService($pdo);
        do {
            $result = $service->moveFromOldBucket(50);
            fwrite($out, $result['message'] . "\n");
        } while (!$result['done'] && $result['copied'] + $result['already'] > 0);
        return $result['done'] ? 0 : 1;
    }

    if ($command === 'storage:test-r2') {
        // Real round trips against both buckets.
        $ok = true;
        foreach ((new App\Services\R2BucketService($pdo))->liveCheck() as $step) {
            $ok = $ok && $step['ok'];
            fwrite($out, ($step['ok'] ? 'PASS ' : 'FAIL ') . $step['bucket'] . ' - ' . $step['step'] . ': ' . $step['detail'] . "\n");
        }
        return $ok ? 0 : 1;
    }

    if ($command === 'storage:copy-to-r2') {
        // Copies every storage drive's files from this server (local folders and database-stored files)
        // into each drive's own area of the Cloudflare R2 bucket. Safe to run again: existing copies are replaced.
        // --folders-only makes each drive's empty folders in R2 without copying any old files (fresh start).
        // --reset-usage (with --folders-only) sets each user's "space used" back to the starting amount.
        $dryRun = in_array('--dry-run', $argv, true);
        $foldersOnly = in_array('--folders-only', $argv, true);
        $resetUsage = in_array('--reset-usage', $argv, true);
        if ($resetUsage && !$foldersOnly) {
            fwrite($err, "--reset-usage only works together with --folders-only.\n");
            return (2);
        }
        $r2 = new App\Services\R2StorageDriver();
        $readiness = $r2->readiness($pdo);
        if (!$dryRun && str_contains($readiness['detail'], 'missing or invalid')) {
            fwrite($err, $readiness['detail'] . "\n" . $readiness['fix'] . "\n");
            return (2);
        }

        $configured = App\Support\Env::get('GARWIN_STORAGE_PATH', 'var/private-storage');
        $localRoot = (str_starts_with($configured, '/') ? $configured : $root . '/' . $configured)
            . '/ACSD-73h5ZXp1Q';
        $folderPattern = '/\A[A-Za-z0-9 _-]{1,64}\z/';
        $copied = 0;
        $bytes = 0;
        $skipped = 0;

        foreach ($pdo->query('SELECT storage_key FROM storage_drives ORDER BY storage_key')->fetchAll(PDO::FETCH_COLUMN) as $storageKey) {
            $storageKey = (string) $storageKey;
            $files = [];
            $knownFolders = $pdo->prepare(
                'SELECT f.folder_name FROM storage_drive_folders f JOIN storage_drives d ON d.id = f.drive_id
                 WHERE d.storage_key = :storage_key'
            );
            $knownFolders->execute(['storage_key' => $storageKey]);
            foreach ($knownFolders->fetchAll(PDO::FETCH_COLUMN) as $folder) {
                $files[(string) $folder] ??= [];
            }
            $drivePath = $localRoot . '/' . $storageKey;
            if (!$foldersOnly && is_dir($drivePath) && !is_link($drivePath)) {
                foreach (scandir($drivePath) ?: [] as $folder) {
                    if ($folder === '.' || $folder === '..' || !is_dir($drivePath . '/' . $folder) || is_link($drivePath . '/' . $folder)) {
                        continue;
                    }
                    if (preg_match($folderPattern, $folder) !== 1) {
                        fwrite($err, "Skipped folder with unsupported name: {$storageKey}/{$folder}\n");
                        $skipped++;
                        continue;
                    }
                    $files[$folder] ??= [];
                    foreach (scandir($drivePath . '/' . $folder) ?: [] as $file) {
                        $path = $drivePath . '/' . $folder . '/' . $file;
                        if (is_file($path) && !is_link($path)) {
                            $files[$folder][$file] = ['path' => $path];
                        }
                    }
                }
            }

            if (!$foldersOnly) {
                try {
                    $blobs = $pdo->prepare('SELECT folder_name, file_name FROM storage_blobs WHERE storage_key = :storage_key');
                    $blobs->execute(['storage_key' => $storageKey]);
                    foreach ($blobs->fetchAll(PDO::FETCH_ASSOC) as $blob) {
                        $files[(string) $blob['folder_name']][(string) $blob['file_name']] = ['blob' => true];
                    }
                } catch (PDOException) {
                    // No database-stored files on this installation.
                }
            }

            $folders = array_values(array_filter(array_keys($files), static fn (string $f): bool => preg_match($folderPattern, $f) === 1));
            $fileCount = array_sum(array_map('count', $files));
            fwrite($out, "{$storageKey}: " . count($folders) . " folders, {$fileCount} files\n");
            if ($dryRun) {
                continue;
            }

            $r2->ensureDrive($storageKey, $folders);
            if ($foldersOnly) {
                continue;
            }
            foreach ($files as $folder => $folderFiles) {
                foreach ($folderFiles as $file => $source) {
                    $temporary = null;
                    try {
                        $path = $source['path'] ?? null;
                        if ($path === null) {
                            $temporary = tempnam(sys_get_temp_dir(), 'r2copy');
                            $stream = fopen($temporary, 'wb');
                            (new App\Services\DatabaseStorageDriver($pdo, $root))
                                ->streamFileForUser($storageKey, (string) $folder, (string) $file, $stream);
                            fclose($stream);
                            $path = $temporary;
                        }
                        $bytes += $r2->putLocalFile($storageKey, (string) $folder, (string) $file, $path, true);
                        $copied++;
                    } catch (Throwable $exception) {
                        fwrite($err, "Could not copy {$storageKey}/{$folder}/{$file}: {$exception->getMessage()}\n");
                        $skipped++;
                    } finally {
                        if ($temporary !== null && is_file($temporary)) {
                            unlink($temporary);
                        }
                    }
                }
            }
        }

        if ($dryRun) {
            fwrite($out, "Dry run only: nothing was copied.\n");
            return (0);
        }
        if ($foldersOnly) {
            if ($resetUsage) {
                $now = gmdate('Y-m-d H:i:s');
                $pdo->prepare('UPDATE storage_drives SET used_bytes = CASE WHEN drive_number = 1 THEN :system ELSE 0 END, updated_at = :now')
                    ->execute(['system' => App\Services\StorageProvisioner::SYSTEM_FILES_BYTES, 'now' => $now]);
                $pdo->prepare('UPDATE storage_accounts SET used_bytes = :system, updated_at = :now')
                    ->execute(['system' => App\Services\StorageProvisioner::SYSTEM_FILES_BYTES, 'now' => $now]);
                fwrite($out, "Space used was reset for every user.\n");
            }
            fwrite($out, "Made empty folders in Cloudflare R2 for every drive. No old files were copied.\n");
            fwrite($out, "Set APP_STORAGE_DRIVER=r2 in .env to start using R2.\n");
            return (0);
        }
        fwrite($out, "Copied {$copied} files (" . number_format($bytes) . " bytes) to Cloudflare R2. Problems: {$skipped}.\n");
        fwrite($out, "Your original files were left in place. Set APP_STORAGE_DRIVER=r2 in .env to start using R2.\n");
        return ($skipped > 0 ? 1 : 0);
    }

    fwrite($err, "Usage: php bin/console migrate|key:generate|admin:bootstrap|admin:set-password [email]|demo:seed [count]|storage:check-r2|storage:copy-to-r2 [--dry-run] [--folders-only [--reset-usage]]|usage:sweep\n");
    return (2);
};
