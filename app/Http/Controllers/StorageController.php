<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\StorageProvisioner;
use App\Services\StorageItemNotFound;
use App\Support\Csrf;
use PDO;
use PDOException;
use RuntimeException;

final class StorageController
{
    private const MAX_UPLOAD_BYTES = 104857600;

    private const DEFAULT_FOLDERS = StorageProvisioner::DEFAULT_FOLDERS;

    /** Folder Team Access checkmarks, in the order shown on the Properties grid. */
    public const FOLDER_PERMISSIONS = [
        'read' => 'Read',
        'write' => 'Write',
        'edit' => 'Edit',
        'rename' => 'Rename',
        'delete' => 'Delete',
        'share' => 'Share',
        'download' => 'Download',
    ];

    /** Files that can be opened inside the app (never SVG or HTML: those could run scripts). */
    public const PREVIEW_TYPES = [
        'jpg' => ['image', 'image/jpeg'], 'jpeg' => ['image', 'image/jpeg'], 'png' => ['image', 'image/png'],
        'gif' => ['image', 'image/gif'], 'webp' => ['image', 'image/webp'], 'bmp' => ['image', 'image/bmp'],
        'avif' => ['image', 'image/avif'],
        'mp3' => ['audio', 'audio/mpeg'], 'wav' => ['audio', 'audio/wav'], 'ogg' => ['audio', 'audio/ogg'],
        'oga' => ['audio', 'audio/ogg'], 'm4a' => ['audio', 'audio/mp4'], 'aac' => ['audio', 'audio/aac'],
        'flac' => ['audio', 'audio/flac'],
        'mp4' => ['video', 'video/mp4'], 'm4v' => ['video', 'video/mp4'], 'webm' => ['video', 'video/webm'],
        'mov' => ['video', 'video/quicktime'], 'ogv' => ['video', 'video/ogg'],
        'pdf' => ['pdf', 'application/pdf'],
    ];

