<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use PDO;
use RuntimeException;

final class StorageProvisioner
{
    /** 0.6 GB counted as system files (assets, persistence, etc.) on every member's first drive. */
    public const SYSTEM_FILES_BYTES = 644245094;

    public const DEFAULT_FOLDERS = ['Documents', 'Images', 'Videos', 'Audio', 'System', 'Trash Bin'];
    /** Files in this folder belong to the app (calendars and settings): members can open them but not change them. */
    public const SYSTEM_FOLDER = 'System';

    public const TRASH_FOLDER = 'Trash Bin';

    private readonly StorageDriver $driver;

    public function __construct(string $projectRoot, ?PDO $pdo = null)
    {
        $driver = strtolower(trim((string) Env::get('APP_STORAGE_DRIVER', 'local')));
        $this->driver = match ($driver) {
            'local' => new LocalStorageDriver($projectRoot),
            'webdav' => new WebDavStorageDriver(),
            'r2' => new R2StorageDriver(),
            'database' => new DatabaseStorageDriver(
                $pdo ?? (function_exists('app_db')
                    ? app_db()
                    : throw new RuntimeException('Database storage requires a PDO connection.')),
                $projectRoot
            ),
            default => throw new RuntimeException('Unsupported APP_STORAGE_DRIVER. Use local, webdav, database, or r2.'),
        };
    }

    /** A short-lived direct download link when the storage supports one (Cloudflare R2), otherwise null. */
    public function downloadUrl(string $directoryName, string $folderName, string $fileName): ?string
    {
        return $this->driver instanceof R2StorageDriver
            ? $this->driver->downloadUrl($directoryName, $folderName, $fileName)
            : null;
    }

    public function createForUser(string $publicUserId): string
    {
        return $this->driver->createForUser($publicUserId);
    }

    public function createForDrive(string $publicUserId, int $driveNumber): string
    {
        return $this->driver->createForDrive($publicUserId, $driveNumber);
    }

    public function removeForUser(string $directoryName): void
    {
        $this->driver->removeForUser($directoryName);
    }

    /** @return list<array{name: string, type: string, size: int, modified_at: int}> */
    public function listContents(string $directoryName, string $folderName): array
    {
        return $this->driver->listContents($directoryName, $folderName);
    }

    public function createFolderForUser(string $directoryName, string $folderName): void
    {
        $this->driver->createFolderForUser($directoryName, $folderName);
    }

    public function removeEmptyFolderForUser(string $directoryName, string $folderName): void
    {
        $this->driver->removeEmptyFolderForUser($directoryName, $folderName);
    }

    public function storeUploadedFile(
        string $directoryName,
        string $folderName,
        string $temporaryPath,
        string $fileName
    ): int {
        return $this->driver->storeUploadedFile($directoryName, $folderName, $temporaryPath, $fileName);
    }

    public function writeFileForUser(string $directoryName, string $folderName, string $fileName, string $contents): int
    {
        return $this->driver->writeFileForUser($directoryName, $folderName, $fileName, $contents);
    }

    public function filePathForUser(string $directoryName, string $folderName, string $fileName): string
    {
        if (!$this->driver instanceof LocalStorageDriver) {
            throw new RuntimeException('Files in remote storage have no local filesystem path.');
        }

        return $this->driver->filePathForUser($directoryName, $folderName, $fileName);
    }

    /**
     * Size and modified time of one file, for any storage driver. Returns null when the file is missing.
     *
     * @return array{size: int, modified_at: int}|null
     */
    public function fileDetailsForUser(string $directoryName, string $folderName, string $fileName): ?array
    {
        if ($this->driver instanceof LocalStorageDriver) {
            $path = $this->driver->filePathForUser($directoryName, $folderName, $fileName);
            if (!is_file($path)) {
                return null;
            }

            return ['size' => (int) filesize($path), 'modified_at' => (int) filemtime($path)];
        }

        foreach ($this->driver->listContents($directoryName, $folderName) as $entry) {
            if ($entry['type'] === 'file' && $entry['name'] === $fileName) {
                return ['size' => $entry['size'], 'modified_at' => $entry['modified_at']];
            }
        }

        return null;
    }

    public function driver(): StorageDriver
    {
        return $this->driver;
    }

    public function storeServerFile(string $directoryName, string $folderName, string $temporaryPath, string $fileName): int
    {
        return $this->driver->storeServerFile($directoryName, $folderName, $temporaryPath, $fileName);
    }

    public function fileSizeForUser(string $directoryName, string $folderName, string $fileName): int
    {
        return $this->driver->fileSizeForUser($directoryName, $folderName, $fileName);
    }

    /** @param resource $destination */
    public function streamFileForUser(
        string $directoryName,
        string $folderName,
        string $fileName,
        $destination
    ): void {
        $this->driver->streamFileForUser($directoryName, $folderName, $fileName, $destination);
    }

    public function deleteFileForUser(string $directoryName, string $folderName, string $fileName): int
    {
        return $this->driver->deleteFileForUser($directoryName, $folderName, $fileName);
    }

    /** @return array{ready: bool, detail: string, fix: string} */
    public function readiness(PDO $pdo): array
    {
        return $this->driver->readiness($pdo);
    }
}