    /** @return array{0: string, 1: string}|null [kind, mime type] */
    public static function previewType(string $fileName): ?array
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return self::PREVIEW_TYPES[$extension] ?? null;
    }

    public function index(): void
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        $pdo = app_db();
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        $drives = $driveService->drivesForUser((int) $user['id']);
        if ($drives === []) {
            // Team Members see only drives their Host shares with them (none while suspended).
            $membership = (new \App\Services\TeamService($pdo))->membership((int) $user['id']);
            render('storage/no-drives', [
                'title' => 'Storage',
                'suspended' => $membership !== null && $membership['status'] === 'suspended',
                'teamMember' => $membership !== null && $membership['role_key'] === 'member',
            ]);

            return;
        }
        $driveInput = $_GET['drive_id'] ?? '';
        $driveId = is_string($driveInput) ? filter_var($driveInput, FILTER_VALIDATE_INT) : false;
        if ($driveId === false || $driveId === null || $driveId < 1) {
            $activeHostId = (new \App\Services\TeamService($pdo))->activeTeamHostIdForUser((int) $user['id']);
            $defaultOwnerId = $activeHostId ?? (int) $user['id'];
            $ownerDrives = array_values(array_filter(
                $drives,
                static fn (array $candidate): bool => (int) $candidate['owner_user_id'] === $defaultOwnerId
            ));
            $driveId = (int) ($ownerDrives[0]['id'] ?? $drives[0]['id']);
        }
        try {
            $drive = $driveService->driveForUser((int) $user['id'], (int) $driveId);
        } catch (\InvalidArgumentException) {
            redirect('/storage');
        }
        $allFolders = $this->ensureDefaultFolders($pdo, $drive, $driveService->folders((int) $drive['id']));
        $folderAccess = [];
        foreach ($allFolders as $folderName) {
            $folderAccess[$folderName] = $this->folderPermissions($pdo, $drive, (int) $user['id'], $folderName);
        }
        $folders = array_values(array_filter($allFolders, static fn (string $name): bool => in_array('read', $folderAccess[$name], true)));
        // Every other drive also lists its folders in the sidebar, so it expands like the open one.
        $otherDriveFolders = [];
        foreach ($drives as $otherDrive) {
            if ((int) $otherDrive['id'] === (int) $drive['id']) {
                continue;
            }
            try {
                $otherAll = $this->ensureDefaultFolders($pdo, $otherDrive, $driveService->folders((int) $otherDrive['id']));
                $otherDriveFolders[(int) $otherDrive['id']] = array_values(array_filter(
                    $otherAll,
                    fn (string $name): bool => in_array('read', $this->folderPermissions($pdo, $otherDrive, (int) $user['id'], $name), true)
                ));
            } catch (RuntimeException | PDOException) {
                $otherDriveFolders[(int) $otherDrive['id']] = [];
            }
        }
        $folderInput = $_GET['folder'] ?? '';
        $selectedFolder = is_string($folderInput) ? trim($folderInput) : '';
        $contents = [];
        $folderIsEmpty = false;
        if ($selectedFolder !== '') {
            if (!in_array($selectedFolder, $folders, true)) {
                redirect('/storage?drive_id=' . (int) $drive['id']);
            }
            // Files come from storage; the folders inside come from the drive's folder list.
            $contents = array_values(array_filter(
                $storage->listContents((string) $drive['storage_key'], $selectedFolder),
                static fn (array $entry): bool => $entry['type'] !== 'folder'
            ));
            $folderIsEmpty = $contents === [] && \App\Support\FolderPath::children($folders, $selectedFolder) === [];
            $queryInput = $_GET['q'] ?? '';
            $query = is_string($queryInput) ? trim($queryInput) : '';
            if ($query !== '') {
                $contents = array_values(array_filter(
                    $contents,
                    static fn (array $entry): bool => mb_stripos($entry['name'], $query) !== false
                ));
            }
        }

        $preferencesStatement = $pdo->prepare('SELECT preferences_json FROM user_preferences WHERE user_id = :user_id');
        $preferencesStatement->execute(['user_id' => $user['id']]);
        $preferences = json_decode((string) $preferencesStatement->fetchColumn(), true);
        $storageView = is_array($preferences) ? (string) ($preferences['storage_view'] ?? 'medium') : 'medium';
        $storageView = $storageView === 'grid' ? 'medium' : $storageView;
        if (!in_array($storageView, ['list', 'small', 'medium', 'large', 'jumbo'], true)) {
            $storageView = 'medium';
        }
        $folderDates = [];
        try {
            $dates = $pdo->prepare('SELECT folder_name, created_at FROM storage_drive_folders WHERE drive_id = :drive_id');
            $dates->execute(['drive_id' => $drive['id']]);
            foreach ($dates->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $folderDates[(string) $row['folder_name']] = (int) strtotime((string) $row['created_at'] . ' UTC');
            }
        } catch (PDOException) {
        }
        $folderStats = [];
        if ($storageView === 'list') {
            foreach (\App\Support\FolderPath::children($folders, $selectedFolder) as $folderName) {
                $bytes = 0;
                $items = 0;
                $modified = $folderDates[$folderName] ?? 0;
                try {
                    foreach ($storage->listContents((string) $drive['storage_key'], $folderName) as $entry) {
                        $items++;
                        $bytes += (int) $entry['size'];
                        $modified = max($modified, (int) $entry['modified_at']);
                    }
                } catch (RuntimeException) {
                }
                $folderStats[$folderName] = ['bytes' => $bytes, 'items' => $items, 'modified' => $modified];
            }
        }

        $account = [
            'quota_bytes' => (int) $drive['quota_bytes'],
            'used_bytes' => (int) $drive['used_bytes'],
        ];
        $storagePercent = min(100, (int) round($account['used_bytes'] / max(1, $account['quota_bytes']) * 100));
        $isDriveOwner = (int) $drive['owner_user_id'] === (int) $user['id'];
        $canWriteDrive = $driveService->canWriteDrive($drive);
        $canManageDrive = $driveService->canManageDrive((int) $user['id'], $drive);
        $teamAccess = $canManageDrive
            ? $driveService->teamAccessForDrive((int) $user['id'], (int) $drive['id'])
            : [];
        $canSplitDrives = $isDriveOwner
            && (new \App\Services\TeamService($pdo))->isPaidHost((int) $drive['owner_user_id']);
        render('storage/index', [
            'title' => 'Storage',
            'user' => $user,
            'drives' => $drives,
            'drive' => $drive,
            'folders' => $folders,
            'otherDriveFolders' => $otherDriveFolders,
            'selectedFolder' => $selectedFolder,
            'contents' => $contents,
            'account' => $account,
            'storagePercent' => $storagePercent,
            'driveLabel' => (string) $drive['drive_identifier'],
            'storageView' => $storageView,
            'folderDates' => $folderDates,
            'folderStats' => $folderStats,
            'searchQuery' => is_string($_GET['q'] ?? null) ? (string) $_GET['q'] : '',
            'flashMessage' => take_flash_message(),
            'folderIsEmpty' => $folderIsEmpty,
            'canSplitDrives' => $canSplitDrives,
            'canWriteDrive' => $canWriteDrive,
            'canManageDrive' => $canManageDrive,
            'isDriveOwner' => $isDriveOwner,
            'teamAccess' => $teamAccess,
            'folderAccess' => $folderAccess,
            'folderPermissionLabels' => self::FOLDER_PERMISSIONS,
        ]);
    }

    public function share(): void
    {
        $this->requireWorkspaceUser();
        set_flash_message('error', 'File sharing permissions are managed through your team drive.');
        redirect('/storage');
    }

    public function renameDrive(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $driveId = $this->postedDriveId();
        $title = $_POST['title'] ?? '';
        if (!is_string($title)) {
            set_flash_message('error', 'Enter a valid drive title.');
            redirect('/storage');
        }
        try {
            $pdo = app_db();
            $service = new \App\Services\StorageDriveService($pdo, $this->storageProvisioner($pdo));
            $service->renameDrive((int) $user['id'], $driveId, $title);
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/storage?drive_id=' . $driveId);
        }
        set_flash_message('success', 'Drive title updated.');
        redirect('/storage?drive_id=' . $driveId);
    }

    public function createDrive(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $sourceDriveId = $this->postedDriveId();
        $sizeInput = $_POST['size_gb'] ?? '';
        $sizeGigabytes = is_string($sizeInput) ? filter_var($sizeInput, FILTER_VALIDATE_INT) : false;
        if ($sizeGigabytes === false || $sizeGigabytes === null) {
            set_flash_message('error', 'Enter a whole-number drive allocation in GB.');
            redirect('/storage?drive_id=' . $sourceDriveId);
        }
        $pdo = app_db();
        $storage = $this->storageProvisioner($pdo);
        try {
            $driveId = (new \App\Services\StorageDriveService($pdo, $storage))
                ->createDrive((int) $user['id'], $sourceDriveId, (int) $sizeGigabytes);
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/storage?drive_id=' . $sourceDriveId);
        }
        set_flash_message('success', 'Drive created.');
        redirect('/storage?drive_id=' . $driveId);
    }

    /** Duplicate Drive: a new drive (split from this drive's free space) holding a copy of every folder and file. */
    public function duplicateDrive(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $sourceDriveId = $this->postedDriveId();
        $sizeGigabytes = filter_var($_POST['size_gb'] ?? '', FILTER_VALIDATE_INT);
        $pdo = app_db();
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        try {
            $source = $driveService->driveForUser((int) $user['id'], $sourceDriveId);
            if (!$driveService->canManageDrive((int) $user['id'], $source)) {
                throw new \InvalidArgumentException('Only the Host can duplicate this drive.');
            }
            $folders = $driveService->folders((int) $source['id']);
            $contents = [];
            $total = 0;
            foreach ($folders as $folderName) {
                $files = array_values(array_filter(
                    $storage->listContents((string) $source['storage_key'], $folderName),
                    static fn (array $entry): bool => $entry['type'] !== 'folder'
                ));
                $contents[$folderName] = $files;
                $total += array_sum(array_map(static fn (array $entry): int => (int) $entry['size'], $files));
            }
            $needed = max(1, (int) ceil($total / 1073741824));
            if ($sizeGigabytes === false || $sizeGigabytes === null || $sizeGigabytes < $needed) {
                throw new \InvalidArgumentException('The copy needs at least ' . $needed . ' GB.');
            }
            $newId = $driveService->createDrive((int) $user['id'], (int) $source['id'], (int) $sizeGigabytes);
            $pdo->prepare('UPDATE storage_drives SET title = :title WHERE id = :id')
                ->execute(['title' => mb_substr('Copy of ' . $source['title'], 0, 64), 'id' => $newId]);
            $target = $driveService->driveForUser((int) $user['id'], $newId);
            $targetFolders = $driveService->folders($newId);
            uksort($contents, static fn (string $a, string $b): int => [\App\Support\FolderPath::depth($a), $a] <=> [\App\Support\FolderPath::depth($b), $b]);
            foreach ($contents as $folderName => $files) {
                if (in_array($folderName, $targetFolders, true)) {
                    foreach ($files as $entry) {
                        $this->transferFile($pdo, $source, $folderName, (string) $entry['name'], $target, $folderName, (string) $entry['name'], false);
                    }
                } else {
                    $this->transferFolder($pdo, $source, $folderName, $target, $folderName, false);
                }
            }
        } catch (\InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/storage?drive_id=' . (isset($newId) ? $newId : $sourceDriveId));
        }
        set_flash_message('success', 'Drive duplicated: ' . $target['title'] . ' (' . $target['drive_identifier'] . ').');
        redirect('/storage?drive_id=' . $newId);
    }

    public function updateDriveAccess(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $driveId = $this->postedDriveId();
        $memberIdInput = $_POST['member_id'] ?? '';
        $memberId = is_string($memberIdInput) ? filter_var($memberIdInput, FILTER_VALIDATE_INT) : false;
        $permissionInput = $_POST['permission'] ?? '';
        if ($memberId === false || $memberId === null || $memberId < 1 || !is_string($permissionInput)) {
            set_flash_message('error', 'Choose a valid team member and drive permission.');
            redirect('/storage?drive_id=' . $driveId);
        }

        $permission = match ($permissionInput) {
            'read', 'write' => $permissionInput,
            'none' => null,
            default => false,
        };
        if ($permission === false) {
            set_flash_message('error', 'Choose read-only, edit, or no access.');
            redirect('/storage?drive_id=' . $driveId);
        }

        try {
            $pdo = app_db();
            (new \App\Services\StorageDriveService($pdo, $this->storageProvisioner($pdo)))
                ->setDriveAccess((int) $user['id'], $driveId, (int) $memberId, $permission);
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/storage?drive_id=' . $driveId);
        }

        set_flash_message('success', 'Drive access updated.');
        redirect('/storage?drive_id=' . $driveId);
    }

    public function createFolder(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $nameInput = $_POST['name'] ?? '';
        if (!is_string($nameInput)) {
            set_flash_message('error', 'Enter a valid folder name.');
            redirect('/storage');
        }
        $leaf = trim($nameInput);
        $parent = is_string($_POST['parent'] ?? null) ? trim((string) $_POST['parent']) : '';
        $pdo = app_db();
        $driveId = $this->postedDriveId();
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        try {
            $drive = $driveService->driveForUser((int) $user['id'], $driveId);
        } catch (\InvalidArgumentException) {
            set_flash_message('error', 'Choose a valid drive.');
            redirect('/storage');
        }
        $back = '/storage?drive_id=' . (int) $drive['id'] . ($parent !== '' ? '&folder=' . rawurlencode($parent) : '');
        if (!$driveService->canWriteDrive($drive)) {
            set_flash_message('error', 'You have read-only access to this drive.');
            redirect($back);
        }
        try {
            $this->assertValidFolderName($leaf);
            if ($parent !== '') {
                $this->assertFolder($driveService->folders((int) $drive['id']), $parent);
                $this->assertCanHoldFolders($parent);
                $this->assertFolderPermission($pdo, $drive, (int) $user['id'], $parent, 'write');
            }
            $name = \App\Support\FolderPath::join($parent, $leaf);
            $this->assertValidFolderPath($name);
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect($back);
        }
        $existing = $pdo->prepare(
            'SELECT 1 FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name'
        );
        $existing->execute(['drive_id' => $drive['id'], 'folder_name' => $name]);
        if ($existing->fetchColumn() !== false) {
            set_flash_message('error', 'A folder with that name already exists here.');
            redirect($back);
        }

        $created = false;
        try {
            $pdo->beginTransaction();
            $storage->createFolderForUser((string) $drive['storage_key'], $name);
            $created = true;
            $pdo->prepare(
                'INSERT INTO storage_drive_folders (drive_id, folder_name, created_at)
                 VALUES (:drive_id, :folder_name, :created_at)'
            )->execute([
                'drive_id' => $drive['id'],
                'folder_name' => $name,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $pdo->commit();
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($created) {
                $storage->removeEmptyFolderForUser((string) $drive['storage_key'], $name);
            }
            set_flash_message('error', $exception->getMessage());
            redirect($back);
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($created) {
                $storage->removeEmptyFolderForUser((string) $drive['storage_key'], $name);
            }
            if (str_contains($exception->getMessage(), 'UNIQUE') || str_contains($exception->getMessage(), 'Duplicate')) {
                set_flash_message('error', 'A folder with that name already exists.');
                redirect('/storage?drive_id=' . (int) $drive['id']);
            }
            throw $exception;
        }

        set_flash_message('success', 'Folder created' . ($parent !== '' ? ' in ' . \App\Support\FolderPath::name($parent) : '') . '.');
        redirect($back);
    }

    public function deleteFolder(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $nameInput = $_POST['name'] ?? '';
        if (!is_string($nameInput)) {
            set_flash_message('error', 'Choose a valid folder.');
            redirect('/storage');
        }
        $name = trim($nameInput);
        if (in_array($name, self::DEFAULT_FOLDERS, true)) {
            set_flash_message('error', 'Default workspace folders cannot be deleted.');
            redirect('/storage?folder=' . rawurlencode($name) . '&drive_id=' . $this->postedDriveId());
        }
        $pdo = app_db();
        $driveId = $this->postedDriveId();
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        try {
            $drive = $driveService->driveForUser((int) $user['id'], $driveId);
        } catch (\InvalidArgumentException) {
            set_flash_message('error', 'Choose a valid drive.');
            redirect('/storage');
        }
        if (!$driveService->canWriteDrive($drive)) {
            set_flash_message('error', 'You have read-only access to this drive.');
            redirect('/storage?drive_id=' . (int) $drive['id']);
        }
        $folder = $pdo->prepare(
            'SELECT 1 FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name'
        );
        $folder->execute(['drive_id' => $drive['id'], 'folder_name' => $name]);
        if ($folder->fetchColumn() === false) {
            set_flash_message('error', 'Folder not found.');
            redirect('/storage?drive_id=' . (int) $drive['id']);
        }

        try {
            if (count(\App\Support\FolderPath::tree($driveService->folders((int) $drive['id']), $name)) > 1) {
                throw new RuntimeException('Only empty folders can be deleted. This one has folders inside.');
            }
            $storage->removeEmptyFolderForUser((string) $drive['storage_key'], $name);
            $pdo->prepare('DELETE FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name')
                ->execute(['drive_id' => $drive['id'], 'folder_name' => $name]);
        } catch (RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/storage?folder=' . rawurlencode($name) . '&drive_id=' . (int) $drive['id']);
        }

        set_flash_message('success', 'Empty folder deleted.');
        redirect('/storage?drive_id=' . (int) $drive['id']);
    }

    public function upload(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $folderInput = $_POST['folder'] ?? '';
        $upload = $_FILES['upload'] ?? null;
        if (!is_string($folderInput) || !is_array($upload)
            || !isset($upload['name'], $upload['tmp_name'], $upload['error'], $upload['size'])
            || !is_string($upload['name']) || !is_string($upload['tmp_name'])
            || !is_int($upload['error']) || !is_int($upload['size'])) {
            set_flash_message('error', 'Choose a file and destination folder.');
            redirect('/storage');
        }
        $folderName = trim($folderInput);
        $pdo = app_db();
        $driveId = $this->postedDriveId();
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        try {
            $drive = $driveService->driveForUser((int) $user['id'], $driveId);
        } catch (\InvalidArgumentException) {
            set_flash_message('error', 'Choose a valid drive.');
            redirect('/storage');
        }
        if (!in_array('write', $this->folderPermissions($pdo, $drive, (int) $user['id'], $folderName), true)) {
            set_flash_message('error', 'You have read-only access to this drive.');
            redirect('/storage?drive_id=' . (int) $drive['id']);
        }
        if (!in_array($folderName, $driveService->folders((int) $drive['id']), true)) {
            set_flash_message('error', 'Choose a valid storage folder.');
            redirect('/storage?drive_id=' . (int) $drive['id']);
        }
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            set_flash_message('error', $this->uploadError($upload['error']));
            redirect('/storage?folder=' . rawurlencode($folderName) . '&drive_id=' . (int) $drive['id']);
        }
        if ($upload['size'] < 0 || $upload['size'] > self::MAX_UPLOAD_BYTES) {
            set_flash_message('error', 'Files must be 100 MB or smaller.');
            redirect('/storage?folder=' . rawurlencode($folderName) . '&drive_id=' . (int) $drive['id']);
        }
        if (!is_uploaded_file($upload['tmp_name'])) {
            set_flash_message('error', 'The uploaded file could not be verified.');
            redirect('/storage?folder=' . rawurlencode($folderName) . '&drive_id=' . (int) $drive['id']);
        }

        $contentProblem = \App\Services\FileContentValidator::problem($upload['tmp_name'], $upload['name']);
        if ($contentProblem !== null) {
            set_flash_message('error', $contentProblem);
            redirect('/storage?folder=' . rawurlencode($folderName) . '&drive_id=' . (int) $drive['id']);
        }

        $ownerUserId = (int) $drive['owner_user_id'];
        $size = filesize($upload['tmp_name']);
        if ($size === false || $size !== $upload['size']) {
            set_flash_message('error', 'The uploaded file could not be verified.');
            redirect('/storage?folder=' . rawurlencode($folderName) . '&drive_id=' . (int) $drive['id']);
        }
        if ($size > 0) {
            if (!$this->reserveDriveQuota($pdo, (int) $drive['id'], $ownerUserId, $size)) {
                set_flash_message('error', 'This file exceeds the drive or plan storage quota.');
                redirect('/storage?folder=' . rawurlencode($folderName) . '&drive_id=' . (int) $drive['id']);
            }
        }

        try {
            $storedSize = $storage->storeUploadedFile(
                (string) $drive['storage_key'],
                $folderName,
                $upload['tmp_name'],
                $upload['name']
            );
            if ($storedSize !== $size) {
                $storage->deleteFileForUser(
                    (string) $drive['storage_key'],
                    $folderName,
                    $upload['name']
                );
                throw new RuntimeException('The uploaded file size changed while being stored.');
            }
        } catch (RuntimeException $exception) {
            if ($size > 0) {
                $this->releaseDriveQuota($pdo, (int) $drive['id'], $ownerUserId, $size);
            }
            \App\Services\StorageActivityService::failed($pdo, 'upload', (int) $user['id'], $folderName . '/' . $upload['name'], $exception->getMessage());
            set_flash_message('error', $exception->getMessage());
            redirect('/storage?folder=' . rawurlencode($folderName) . '&drive_id=' . (int) $drive['id']);
        } catch (\Throwable $exception) {
            if ($size > 0) {
                $this->releaseDriveQuota($pdo, (int) $drive['id'], $ownerUserId, $size);
            }
            \App\Services\StorageActivityService::failed($pdo, 'upload', (int) $user['id'], $folderName . '/' . $upload['name'], $exception->getMessage());
            throw $exception;
        }

        \App\Services\StorageActivityService::record($pdo, 'upload', (int) $user['id'], $drive, $folderName . '/' . $upload['name'], $size);
        set_flash_message('success', 'File uploaded.');
        redirect('/storage?folder=' . rawurlencode($folderName) . '&drive_id=' . (int) $drive['id']);
    }

    public function download(): void
    {
        $user = $this->requireWorkspaceUser();
        $folderInput = $_GET['folder'] ?? '';
        $fileInput = $_GET['file'] ?? '';
        $driveInput = $_GET['drive_id'] ?? '';
        $driveId = is_string($driveInput) ? filter_var($driveInput, FILTER_VALIDATE_INT) : false;
        if (!is_string($folderInput) || !is_string($fileInput) || $driveId === false || $driveId === null || $driveId < 1) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        $pdo = app_db();
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        try {
            $drive = $driveService->driveForUser((int) $user['id'], (int) $driveId);
        } catch (\InvalidArgumentException) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        if (!in_array($folderInput, $driveService->folders((int) $drive['id']), true)
            || !in_array('download', $this->folderPermissions($pdo, $drive, (int) $user['id'], $folderInput), true)) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        try {
            $directUrl = $storage->downloadUrl((string) $drive['storage_key'], $folderInput, $fileInput);
            if ($directUrl !== null) {
                $size = $storage->fileSizeForUser((string) $drive['storage_key'], $folderInput, $fileInput);
                \App\Services\StorageActivityService::record($pdo, 'download', (int) $user['id'], $drive, $folderInput . '/' . $fileInput, $size);
                header('Cache-Control: private, no-store');
                header('Referrer-Policy: no-referrer');
                header('Location: ' . $directUrl, true, 302);
                return;
            }
        } catch (StorageItemNotFound) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        $temporaryDownload = fopen('php://temp', 'w+b');
        if ($temporaryDownload === false) {
            throw new RuntimeException('Unable to prepare the storage file for download.');
        }
        try {
            $size = $storage->fileSizeForUser(
                (string) $drive['storage_key'],
                $folderInput,
                $fileInput
            );
            $storage->streamFileForUser(
                (string) $drive['storage_key'],
                $folderInput,
                $fileInput,
                $temporaryDownload
            );
        } catch (StorageItemNotFound) {
            fclose($temporaryDownload);
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        if (!rewind($temporaryDownload)) {
            fclose($temporaryDownload);
            throw new RuntimeException('Unable to prepare the storage file for download.');
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode($fileInput));
        header('Content-Length: ' . $size);
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        fpassthru($temporaryDownload);
        fclose($temporaryDownload);
    }

    public function deleteFile(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $folderInput = $_POST['folder'] ?? '';
        $fileInput = $_POST['file'] ?? '';
        if (!is_string($folderInput) || !is_string($fileInput)) {
            set_flash_message('error', 'Choose a valid storage file.');
            redirect('/storage');
        }
        $pdo = app_db();
        $driveId = $this->postedDriveId();
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        try {
            $drive = $driveService->driveForUser((int) $user['id'], $driveId);
        } catch (\InvalidArgumentException) {
            set_flash_message('error', 'Choose a valid drive.');
            redirect('/storage');
        }
        if (!in_array($folderInput, $driveService->folders((int) $drive['id']), true)) {
            set_flash_message('error', 'Choose a valid storage file.');
            redirect('/storage?drive_id=' . (int) $drive['id']);
        }
        if (!in_array('delete', $this->folderPermissions($pdo, $drive, (int) $user['id'], $folderInput), true)) {
            set_flash_message('error', 'You do not have permission to delete files in this folder.');
            redirect('/storage?folder=' . rawurlencode($folderInput) . '&drive_id=' . (int) $drive['id']);
        }
        $ownerUserId = (int) $drive['owner_user_id'];
        try {
            $size = $storage->fileSizeForUser((string) $drive['storage_key'], $folderInput, $fileInput);
            if ($size > 0) {
                $this->releaseDriveQuota($pdo, (int) $drive['id'], $ownerUserId, $size);
            }
            try {
                $storage->deleteFileForUser((string) $drive['storage_key'], $folderInput, $fileInput);
            } catch (RuntimeException $exception) {
                if ($size > 0) {
                    $this->addDriveQuota($pdo, (int) $drive['id'], $ownerUserId, $size);
                }
                throw $exception;
            }
        } catch (RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/storage?folder=' . rawurlencode($folderInput) . '&drive_id=' . (int) $drive['id']);
        }

        \App\Services\StorageActivityService::record($pdo, 'delete', (int) $user['id'], $drive, $folderInput . '/' . $fileInput, $size ?? 0);
        set_flash_message('success', 'File deleted.');
        redirect('/storage?folder=' . rawurlencode($folderInput) . '&drive_id=' . (int) $drive['id']);
    }

    /** Open a file inside the app: images, audio, video and PDFs (supports seeking for audio/video). */
    public function view(): void
    {
        $user = $this->requireWorkspaceUser();
        $folderInput = $_GET['folder'] ?? '';
        $fileInput = $_GET['file'] ?? '';
        $driveInput = $_GET['drive_id'] ?? '';
        $driveId = is_string($driveInput) ? filter_var($driveInput, FILTER_VALIDATE_INT) : false;
        $type = is_string($fileInput) ? self::previewType($fileInput) : null;
        if (!is_string($folderInput) || !is_string($fileInput) || $type === null || $driveId === false || $driveId === null || $driveId < 1) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        $pdo = app_db();
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        try {
            $drive = $driveService->driveForUser((int) $user['id'], (int) $driveId);
        } catch (\InvalidArgumentException) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        if (!in_array($folderInput, $driveService->folders((int) $drive['id']), true)
            || !in_array('read', $this->folderPermissions($pdo, $drive, (int) $user['id'], $folderInput), true)) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        $buffer = fopen('php://temp', 'w+b');
        if ($buffer === false) {
            throw new RuntimeException('Unable to open the file.');
        }
        try {
            $storage->streamFileForUser((string) $drive['storage_key'], $folderInput, $fileInput, $buffer);
        } catch (StorageItemNotFound) {
            fclose($buffer);
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        $size = (int) (fstat($buffer)['size'] ?? 0);
        $start = 0;
        $end = max(0, $size - 1);
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        $partial = false;
        if (is_string($range) && $size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $match) === 1 && ($match[1] !== '' || $match[2] !== '')) {
            if ($match[1] === '') {
                $start = max(0, $size - (int) $match[2]);
            } else {
                $start = (int) $match[1];
                $end = $match[2] === '' ? $size - 1 : min((int) $match[2], $size - 1);
            }
            if ($start > $end || $start >= $size) {
                fclose($buffer);
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                return;
            }
            $partial = true;
        }
        header_remove('X-Frame-Options');
        header('X-Frame-Options: SAMEORIGIN');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; frame-ancestors 'self'");
        header('Content-Type: ' . $type[1]);
        header('Content-Disposition: inline; filename*=UTF-8\'\'' . rawurlencode($fileInput));
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        if ($partial) {
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }
        header('Content-Length: ' . ($size === 0 ? 0 : $end - $start + 1));
        if ($size > 0) {
            fseek($buffer, $start);
            $remaining = $end - $start + 1;
            while ($remaining > 0 && !feof($buffer)) {
                $chunk = fread($buffer, (int) min(65536, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
        }
        fclose($buffer);
    }

    /** Right-click folder actions: rename, delete, duplicate and paste (cut or copy). */
    public function folderAction(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $op = is_string($_POST['op'] ?? null) ? (string) $_POST['op'] : '';
        $folderName = is_string($_POST['folder'] ?? null) ? trim((string) $_POST['folder']) : '';
        $pdo = app_db();
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        $driveId = $this->postedDriveId();
        try {
            $drive = $driveService->driveForUser((int) $user['id'], $driveId);
        } catch (\InvalidArgumentException) {
            set_flash_message('error', 'Choose a valid drive.');
            redirect('/storage');
        }
        $back = '/storage?drive_id=' . (int) $drive['id'];
        $folders = $driveService->folders((int) $drive['id']);

        try {
            switch ($op) {
                case 'rename':
                    $newName = is_string($_POST['new_name'] ?? null) ? trim((string) $_POST['new_name']) : '';
                    $this->assertFolder($folders, $folderName);
                    $this->assertNotDefault($folderName, 'renamed');
                    $this->assertFolderPermission($pdo, $drive, (int) $user['id'], $folderName, 'rename');
                    $this->assertValidFolderName($newName);
                    $newPath = \App\Support\FolderPath::join(\App\Support\FolderPath::parent($folderName), $newName);
                    if ($newPath === $folderName) {
                        redirect($back);
                    }
                    if (in_array($newPath, $folders, true)) {
                        throw new \InvalidArgumentException('A folder named "' . $newName . '" already exists here.');
                    }
                    $this->assertTreeFits($folders, $folderName, $newPath);
                    $this->transferTree($pdo, $drive, $folderName, $drive, $newPath, true);
                    $back = $this->folderUrl($drive, \App\Support\FolderPath::parent($newPath));
                    set_flash_message('success', 'Folder renamed to ' . $newName . '.');
                    break;
                case 'move_folder':
                    // Drag a folder onto another folder (or onto the drive, to put it back at the top).
                    $targetParent = is_string($_POST['target_folder'] ?? null) ? trim((string) $_POST['target_folder']) : '';
                    $this->assertFolder($folders, $folderName);
                    $this->assertNotDefault($folderName, 'moved');
                    $this->assertFolderPermission($pdo, $drive, (int) $user['id'], $folderName, 'delete');
                    if ($targetParent === StorageProvisioner::TRASH_FOLDER) {
                        $moved = $this->folderToTrash($pdo, $drive, $folderName);
                        set_flash_message('success', 'Folder ' . \App\Support\FolderPath::name($folderName) . ' deleted' . ($moved > 0 ? '. Its ' . $moved . ' file' . ($moved === 1 ? ' is' : 's are') . ' in the Trash Bin.' : '.'));
                        break;
                    }
                    $newPath = $this->moveDestination($pdo, $driveService, $user, $drive, $folders, $folderName, $targetParent);
                    if ($newPath === null) {
                        set_flash_message('success', \App\Support\FolderPath::name($folderName) . ' is already there.');
                        break;
                    }
                    $this->transferTree($pdo, $drive, $folderName, $drive, $newPath, true);
                    $back = $this->folderUrl($drive, $targetParent);
                    set_flash_message('success', 'Moved ' . \App\Support\FolderPath::name($folderName) . ' into ' . ($targetParent === '' ? $drive['title'] : \App\Support\FolderPath::name($targetParent)) . '.');
                    break;
                case 'delete':
                    $this->assertFolder($folders, $folderName);
                    $this->assertNotDefault($folderName, 'deleted');
                    $this->assertFolderPermission($pdo, $drive, (int) $user['id'], $folderName, 'delete');
                    $moved = $this->folderToTrash($pdo, $drive, $folderName);
                    $back = $this->folderUrl($drive, \App\Support\FolderPath::parent($folderName));
                    set_flash_message('success', 'Folder ' . \App\Support\FolderPath::name($folderName) . ' deleted' . ($moved > 0 ? '. Its ' . $moved . ' file' . ($moved === 1 ? ' is' : 's are') . ' in the Trash Bin.' : '.'));
                    break;
                case 'file_rename':
                case 'file_delete':
                case 'file_duplicate':
                case 'file_move':
                case 'file_paste':
                case 'empty_trash':
                    $back = $this->fileAction($pdo, $driveService, $user, $drive, $folders, $op);
                    break;
                case 'duplicate':
                    $this->assertFolder($folders, $folderName);
                    $this->assertFolderPermission($pdo, $drive, (int) $user['id'], $folderName, 'read');
                    if (!$driveService->canWriteDrive($drive)) {
                        throw new \InvalidArgumentException('You have read-only access to this drive.');
                    }
                    $copyName = $this->copyName($folderName, $folders);
                    $this->assertTreeFits($folders, $folderName, $copyName);
                    $this->transferTree($pdo, $drive, $folderName, $drive, $copyName, false);
                    $back = $this->folderUrl($drive, \App\Support\FolderPath::parent($copyName));
                    set_flash_message('success', 'Made a copy: ' . \App\Support\FolderPath::name($copyName) . '.');
                    break;
                case 'paste':
                    $mode = ($_POST['mode'] ?? '') === 'cut' ? 'cut' : 'copy';
                    $sourceDriveId = filter_var($_POST['source_drive_id'] ?? '', FILTER_VALIDATE_INT);
                    $sourceName = is_string($_POST['source_folder'] ?? null) ? trim((string) $_POST['source_folder']) : '';
                    if ($sourceDriveId === false || $sourceDriveId === null || $sourceDriveId < 1) {
                        throw new \InvalidArgumentException('Nothing to paste. Copy or cut a folder first.');
                    }
                    $sourceDrive = $driveService->driveForUser((int) $user['id'], (int) $sourceDriveId);
                    $sourceFolders = $driveService->folders((int) $sourceDrive['id']);
                    $this->assertFolder($sourceFolders, $sourceName);
                    $this->assertFolderPermission($pdo, $sourceDrive, (int) $user['id'], $sourceName, 'read');
                    if (!$driveService->canWriteDrive($drive)) {
                        throw new \InvalidArgumentException('You have read-only access to this drive.');
                    }
                    $targetParent = is_string($_POST['target_folder'] ?? null) ? trim((string) $_POST['target_folder']) : '';
                    if ($targetParent !== '') {
                        $this->assertFolder($folders, $targetParent);
                        $this->assertCanHoldFolders($targetParent);
                        $this->assertFolderPermission($pdo, $drive, (int) $user['id'], $targetParent, 'write');
                    }
                    $sameDrive = (int) $sourceDrive['id'] === (int) $drive['id'];
                    if ($sameDrive && $targetParent !== '' && \App\Support\FolderPath::isWithin($targetParent, $sourceName)) {
                        throw new \InvalidArgumentException('A folder can\'t go inside itself.');
                    }
                    if ($mode === 'cut') {
                        $this->assertNotDefault($sourceName, 'moved');
                        $this->assertFolderPermission($pdo, $sourceDrive, (int) $user['id'], $sourceName, 'delete');
                        if ($sameDrive && \App\Support\FolderPath::parent($sourceName) === $targetParent) {
                            set_flash_message('success', 'That folder is already here.');
                            break;
                        }
                    }
                    $targetName = \App\Support\FolderPath::join($targetParent, \App\Support\FolderPath::name($sourceName));
                    if (in_array($targetName, $folders, true)) {
                        $targetName = $this->copyName($targetName, $folders);
                    }
                    $this->assertTreeFits($sourceFolders, $sourceName, $targetName);
                    $this->transferTree($pdo, $sourceDrive, $sourceName, $drive, $targetName, $mode === 'cut');
                    $back = $this->folderUrl($drive, $targetParent);
                    set_flash_message('success', ($mode === 'cut' ? 'Moved ' : 'Pasted ') . \App\Support\FolderPath::name($targetName) . '.');
                    break;
                default:
                    throw new \InvalidArgumentException('Choose a folder action.');
            }
        } catch (\InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($back);
    }

    /** File actions from the right-click menu and drag and drop. Returns where to go back to. */
    private function fileAction(PDO $pdo, \App\Services\StorageDriveService $driveService, array $user, array $drive, array $folders, string $op): string
    {
        $userId = (int) $user['id'];
        $trash = StorageProvisioner::TRASH_FOLDER;
        $folderName = is_string($_POST['folder'] ?? null) ? trim((string) $_POST['folder']) : '';
        $fileName = is_string($_POST['file'] ?? null) ? (string) $_POST['file'] : '';
        $back = '/storage?drive_id=' . (int) $drive['id'] . ($folderName !== '' ? '&folder=' . rawurlencode($folderName) : '');
        $storage = $this->storageProvisioner($pdo);

        if ($op === 'empty_trash') {
            $this->assertFolder($folders, $trash);
            $this->assertFolderPermission($pdo, $drive, $userId, $trash, 'delete');
            $freed = 0;
            $count = 0;
            foreach ($storage->listContents((string) $drive['storage_key'], $trash) as $entry) {
                if ($entry['type'] === 'folder') {
                    continue;
                }
                $freed += $storage->deleteFileForUser((string) $drive['storage_key'], $trash, (string) $entry['name']);
                $count++;
            }
            if ($freed > 0) {
                $this->releaseDriveQuota($pdo, (int) $drive['id'], (int) $drive['owner_user_id'], $freed);
            }
            set_flash_message('success', $count > 0 ? 'Trash Bin emptied (' . $count . ' file' . ($count === 1 ? '' : 's') . ' deleted forever).' : 'The Trash Bin is already empty.');

            return '/storage?drive_id=' . (int) $drive['id'] . '&folder=' . rawurlencode($trash);
        }

        if ($op === 'file_paste') {
            $mode = ($_POST['mode'] ?? '') === 'cut' ? 'cut' : 'copy';
            $sourceDriveId = filter_var($_POST['source_drive_id'] ?? '', FILTER_VALIDATE_INT);
            $sourceFolder = is_string($_POST['source_folder'] ?? null) ? trim((string) $_POST['source_folder']) : '';
            if ($sourceDriveId === false || $sourceDriveId === null) {
                throw new \InvalidArgumentException('Nothing to paste. Copy or cut a file first.');
            }
            $sourceDrive = $driveService->driveForUser($userId, (int) $sourceDriveId);
            $this->assertFolder($driveService->folders((int) $sourceDrive['id']), $sourceFolder);
            $this->assertFolder($folders, $folderName);
            $this->assertFolderPermission($pdo, $sourceDrive, $userId, $sourceFolder, 'read');
            $this->assertFolderPermission($pdo, $drive, $userId, $folderName, 'write');
            if ($mode === 'cut') {
                $this->assertFolderPermission($pdo, $sourceDrive, $userId, $sourceFolder, 'delete');
                if ((int) $sourceDrive['id'] === (int) $drive['id'] && $sourceFolder === $folderName) {
                    set_flash_message('success', 'That file is already in this folder.');
                    return $back;
                }
            }
            $target = $this->freeFileName($storage, $drive, $folderName, $fileName);
            $this->transferFile($pdo, $sourceDrive, $sourceFolder, $fileName, $drive, $folderName, $target, $mode === 'cut');
            set_flash_message('success', ($mode === 'cut' ? 'Moved ' : 'Pasted ') . $target . '.');

            return $back;
        }

        $this->assertFolder($folders, $folderName);
        if ($fileName === '') {
            throw new \InvalidArgumentException('Choose a file.');
        }
        switch ($op) {
            case 'file_rename':
                $this->assertFolderPermission($pdo, $drive, $userId, $folderName, 'rename');
                $newName = is_string($_POST['new_name'] ?? null) ? trim((string) $_POST['new_name']) : '';
                $this->assertValidFileName($newName);
                if ($newName === $fileName) {
                    return $back;
                }
                foreach ($storage->listContents((string) $drive['storage_key'], $folderName) as $entry) {
                    if (strcasecmp((string) $entry['name'], $newName) === 0) {
                        throw new \InvalidArgumentException('A file named "' . $newName . '" is already in this folder.');
                    }
                }
                $this->transferFile($pdo, $drive, $folderName, $fileName, $drive, $folderName, $newName, true);
                set_flash_message('success', 'Renamed to ' . $newName . '.');
                break;
            case 'file_duplicate':
                $this->assertFolderPermission($pdo, $drive, $userId, $folderName, 'read');
                $this->assertFolderPermission($pdo, $drive, $userId, $folderName, 'write');
                $copy = $this->freeFileName($storage, $drive, $folderName, $fileName);
                $this->transferFile($pdo, $drive, $folderName, $fileName, $drive, $folderName, $copy, false);
                set_flash_message('success', 'Made a copy: ' . $copy . '.');
                break;
            case 'file_move':
                $targetFolder = is_string($_POST['target_folder'] ?? null) ? trim((string) $_POST['target_folder']) : '';
                $this->assertFolder($folders, $targetFolder);
                if ($targetFolder === $folderName) {
                    return $back;
                }
                $this->assertFolderPermission($pdo, $drive, $userId, $folderName, 'delete');
                if ($targetFolder !== $trash) {
                    $this->assertFolderPermission($pdo, $drive, $userId, $targetFolder, 'write');
                }
                $target = $this->freeFileName($storage, $drive, $targetFolder, $fileName);
                $this->transferFile($pdo, $drive, $folderName, $fileName, $drive, $targetFolder, $target, true);
                set_flash_message('success', $targetFolder === $trash ? $fileName . ' moved to the Trash Bin.' : 'Moved ' . $target . ' to ' . $targetFolder . '.');
                break;
            case 'file_delete':
                $this->assertFolderPermission($pdo, $drive, $userId, $folderName, 'delete');
                if ($folderName === $trash) {
                    $size = $storage->deleteFileForUser((string) $drive['storage_key'], $trash, $fileName);
                    if ($size > 0) {
                        $this->releaseDriveQuota($pdo, (int) $drive['id'], (int) $drive['owner_user_id'], $size);
                    }
                    set_flash_message('success', $fileName . ' deleted forever.');
                } else {
                    $target = $this->freeFileName($storage, $drive, $trash, $fileName);
                    $this->transferFile($pdo, $drive, $folderName, $fileName, $drive, $trash, $target, true);
                    set_flash_message('success', $fileName . ' moved to the Trash Bin.');
                }
                break;
        }

        return $back;
    }

    /** Copy or move one file, possibly to another folder or drive. The original is removed only after the copy worked. */
    private function transferFile(PDO $pdo, array $sourceDrive, string $sourceFolder, string $fileName, array $targetDrive, string $targetFolder, string $targetName, bool $move): void
    {
        $storage = $this->storageProvisioner($pdo);
        $sameDrive = (int) $sourceDrive['id'] === (int) $targetDrive['id'];
        $size = $storage->fileSizeForUser((string) $sourceDrive['storage_key'], $sourceFolder, $fileName);
        $reserve = !($move && $sameDrive) && $size > 0;
        if ($reserve && !$this->reserveDriveQuota($pdo, (int) $targetDrive['id'], (int) $targetDrive['owner_user_id'], $size)) {
            throw new \InvalidArgumentException('There is not enough space on ' . $targetDrive['title'] . ' for this file.');
        }
        $temporary = tempnam(sys_get_temp_dir(), 'onslo-copy-');
        try {
            if ($temporary === false) {
                throw new RuntimeException('Unable to copy the file right now.');
            }
            $handle = fopen($temporary, 'wb');
            if ($handle === false) {
                throw new RuntimeException('Unable to copy the file right now.');
            }
            try {
                $storage->streamFileForUser((string) $sourceDrive['storage_key'], $sourceFolder, $fileName, $handle);
            } finally {
                fclose($handle);
            }
            $storage->storeServerFile((string) $targetDrive['storage_key'], $targetFolder, $temporary, $targetName);
            // Never remove the original until the copy is confirmed to be complete.
            if ($storage->fileSizeForUser((string) $targetDrive['storage_key'], $targetFolder, $targetName) !== $size) {
                $storage->deleteFileForUser((string) $targetDrive['storage_key'], $targetFolder, $targetName);
                throw new RuntimeException('the copy did not match the original, so the original was kept.');
            }
        } catch (\Throwable $exception) {
            \App\Services\StorageActivityService::failed($pdo, $move ? 'move' : 'copy', null, $sourceFolder . '/' . $fileName, $exception->getMessage());
            if ($reserve) {
                $this->releaseDriveQuota($pdo, (int) $targetDrive['id'], (int) $targetDrive['owner_user_id'], $size);
            }
            throw new RuntimeException('The file could not be copied: ' . $exception->getMessage());
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                @unlink($temporary);
            }
        }
        if ($move) {
            $storage->deleteFileForUser((string) $sourceDrive['storage_key'], $sourceFolder, $fileName);
            if (!$sameDrive && $size > 0) {
                $this->releaseDriveQuota($pdo, (int) $sourceDrive['id'], (int) $sourceDrive['owner_user_id'], $size);
            }
        }
    }

    /** "report.pdf" -> "report copy.pdf", "report copy 2.pdf" ... when the name is taken in that folder. */
    private function freeFileName(StorageProvisioner $storage, array $drive, string $folderName, string $fileName): string
    {
        $taken = [];
        foreach ($storage->listContents((string) $drive['storage_key'], $folderName) as $entry) {
            $taken[strtolower((string) $entry['name'])] = true;
        }
        if (!isset($taken[strtolower($fileName)])) {
            return $fileName;
        }
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $base = $extension !== '' ? substr($fileName, 0, -strlen($extension) - 1) : $fileName;
        for ($n = 1; $n < 1000; $n++) {
            $candidate = $base . ($n === 1 ? ' copy' : ' copy ' . $n) . ($extension !== '' ? '.' . $extension : '');
            if (!isset($taken[strtolower($candidate)])) {
                return $candidate;
            }
        }
        throw new \InvalidArgumentException('Too many copies of this file.');
    }

    private function assertValidFileName(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255
            || str_contains($name, '/') || str_contains($name, '\\') || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new \InvalidArgumentException('Choose a valid file name.');
        }
    }

    /** Delete a folder by moving its files into the Trash Bin. Returns how many files were moved. */
    private function folderToTrash(PDO $pdo, array $drive, string $folderName): int
    {
        $driveFolders = (new \App\Services\StorageDriveService($pdo, $this->storageProvisioner($pdo)))->folders((int) $drive['id']);
        $moved = 0;
        foreach (array_reverse(\App\Support\FolderPath::tree($driveFolders, $folderName)) as $path) {
            $moved += $this->oneFolderToTrash($pdo, $drive, $path);
        }

        return $moved;
    }

    /** Moves one folder's files into the Trash Bin and removes the (now empty) folder. */
    private function oneFolderToTrash(PDO $pdo, array $drive, string $folderName): int
    {
        $storage = $this->storageProvisioner($pdo);
        $trash = StorageProvisioner::TRASH_FOLDER;
        $moved = 0;
        foreach ($storage->listContents((string) $drive['storage_key'], $folderName) as $entry) {
            if ($entry['type'] === 'folder') {
                continue;
            }
            $target = $this->freeFileName($storage, $drive, $trash, (string) $entry['name']);
            $this->transferFile($pdo, $drive, $folderName, (string) $entry['name'], $drive, $trash, $target, true);
            $moved++;
        }
        $storage->removeEmptyFolderForUser((string) $drive['storage_key'], $folderName);
        $pdo->prepare('DELETE FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name')
            ->execute(['drive_id' => $drive['id'], 'folder_name' => $folderName]);
        try {
            $pdo->prepare('DELETE FROM storage_folder_permissions WHERE drive_id = :drive_id AND folder_name = :folder_name')
                ->execute(['drive_id' => $drive['id'], 'folder_name' => $folderName]);
        } catch (PDOException) {
        }

        return $moved;
    }

    /**
     * Every drive gets the default folders (Documents, Images, Videos, Audio, System, Trash Bin).
     * Older drives get any that are missing added the first time Storage opens.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    private function ensureDefaultFolders(PDO $pdo, array $drive, array $folders): array
    {
        $storage = $this->storageProvisioner($pdo);
        // Old starting folders (Media, Themes, Widgets, Video) are retired: their files move to
        // Audio / Videos / Images / Documents, then the folder is removed.
        foreach (array_intersect(['Media', 'Themes', 'Widgets', 'Video'], $folders) as $legacy) {
            try {
                foreach ($storage->listContents((string) $drive['storage_key'], $legacy) as $entry) {
                    if ($entry['type'] === 'folder') {
                        continue;
                    }
                    $kind = self::previewType((string) $entry['name'])[0] ?? '';
                    $target = $kind === 'audio' ? 'Audio' : ($kind === 'video' ? 'Videos' : ($kind === 'image' ? 'Images' : 'Documents'));
                    if (!in_array($target, $folders, true)) {
                        $storage->createFolderForUser((string) $drive['storage_key'], $target);
                    }
                    $name = $this->freeFileName($storage, $drive, $target, (string) $entry['name']);
                    $this->transferFile($pdo, $drive, $legacy, (string) $entry['name'], $drive, $target, $name, true);
                }
                $storage->removeEmptyFolderForUser((string) $drive['storage_key'], $legacy);
                $pdo->prepare('DELETE FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name')
                    ->execute(['drive_id' => $drive['id'], 'folder_name' => $legacy]);
                $folders = array_values(array_diff($folders, [$legacy]));
            } catch (\Throwable $exception) {
                error_log('Could not retire the ' . $legacy . ' folder: ' . $exception->getMessage());
            }
        }
        $missing = array_values(array_diff(StorageProvisioner::DEFAULT_FOLDERS, $folders));
        if ($missing === []) {
            return $folders;
        }
        foreach ($missing as $folderName) {
            try {
                try {
                    $storage->createFolderForUser((string) $drive['storage_key'], $folderName);
                } catch (RuntimeException) {
                    // Already there in storage; just record it.
                }
                $pdo->prepare('INSERT INTO storage_drive_folders (drive_id, folder_name, created_at) VALUES (:drive_id, :folder_name, :created_at)')
                    ->execute(['drive_id' => $drive['id'], 'folder_name' => $folderName, 'created_at' => gmdate('Y-m-d H:i:s')]);
                $folders[] = $folderName;
            } catch (\Throwable) {
            }
        }
        sort($folders);

        return $folders;
    }

    /** Save the Storage view (list, small, medium, large, jumbo). */
    public function saveViewMode(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $view = is_string($_POST['view'] ?? null) ? (string) $_POST['view'] : '';
        if (!in_array($view, ['list', 'small', 'medium', 'large', 'jumbo'], true)) {
            http_response_code(422);
            return;
        }
        $pdo = app_db();
        $statement = $pdo->prepare('SELECT preferences_json FROM user_preferences WHERE user_id = :user_id');
        $statement->execute(['user_id' => $user['id']]);
        $preferences = json_decode((string) $statement->fetchColumn(), true);
        $preferences = is_array($preferences) ? $preferences : [];
        $preferences['storage_view'] = $view;
        $pdo->prepare('UPDATE user_preferences SET preferences_json = :json WHERE user_id = :user_id')
            ->execute(['json' => json_encode($preferences, JSON_THROW_ON_ERROR), 'user_id' => $user['id']]);
        http_response_code(204);
    }

    /** Folder Properties: About details and (for the Host) the Team Access grid, as JSON. */
    public function folderInfo(): void
    {
        $user = $this->requireWorkspaceUser();
        header('Content-Type: application/json');
        header('Cache-Control: private, no-store');
        $folderName = is_string($_GET['folder'] ?? null) ? trim((string) $_GET['folder']) : '';
        $driveId = filter_var($_GET['drive_id'] ?? '', FILTER_VALIDATE_INT);
        $pdo = app_db();
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        try {
            if ($driveId === false || $driveId === null) {
                throw new \InvalidArgumentException('Folder not found.');
            }
            $drive = $driveService->driveForUser((int) $user['id'], (int) $driveId);
            $this->assertFolder($driveService->folders((int) $drive['id']), $folderName);
            $this->assertFolderPermission($pdo, $drive, (int) $user['id'], $folderName, 'read');
        } catch (\InvalidArgumentException) {
            http_response_code(404);
            echo json_encode(['error' => 'Folder not found.']);
            return;
        }
        $files = 0;
        $bytes = 0;
        $modified = 0;
        try {
            foreach ($storage->listContents((string) $drive['storage_key'], $folderName) as $entry) {
                if ($entry['type'] === 'folder') {
                    continue;
                }
                $files++;
                $bytes += (int) $entry['size'];
                $modified = max($modified, (int) $entry['modified_at']);
            }
        } catch (RuntimeException) {
        }
        $created = $pdo->prepare('SELECT created_at FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name');
        $created->execute(['drive_id' => $drive['id'], 'folder_name' => $folderName]);
        $createdAt = (string) $created->fetchColumn();
        $canManage = $driveService->canManageDrive((int) $user['id'], $drive);
        $members = [];
        if ($canManage) {
            foreach ($driveService->teamAccessForDrive((int) $user['id'], (int) $drive['id']) as $member) {
                $members[] = [
                    'id' => $member['id'],
                    'name' => $member['name'] !== '' ? $member['name'] : $member['email'],
                    'email' => $member['email'],
                    'driveAccess' => $member['permission'],
                    'permissions' => $this->memberFolderPermissions($pdo, (int) $drive['id'], $folderName, $member['id'], $member['permission']),
                    'custom' => $this->hasFolderPermissionRow($pdo, (int) $drive['id'], $folderName, $member['id']),
                ];
            }
        }
        echo json_encode([
            'name' => $folderName,
            'type' => in_array($folderName, self::DEFAULT_FOLDERS, true) ? 'Built-in folder' : 'Folder',
            'location' => 'My Drive · ' . (string) $drive['title'],
            'drive' => (string) $drive['drive_identifier'],
            'owner' => trim((string) ($drive['owner_first_name'] ?? '') . ' ' . (string) ($drive['owner_last_name'] ?? '')),
            'files' => $files,
            'size' => $this->formatBytes($bytes),
            'created' => $createdAt !== '' ? gmdate('M j, Y g:i A', (int) strtotime($createdAt . ' UTC')) . ' UTC' : '—',
            'modified' => $modified > 0 ? gmdate('M j, Y g:i A', $modified) . ' UTC' : '—',
            'yourAccess' => array_values(array_map(
                static fn (string $key): string => self::FOLDER_PERMISSIONS[$key],
                $this->folderPermissions($pdo, $drive, (int) $user['id'], $folderName)
            )),
            'canManage' => $canManage,
            'permissionLabels' => self::FOLDER_PERMISSIONS,
            'members' => $members,
        ], JSON_THROW_ON_ERROR);
    }

    /** Save the Team Access checkmark grid for one folder (Host only). */
    public function saveFolderPermissions(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $folderName = is_string($_POST['folder'] ?? null) ? trim((string) $_POST['folder']) : '';
        $pdo = app_db();
        $driveService = new \App\Services\StorageDriveService($pdo, $this->storageProvisioner($pdo));
        $driveId = $this->postedDriveId();
        try {
            $drive = $driveService->driveForUser((int) $user['id'], $driveId);
            $this->assertFolder($driveService->folders((int) $drive['id']), $folderName);
            if (!$driveService->canManageDrive((int) $user['id'], $drive)) {
                throw new \InvalidArgumentException('Only the Host can change team access.');
            }
            $posted = is_array($_POST['perm'] ?? null) ? $_POST['perm'] : [];
            $now = gmdate('Y-m-d H:i:s');
            $pdo->beginTransaction();
            foreach ($driveService->teamAccessForDrive((int) $user['id'], (int) $drive['id']) as $member) {
                $pdo->prepare('DELETE FROM storage_folder_permissions WHERE drive_id = :drive_id AND folder_name = :folder_name AND user_id = :user_id')
                    ->execute(['drive_id' => $drive['id'], 'folder_name' => $folderName, 'user_id' => $member['id']]);
                if ($member['permission'] === 'none') {
                    continue;
                }
                $chosen = is_array($posted[$member['id']] ?? null) ? array_filter($posted[$member['id']], 'is_string') : [];
                $chosen = array_values(array_intersect(array_keys(self::FOLDER_PERMISSIONS), $chosen));
                if ($chosen !== [] && !in_array('read', $chosen, true)) {
                    array_unshift($chosen, 'read');
                }
                $pdo->prepare(
                    'INSERT INTO storage_folder_permissions (drive_id, folder_name, user_id, permissions, updated_at)
                     VALUES (:drive_id, :folder_name, :user_id, :permissions, :updated_at)'
                )->execute([
                    'drive_id' => $drive['id'],
                    'folder_name' => $folderName,
                    'user_id' => $member['id'],
                    'permissions' => implode(',', $chosen),
                    'updated_at' => $now,
                ]);
            }
            $pdo->commit();
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/storage?drive_id=' . $driveId);
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash_message('error', 'Team access could not be saved. Your site may need a database update (php bin/console migrate).');
            redirect('/storage?drive_id=' . $driveId);
        }
        set_flash_message('success', 'Team access saved for ' . $folderName . '.');
        redirect('/storage?drive_id=' . (int) $drive['id']);
    }

    /** @return list<string> what this user may do in one folder */
    private function folderPermissions(PDO $pdo, array $drive, int $userId, string $folderName): array
    {
        if (\App\Support\FolderPath::root($folderName) === StorageProvisioner::SYSTEM_FOLDER) {
            // System files belong to the app: they can be opened and downloaded, never changed here.
            return array_values(array_intersect(['read', 'download'], $this->folderPermissionsUnchecked($pdo, $drive, $userId, $folderName)));
        }

        return $this->folderPermissionsUnchecked($pdo, $drive, $userId, $folderName);
    }

    /** @return list<string> */
    private function folderPermissionsUnchecked(PDO $pdo, array $drive, int $userId, string $folderName): array
    {
        $all = array_keys(self::FOLDER_PERMISSIONS);
        $access = (string) ($drive['access_permission'] ?? '');
        if ($access === 'owner') {
            return $all;
        }
        // A folder inside another folder follows the nearest folder above it that has its own settings.
        for ($path = $folderName; $path !== ''; $path = \App\Support\FolderPath::parent($path)) {
            $row = $this->folderPermissionRow($pdo, (int) $drive['id'], $path, $userId);
            if ($row !== null) {
                return $row;
            }
        }

        return $access === 'write' ? $all : ($access === 'read' ? ['read', 'download'] : []);
    }

    /** @return list<string> */
    private function memberFolderPermissions(PDO $pdo, int $driveId, string $folderName, int $memberId, string $driveAccess): array
    {
        $row = $this->folderPermissionRow($pdo, $driveId, $folderName, $memberId);
        if ($row !== null) {
            return $row;
        }

        return $driveAccess === 'write' ? array_keys(self::FOLDER_PERMISSIONS) : ($driveAccess === 'read' ? ['read', 'download'] : []);
    }

    /** @return list<string>|null null when the member simply follows their drive access */
    private function folderPermissionRow(PDO $pdo, int $driveId, string $folderName, int $userId): ?array
    {
        try {
            $statement = $pdo->prepare(
                'SELECT permissions FROM storage_folder_permissions WHERE drive_id = :drive_id AND folder_name = :folder_name AND user_id = :user_id'
            );
            $statement->execute(['drive_id' => $driveId, 'folder_name' => $folderName, 'user_id' => $userId]);
            $value = $statement->fetchColumn();
        } catch (PDOException) {
            return null;
        }
        if (!is_string($value)) {
            return null;
        }

        return array_values(array_intersect(array_keys(self::FOLDER_PERMISSIONS), explode(',', $value)));
    }

    private function hasFolderPermissionRow(PDO $pdo, int $driveId, string $folderName, int $userId): bool
    {
        return $this->folderPermissionRow($pdo, $driveId, $folderName, $userId) !== null;
    }

    /** @param list<string> $folders */
    private function assertFolder(array $folders, string $folderName): void
    {
        if ($folderName === '' || !in_array($folderName, $folders, true)) {
            throw new \InvalidArgumentException('Folder not found.');
        }
    }

    private function assertNotDefault(string $folderName, string $verb): void
    {
        if (in_array($folderName, self::DEFAULT_FOLDERS, true)) {
            throw new \InvalidArgumentException('Built-in folders like ' . $folderName . ' cannot be ' . $verb . '.');
        }
    }

    private function assertFolderPermission(PDO $pdo, array $drive, int $userId, string $folderName, string $permission): void
    {
        if (!in_array($permission, $this->folderPermissions($pdo, $drive, $userId, $folderName), true)) {
            throw new \InvalidArgumentException('You do not have ' . strtolower(self::FOLDER_PERMISSIONS[$permission]) . ' access to ' . $folderName . '.');
        }
    }

    private function assertValidFolderName(string $name): void
    {
        if (preg_match('/^[A-Za-z0-9 _-]{1,64}$/', $name) !== 1) {
            throw new \InvalidArgumentException('Folder names can use letters, numbers, spaces, - and _ (up to 64 characters).');
        }
    }

    /** @param list<string> $folders A free "… copy" name next to $path (same parent folder). */
    private function copyName(string $path, array $folders): string
    {
        $parent = \App\Support\FolderPath::parent($path);
        $name = \App\Support\FolderPath::name($path);
        for ($n = 1; $n < 1000; $n++) {
            $suffix = $n === 1 ? ' copy' : ' copy ' . $n;
            $candidate = \App\Support\FolderPath::join($parent, mb_substr($name, 0, 64 - strlen($suffix)) . $suffix);
            if (!in_array($candidate, $folders, true)) {
                return $candidate;
            }
        }
        throw new \InvalidArgumentException('Too many copies of this folder.');
    }

    private function assertValidFolderPath(string $path): void
    {
        if (!\App\Support\FolderPath::isValid($path)) {
            throw new \InvalidArgumentException('Folders can go ' . \App\Support\FolderPath::MAX_DEPTH . ' levels deep, with up to ' . \App\Support\FolderPath::MAX_LENGTH . ' characters in the full path.');
        }
    }

    /** The Trash Bin and System folder can't have folders made or moved inside them. */
    private function assertCanHoldFolders(string $path): void
    {
        $root = \App\Support\FolderPath::root($path);
        if ($root === StorageProvisioner::TRASH_FOLDER || $root === 'System') {
            throw new \InvalidArgumentException('Folders can\'t be put inside ' . $root . '.');
        }
    }

    /**
     * Every folder inside $from still has a valid path once moved to $to.
     *
     * @param list<string> $folders
     */
    private function assertTreeFits(array $folders, string $from, string $to): void
    {
        foreach (\App\Support\FolderPath::tree($folders, $from) as $path) {
            $this->assertValidFolderPath(\App\Support\FolderPath::rebase($path, $from, $to));
        }
    }

    /**
     * Where a dragged folder ends up inside $targetParent ("" = top of the drive), after every check.
     * Returns null when it is already there.
     *
     * @param list<string> $folders
     */
    private function moveDestination(PDO $pdo, \App\Services\StorageDriveService $driveService, array $user, array $drive, array $folders, string $folderName, string $targetParent): ?string
    {
        if ($targetParent !== '') {
            $this->assertFolder($folders, $targetParent);
            if (\App\Support\FolderPath::isWithin($targetParent, $folderName)) {
                throw new \InvalidArgumentException('A folder can\'t go inside itself.');
            }
            $this->assertCanHoldFolders($targetParent);
            $this->assertFolderPermission($pdo, $drive, (int) $user['id'], $targetParent, 'write');
        } elseif (!$driveService->canWriteDrive($drive)) {
            throw new \InvalidArgumentException('You have read-only access to this drive.');
        }
        if (\App\Support\FolderPath::parent($folderName) === $targetParent) {
            return null;
        }
        $newPath = \App\Support\FolderPath::join($targetParent, \App\Support\FolderPath::name($folderName));
        if (in_array($newPath, $folders, true)) {
            throw new \InvalidArgumentException(($targetParent === '' ? $drive['title'] : \App\Support\FolderPath::name($targetParent)) . ' already has a folder named "' . \App\Support\FolderPath::name($folderName) . '".');
        }
        $this->assertTreeFits($folders, $folderName, $newPath);

        return $newPath;
    }

    private function folderUrl(array $drive, string $folder): string
    {
        return '/storage?drive_id=' . (int) $drive['id'] . ($folder !== '' ? '&folder=' . rawurlencode($folder) : '');
    }

    /**
     * Copy (or move) a folder with every folder and file inside it, possibly to another drive.
     * New folders are made first (parents before children), then files are copied; the originals are
     * removed only after everything copied. If anything fails, what was made is removed again.
     */
    private function transferTree(PDO $pdo, array $sourceDrive, string $sourcePath, array $targetDrive, string $targetPath, bool $move): void
    {
        $storage = $this->storageProvisioner($pdo);
        $driveService = new \App\Services\StorageDriveService($pdo, $storage);
        $sourceKey = (string) $sourceDrive['storage_key'];
        $targetKey = (string) $targetDrive['storage_key'];
        $sameDrive = (int) $sourceDrive['id'] === (int) $targetDrive['id'];
        $tree = \App\Support\FolderPath::tree($driveService->folders((int) $sourceDrive['id']), $sourcePath);
        $files = [];
        $total = 0;
        foreach ($tree as $path) {
            $files[$path] = array_values(array_filter($storage->listContents($sourceKey, $path), static fn (array $entry): bool => $entry['type'] !== 'folder'));
            $total += array_sum(array_map(static fn (array $entry): int => (int) $entry['size'], $files[$path]));
        }
        $reserve = !($move && $sameDrive) && $total > 0;
        if ($reserve && !$this->reserveDriveQuota($pdo, (int) $targetDrive['id'], (int) $targetDrive['owner_user_id'], $total)) {
            throw new \InvalidArgumentException('There is not enough space on ' . $targetDrive['title'] . ' for this folder.');
        }

        $created = [];
        $copied = [];
        try {
            foreach ($tree as $path) {
                $newPath = \App\Support\FolderPath::rebase($path, $sourcePath, $targetPath);
                $storage->createFolderForUser($targetKey, $newPath);
                $created[] = $newPath;
                $pdo->prepare('INSERT INTO storage_drive_folders (drive_id, folder_name, created_at) VALUES (:drive_id, :folder_name, :created_at)')
                    ->execute(['drive_id' => $targetDrive['id'], 'folder_name' => $newPath, 'created_at' => gmdate('Y-m-d H:i:s')]);
            }
            foreach ($tree as $path) {
                $newPath = \App\Support\FolderPath::rebase($path, $sourcePath, $targetPath);
                foreach ($files[$path] as $entry) {
                    $this->copyStoredFile($storage, $sourceKey, $path, (string) $entry['name'], $targetKey, $newPath);
                    $copied[] = [$newPath, (string) $entry['name']];
                }
            }
        } catch (\Throwable $exception) {
            foreach ($copied as [$path, $name]) {
                try {
                    $storage->deleteFileForUser($targetKey, $path, $name);
                } catch (\Throwable) {
                }
            }
            foreach (array_reverse($created) as $path) {
                try {
                    $storage->removeEmptyFolderForUser($targetKey, $path);
                } catch (\Throwable) {
                }
                $pdo->prepare('DELETE FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name')
                    ->execute(['drive_id' => $targetDrive['id'], 'folder_name' => $path]);
            }
            if ($reserve) {
                $this->releaseDriveQuota($pdo, (int) $targetDrive['id'], (int) $targetDrive['owner_user_id'], $total);
            }
            throw new RuntimeException('The folder could not be ' . ($move ? 'moved' : 'copied') . ': ' . $exception->getMessage());
        }

        if (!$move) {
            return;
        }
        foreach (array_reverse($tree) as $path) {
            foreach ($files[$path] as $entry) {
                $storage->deleteFileForUser($sourceKey, $path, (string) $entry['name']);
            }
            $storage->removeEmptyFolderForUser($sourceKey, $path);
            $pdo->prepare('DELETE FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name')
                ->execute(['drive_id' => $sourceDrive['id'], 'folder_name' => $path]);
            try {
                if ($sameDrive) {
                    $pdo->prepare('UPDATE storage_folder_permissions SET folder_name = :new_name WHERE drive_id = :drive_id AND folder_name = :old_name')
                        ->execute(['new_name' => \App\Support\FolderPath::rebase($path, $sourcePath, $targetPath), 'drive_id' => $sourceDrive['id'], 'old_name' => $path]);
                } else {
                    $pdo->prepare('DELETE FROM storage_folder_permissions WHERE drive_id = :drive_id AND folder_name = :folder_name')
                        ->execute(['drive_id' => $sourceDrive['id'], 'folder_name' => $path]);
                }
            } catch (PDOException) {
            }
        }
        if (!$sameDrive && $total > 0) {
            $this->releaseDriveQuota($pdo, (int) $sourceDrive['id'], (int) $sourceDrive['owner_user_id'], $total);
        }
    }

    /** Copies one stored file to another folder (any drive, any storage backend). */
    private function copyStoredFile(StorageProvisioner $storage, string $sourceKey, string $sourceFolder, string $fileName, string $targetKey, string $targetFolder): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'onslo-copy-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to copy the folder right now.');
        }
        try {
            $handle = fopen($temporary, 'wb');
            if ($handle === false) {
                throw new RuntimeException('Unable to copy the folder right now.');
            }
            try {
                $storage->streamFileForUser($sourceKey, $sourceFolder, $fileName, $handle);
            } finally {
                fclose($handle);
            }
            $storage->storeServerFile($targetKey, $targetFolder, $temporary, $fileName);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * Copy (or move) every file in one folder into a new folder, possibly on another drive.
     * Files are copied first; the originals are removed only after every copy worked.
     */
    private function transferFolder(PDO $pdo, array $sourceDrive, string $sourceName, array $targetDrive, string $targetName, bool $move): void
    {
        $storage = $this->storageProvisioner($pdo);
        $sourceKey = (string) $sourceDrive['storage_key'];
        $targetKey = (string) $targetDrive['storage_key'];
        $sameDrive = (int) $sourceDrive['id'] === (int) $targetDrive['id'];
        $files = array_values(array_filter(
            $storage->listContents($sourceKey, $sourceName),
            static fn (array $entry): bool => $entry['type'] !== 'folder'
        ));
        $total = array_sum(array_map(static fn (array $entry): int => (int) $entry['size'], $files));
        $reserve = !($move && $sameDrive) && $total > 0;
        if ($reserve && !$this->reserveDriveQuota($pdo, (int) $targetDrive['id'], (int) $targetDrive['owner_user_id'], $total)) {
            throw new \InvalidArgumentException('There is not enough space on ' . $targetDrive['title'] . ' for this folder.');
        }

        $copied = [];
        $folderCreated = false;
        try {
            $storage->createFolderForUser($targetKey, $targetName);
            $folderCreated = true;
            $pdo->prepare('INSERT INTO storage_drive_folders (drive_id, folder_name, created_at) VALUES (:drive_id, :folder_name, :created_at)')
                ->execute(['drive_id' => $targetDrive['id'], 'folder_name' => $targetName, 'created_at' => gmdate('Y-m-d H:i:s')]);
            foreach ($files as $entry) {
                $temporary = tempnam(sys_get_temp_dir(), 'onslo-copy-');
                if ($temporary === false) {
                    throw new RuntimeException('Unable to copy the folder right now.');
                }
                try {
                    $handle = fopen($temporary, 'wb');
                    if ($handle === false) {
                        throw new RuntimeException('Unable to copy the folder right now.');
                    }
                    try {
                        $storage->streamFileForUser($sourceKey, $sourceName, (string) $entry['name'], $handle);
                    } finally {
                        fclose($handle);
                    }
                    $storage->storeServerFile($targetKey, $targetName, $temporary, (string) $entry['name']);
                    $copied[] = (string) $entry['name'];
                } finally {
                    if (is_file($temporary)) {
                        @unlink($temporary);
                    }
                }
            }
        } catch (\Throwable $exception) {
            foreach ($copied as $name) {
                try {
                    $storage->deleteFileForUser($targetKey, $targetName, $name);
                } catch (\Throwable) {
                }
            }
            if ($folderCreated) {
                try {
                    $storage->removeEmptyFolderForUser($targetKey, $targetName);
                } catch (\Throwable) {
                }
            }
            $pdo->prepare('DELETE FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name')
                ->execute(['drive_id' => $targetDrive['id'], 'folder_name' => $targetName]);
            if ($reserve) {
                $this->releaseDriveQuota($pdo, (int) $targetDrive['id'], (int) $targetDrive['owner_user_id'], $total);
            }
            throw new RuntimeException('The folder could not be copied: ' . $exception->getMessage());
        }

        if (!$move) {
            return;
        }
        foreach ($files as $entry) {
            $storage->deleteFileForUser($sourceKey, $sourceName, (string) $entry['name']);
        }
        $storage->removeEmptyFolderForUser($sourceKey, $sourceName);
        $pdo->prepare('DELETE FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name')
            ->execute(['drive_id' => $sourceDrive['id'], 'folder_name' => $sourceName]);
        if (!$sameDrive && $total > 0) {
            $this->releaseDriveQuota($pdo, (int) $sourceDrive['id'], (int) $sourceDrive['owner_user_id'], $total);
        }
        try {
            if ($sameDrive) {
                $pdo->prepare('UPDATE storage_folder_permissions SET folder_name = :new_name WHERE drive_id = :drive_id AND folder_name = :old_name')
                    ->execute(['new_name' => $targetName, 'drive_id' => $sourceDrive['id'], 'old_name' => $sourceName]);
            } else {
                $pdo->prepare('DELETE FROM storage_folder_permissions WHERE drive_id = :drive_id AND folder_name = :folder_name')
                    ->execute(['drive_id' => $sourceDrive['id'], 'folder_name' => $sourceName]);
            }
        } catch (PDOException) {
        }
    }

    /** Delete a folder and every file in it, and give the space back. */
    private function deleteFolderAndContents(PDO $pdo, array $drive, string $folderName): void
    {
        $storage = $this->storageProvisioner($pdo);
        $key = (string) $drive['storage_key'];
        $freed = 0;
        foreach ($storage->listContents($key, $folderName) as $entry) {
            if ($entry['type'] === 'folder') {
                continue;
            }
            $freed += $storage->deleteFileForUser($key, $folderName, (string) $entry['name']);
        }
        if ($freed > 0) {
            $this->releaseDriveQuota($pdo, (int) $drive['id'], (int) $drive['owner_user_id'], $freed);
        }
        $storage->removeEmptyFolderForUser($key, $folderName);
        $pdo->prepare('DELETE FROM storage_drive_folders WHERE drive_id = :drive_id AND folder_name = :folder_name')
            ->execute(['drive_id' => $drive['id'], 'folder_name' => $folderName]);
        try {
            $pdo->prepare('DELETE FROM storage_folder_permissions WHERE drive_id = :drive_id AND folder_name = :folder_name')
                ->execute(['drive_id' => $drive['id'], 'folder_name' => $folderName]);
        } catch (PDOException) {
        }
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' bytes';
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return number_format($value, $value >= 10 ? 0 : 1) . ' ' . $units[$unit];
    }

    private function ensureSharedDriveTables(PDO $pdo): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $statements = match ($driver) {
            'sqlite' => [
                'CREATE TABLE IF NOT EXISTS shared_drive_members (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
                    team_name TEXT NOT NULL DEFAULT "team-drive",
                    created_at TEXT NOT NULL
                )',
                'CREATE TABLE IF NOT EXISTS storage_file_permissions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    folder_name TEXT NOT NULL,
                    file_name TEXT NOT NULL,
                    visibility TEXT NOT NULL DEFAULT "team",
                    allowed_users_json TEXT NOT NULL DEFAULT "[]",
                    is_locked INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    UNIQUE (user_id, folder_name, file_name)
                )',
            ],
            'mysql' => [
                'CREATE TABLE IF NOT EXISTS shared_drive_members (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id BIGINT UNSIGNED NOT NULL UNIQUE,
                    team_name VARCHAR(64) NOT NULL DEFAULT "team-drive",
                    created_at DATETIME NOT NULL,
                    CONSTRAINT shared_drive_members_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE IF NOT EXISTS storage_file_permissions (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id BIGINT UNSIGNED NOT NULL,
                    folder_name VARCHAR(128) NOT NULL,
                    file_name VARCHAR(255) NOT NULL,
                    visibility VARCHAR(16) NOT NULL DEFAULT "team",
                    allowed_users_json JSON NOT NULL,
                    is_locked TINYINT(1) NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    UNIQUE KEY storage_file_perm_unique (user_id, folder_name, file_name),
                    CONSTRAINT storage_file_perm_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ],
            'pgsql' => [
                'CREATE TABLE IF NOT EXISTS shared_drive_members (
                    id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    user_id BIGINT NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
                    team_name VARCHAR(64) NOT NULL DEFAULT "team-drive",
                    created_at TIMESTAMP NOT NULL
                )',
                'CREATE TABLE IF NOT EXISTS storage_file_permissions (
                    id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    folder_name VARCHAR(128) NOT NULL,
                    file_name VARCHAR(255) NOT NULL,
                    visibility VARCHAR(16) NOT NULL DEFAULT "team",
                    allowed_users_json JSONB NOT NULL DEFAULT "[]"::jsonb,
                    is_locked SMALLINT NOT NULL DEFAULT 0,
                    created_at TIMESTAMP NOT NULL,
                    updated_at TIMESTAMP NOT NULL,
                    UNIQUE (user_id, folder_name, file_name)
                )',
            ],
            default => [],
        };

        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }
    }

    /** @return list<array{id:int,name:string,email:string}> */
    private function teamMembers(PDO $pdo, int $userId): array
    {
        $this->ensureSharedDriveTables($pdo);
        $teamStatement = $pdo->prepare(
            'SELECT u.id, u.first_name, u.last_name, u.email
             FROM shared_drive_members s
             JOIN users u ON u.id = s.user_id
             WHERE s.team_name = :team_name ORDER BY u.first_name, u.last_name, u.id'
        );
        $teamStatement->execute(['team_name' => 'team-drive']);
        $members = $teamStatement->fetchAll(PDO::FETCH_ASSOC);
        if ($members !== []) {
            return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => trim((string) $row['first_name'] . ' ' . $row['last_name']), 'email' => (string) $row['email']], $members);
        }

        $allStatement = $pdo->query(
            'SELECT id, first_name, last_name, email FROM users ORDER BY first_name, last_name, id'
        );
        $allUsers = $allStatement->fetchAll(PDO::FETCH_ASSOC);
        $insert = $pdo->prepare('INSERT OR IGNORE INTO shared_drive_members (user_id, team_name, created_at) VALUES (:user_id, :team_name, :created_at)');
        foreach ($allUsers as $row) {
            $insert->execute(['user_id' => (int) $row['id'], 'team_name' => 'team-drive', 'created_at' => gmdate('Y-m-d H:i:s')]);
        }

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => trim((string) $row['first_name'] . ' ' . $row['last_name']), 'email' => (string) $row['email']], $allUsers);
    }

    /** @return list<array{name:string, owner_name:string, owner_email:string, size:int, modified_at:int, visibility:string, allowed_users:list<int>, locked:bool}> */
    private function teamDriveContents(PDO $pdo, int $viewerUserId): array
    {
        $this->ensureSharedDriveTables($pdo);
        $memberIds = array_map(static fn (array $member): int => (int) $member['id'], $this->teamMembers($pdo, $viewerUserId));
        if ($memberIds === []) {
            return [];
        }

        $memberIdsPlaceholder = implode(',', array_fill(0, count($memberIds), '?'));
        $statement = $pdo->prepare(
            'SELECT p.user_id, p.folder_name, p.file_name, p.visibility, p.allowed_users_json, p.is_locked,
                    u.first_name, u.last_name
             FROM storage_file_permissions p
             JOIN users u ON u.id = p.user_id
             WHERE p.user_id IN (' . $memberIdsPlaceholder . ')
             ORDER BY p.user_id, p.folder_name, p.file_name'
        );
        $statement->execute($memberIds);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $contents = [];
        foreach ($rows as $row) {
            $ownerUserId = (int) $row['user_id'];
            $permission = $this->sharedFilePermissionPayload($row);
            if (!$this->canViewFile($pdo, $viewerUserId, $ownerUserId, $permission)) {
                continue;
            }
            $storageKey = $this->storageAccount($pdo, $ownerUserId)['storage_key'];
            $folderName = (string) $row['folder_name'];
            $fileName = (string) $row['file_name'];
            try {
                $details = $this->storageProvisioner()->fileDetailsForUser((string) $storageKey, $folderName, $fileName);
            } catch (RuntimeException) {
                $details = null;
            }
            if ($details === null) {
                continue;
            }
            $contents[] = [
                'name' => $fileName,
                'owner_name' => trim((string) $row['first_name'] . ' ' . $row['last_name']),
                'owner_email' => '',
                'size' => $details['size'],
                'modified_at' => $details['modified_at'],
                'visibility' => $permission['visibility'],
                'allowed_users' => $permission['allowed_users'],
                'locked' => $permission['locked'],
                'owner_user_id' => $ownerUserId,
                'folder_name' => $folderName,
            ];
        }

        return $contents;
    }

    private function sharedFilePermission(PDO $pdo, int $viewerUserId, string $fileName): ?array
    {
        $statement = $pdo->prepare(
            'SELECT p.user_id, p.folder_name, p.file_name, p.visibility, p.allowed_users_json, p.is_locked,
                    u.first_name, u.last_name, u.email
             FROM storage_file_permissions p
             JOIN users u ON u.id = p.user_id
             WHERE p.file_name = :file_name AND p.user_id IN (
                 SELECT user_id FROM shared_drive_members WHERE team_name = :team_name
             )
             ORDER BY p.updated_at DESC LIMIT 1'
        );
        $statement->execute(['file_name' => trim($fileName), 'team_name' => 'team-drive']);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $permission = $this->sharedFilePermissionPayload($row);
        if (!$this->canViewFile($pdo, $viewerUserId, (int) $row['user_id'], $permission)) {
            return null;
        }

        return [
            'user_id' => (int) $row['user_id'],
            'folder_name' => (string) $row['folder_name'],
            'file_name' => (string) $row['file_name'],
            'visibility' => $permission['visibility'],
            'allowed_users' => $permission['allowed_users'],
            'locked' => $permission['locked'],
        ];
    }

    /** @return array{visibility:string, allowed_users:list<int>, locked:bool} */
    private function sharedFilePermissionPayload(array $row): array
    {
        $allowed = json_decode((string) ($row['allowed_users_json'] ?? '[]'), true);
        $allowedUsers = is_array($allowed) ? array_values(array_filter(array_map(static fn ($value): int => is_numeric((string) $value) ? (int) $value : 0, $allowed), static fn (int $id): bool => $id > 0)) : [];

        return [
            'visibility' => in_array((string) ($row['visibility'] ?? 'team'), ['team', 'private', 'shared'], true) ? (string) $row['visibility'] : 'team',
            'allowed_users' => $allowedUsers,
            'locked' => ((int) ($row['is_locked'] ?? 0)) === 1,
        ];
    }

    private function canViewFile(PDO $pdo, int $viewerUserId, int $ownerUserId, array $permission): bool
    {
        if ($viewerUserId === $ownerUserId) {
            return true;
        }
        if (($permission['visibility'] ?? 'team') === 'private') {
            return false;
        }
        if (($permission['visibility'] ?? 'team') === 'team') {
            $teamStatement = $pdo->prepare('SELECT 1 FROM shared_drive_members WHERE user_id = :user_id AND team_name = :team_name LIMIT 1');
            $teamStatement->execute(['user_id' => $viewerUserId, 'team_name' => 'team-drive']);
            return $teamStatement->fetchColumn() !== false;
        }

        return in_array($viewerUserId, $permission['allowed_users'] ?? [], true);
    }

    private function canEditFile(PDO $pdo, int $viewerUserId, array $row): bool
    {
        if ((int) $row['user_id'] === $viewerUserId) {
            return true;
        }
        $permission = $this->sharedFilePermissionPayload($row);
        if ($permission['locked']) {
            return false;
        }
        if ($permission['visibility'] === 'team') {
            $teamStatement = $pdo->prepare('SELECT 1 FROM shared_drive_members WHERE user_id = :user_id AND team_name = :team_name LIMIT 1');
            $teamStatement->execute(['user_id' => $viewerUserId, 'team_name' => 'team-drive']);
            return $teamStatement->fetchColumn() !== false;
        }

        return in_array($viewerUserId, $permission['allowed_users'], true);
    }

    private function requireWorkspaceUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        return $user;
    }

    private function validateCsrf(): bool
    {
        $token = $_POST['_token'] ?? null;
        if (Csrf::isValid(is_string($token) ? $token : null)) {
            return true;
        }
        render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);

        return false;
    }

    private function storageAccount(PDO $pdo, int $userId): array
    {
        $statement = $pdo->prepare(
            'SELECT storage_key, quota_bytes, used_bytes FROM storage_accounts WHERE user_id = :user_id'
        );
        $statement->execute(['user_id' => $userId]);
        $account = $statement->fetch(PDO::FETCH_ASSOC);
        if ($account === false) {
            throw new RuntimeException('Storage account is not configured.');
        }

        return $account;
    }

    private function folderExists(PDO $pdo, int $userId, string $folderName): bool
    {
        $statement = $pdo->prepare(
            'SELECT 1 FROM storage_folders WHERE user_id = :user_id AND folder_name = :folder_name'
        );
        $statement->execute(['user_id' => $userId, 'folder_name' => $folderName]);

        return $statement->fetchColumn() !== false;
    }

    private function releaseQuota(PDO $pdo, int $userId, int $size): void
    {
        if ($size === 0) {
            return;
        }
        $statement = $pdo->prepare(
            'UPDATE storage_accounts
             SET used_bytes = CASE WHEN used_bytes >= :check_size THEN used_bytes - :subtract_size ELSE 0 END,
                 updated_at = :updated_at WHERE user_id = :user_id'
        );
        $statement->execute([
            'check_size' => $size,
            'subtract_size' => $size,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'user_id' => $userId,
        ]);
        if ($statement->rowCount() === 0) {
            throw new RuntimeException('Unable to update storage usage.');
        }
    }

    private function addQuota(PDO $pdo, int $userId, int $size): void
    {
        $statement = $pdo->prepare(
            'UPDATE storage_accounts SET used_bytes = used_bytes + :size, updated_at = :updated_at
             WHERE user_id = :user_id'
        );
        $statement->execute([
            'size' => $size,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'user_id' => $userId,
        ]);
        if ($statement->rowCount() === 0) {
            throw new RuntimeException('Unable to restore storage usage after a failed delete.');
        }
    }

    private function reserveDriveQuota(PDO $pdo, int $driveId, int $ownerUserId, int $size): bool
    {
        $pdo->beginTransaction();
        try {
            $account = $pdo->prepare(
                'UPDATE storage_accounts
                 SET used_bytes = used_bytes + :size, updated_at = :updated_at
                 WHERE user_id = :user_id AND used_bytes + :size_check <= quota_bytes'
            );
            $account->execute([
                'size' => $size,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'user_id' => $ownerUserId,
                'size_check' => $size,
            ]);
            if ($account->rowCount() !== 1) {
                $pdo->rollBack();
                return false;
            }

            $drive = $pdo->prepare(
                'UPDATE storage_drives
                 SET used_bytes = used_bytes + :size, updated_at = :updated_at
                 WHERE id = :drive_id AND owner_user_id = :owner_user_id
                   AND used_bytes + :size_check <= quota_bytes'
            );
            $drive->execute([
                'size' => $size,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'drive_id' => $driveId,
                'owner_user_id' => $ownerUserId,
                'size_check' => $size,
            ]);
            if ($drive->rowCount() !== 1) {
                $pdo->rollBack();
                return false;
            }
            $pdo->commit();
            return true;
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function releaseDriveQuota(PDO $pdo, int $driveId, int $ownerUserId, int $size): void
    {
        $this->adjustDriveQuota($pdo, $driveId, $ownerUserId, $size, false);
    }

    private function addDriveQuota(PDO $pdo, int $driveId, int $ownerUserId, int $size): void
    {
        $this->adjustDriveQuota($pdo, $driveId, $ownerUserId, $size, true);
    }

    private function adjustDriveQuota(PDO $pdo, int $driveId, int $ownerUserId, int $size, bool $add): void
    {
        if ($size <= 0) {
            return;
        }
        $pdo->beginTransaction();
        try {
            $accountSql = $add
                ? 'UPDATE storage_accounts SET used_bytes = used_bytes + :size, updated_at = :updated_at WHERE user_id = :user_id'
                : 'UPDATE storage_accounts SET used_bytes = CASE WHEN used_bytes >= :check_size THEN used_bytes - :subtract_size ELSE 0 END,
                     updated_at = :updated_at WHERE user_id = :user_id';
            $account = $pdo->prepare($accountSql);
            $accountParams = ['updated_at' => gmdate('Y-m-d H:i:s'), 'user_id' => $ownerUserId];
            if ($add) {
                $accountParams['size'] = $size;
            } else {
                $accountParams['check_size'] = $size;
                $accountParams['subtract_size'] = $size;
            }
            $account->execute($accountParams);
            if ($account->rowCount() !== 1) {
                throw new RuntimeException('Unable to update storage usage.');
            }

            $driveSql = $add
                ? 'UPDATE storage_drives SET used_bytes = used_bytes + :size, updated_at = :updated_at
                   WHERE id = :drive_id AND owner_user_id = :owner_user_id'
                : 'UPDATE storage_drives
                   SET used_bytes = CASE WHEN used_bytes >= :check_size THEN used_bytes - :subtract_size ELSE 0 END,
                       updated_at = :updated_at WHERE id = :drive_id AND owner_user_id = :owner_user_id';
            $drive = $pdo->prepare($driveSql);
            $driveParams = ['updated_at' => gmdate('Y-m-d H:i:s'), 'drive_id' => $driveId, 'owner_user_id' => $ownerUserId];
            if ($add) {
                $driveParams['size'] = $size;
            } else {
                $driveParams['check_size'] = $size;
                $driveParams['subtract_size'] = $size;
            }
            $drive->execute($driveParams);
            if ($drive->rowCount() !== 1) {
                throw new RuntimeException('Unable to update storage drive usage.');
            }
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function postedDriveId(): int
    {
        $input = $_POST['drive_id'] ?? '';
        $driveId = is_string($input) ? filter_var($input, FILTER_VALIDATE_INT) : false;
        if ($driveId === false || $driveId === null || $driveId < 1) {
            return 0;
        }

        return (int) $driveId;
    }

    private function storageProvisioner(PDO $pdo): StorageProvisioner
    {
        return new StorageProvisioner(dirname(__DIR__, 3), $pdo);
    }

    private function uploadError(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The uploaded file exceeds the server upload limit.',
            UPLOAD_ERR_PARTIAL => 'The file upload was incomplete. Try again.',
            UPLOAD_ERR_NO_FILE => 'Choose a file to upload.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'The server could not store this upload.',
            default => 'The upload failed. Try again.',
        };
    }
}
