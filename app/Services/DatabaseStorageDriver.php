<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOException;
use RuntimeException;

final class DatabaseStorageDriver implements StorageDriver
{
    /** True only while storeServerFile() runs, for app-made temp files (copy/move). */
    private bool $trustServerFile = false;

    public function storeServerFile(string $directoryName, string $folderName, string $temporaryPath, string $fileName): int
    {
        $tempDir = realpath(sys_get_temp_dir());
        $real = realpath($temporaryPath);
        if ($tempDir === false || $real === false || !is_file($real) || !str_starts_with($real, $tempDir . DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException('The copied file could not be verified.');
        }
        $this->trustServerFile = true;
        try {
            return $this->storeUploadedFile($directoryName, $folderName, $real, $fileName);
        } finally {
            $this->trustServerFile = false;
        }
    }

    private readonly LocalStorageDriver $legacyLocalStorage;

    public function __construct(private readonly PDO $pdo, string $projectRoot)
    {
        $this->legacyLocalStorage = new LocalStorageDriver($projectRoot);
    }

    public function createForUser(string $publicUserId): string
    {
        return $this->createForDrive($publicUserId, 1);
    }

    public function createForDrive(string $publicUserId, int $driveNumber): string
    {
        if (!preg_match('/\A[A-Za-z0-9]{12}\z/', $publicUserId) || $driveNumber < 1 || $driveNumber > 5) {
            throw new RuntimeException('Invalid public user ID for storage provisioning.');
        }

        return 'UCSD-' . $publicUserId . '-' . str_pad((string) $driveNumber, 3, '0', STR_PAD_LEFT);
    }

    public function removeForUser(string $directoryName): void
    {
        $this->validateDirectoryName($directoryName);
        $this->pdo->prepare('DELETE FROM storage_blobs WHERE storage_key = :storage_key')
            ->execute(['storage_key' => $directoryName]);
    }

    public function listContents(string $directoryName, string $folderName): array
    {
        $this->validateLocation($directoryName, $folderName);
        $statement = $this->pdo->prepare(
            'SELECT file_name, LENGTH(contents) AS size, updated_at
             FROM storage_blobs WHERE storage_key = :storage_key AND folder_name = :folder_name
             ORDER BY file_name'
        );
        $statement->execute(['storage_key' => $directoryName, 'folder_name' => $folderName]);

        $databaseContents = array_map(static fn (array $row): array => [
            'name' => (string) $row['file_name'],
            'type' => 'file',
            'size' => (int) $row['size'],
            'modified_at' => strtotime((string) $row['updated_at']) ?: 0,
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
        if (!$this->legacyLocalStorage->hasFolderForUser($directoryName, $folderName)) {
            return $databaseContents;
        }

        $byName = [];
        foreach ($databaseContents as $entry) {
            $byName[$entry['name']] = $entry;
        }
        foreach ($this->legacyLocalStorage->listContents($directoryName, $folderName) as $entry) {
            $byName[$entry['name']] ??= $entry;
        }
        $contents = array_values($byName);
        usort($contents, static fn (array $left, array $right): int =>
            [$left['type'] === 'folder' ? 0 : 1, mb_strtolower($left['name'])]
            <=> [$right['type'] === 'folder' ? 0 : 1, mb_strtolower($right['name'])]
        );

        return $contents;
    }

    public function createFolderForUser(string $directoryName, string $folderName): void
    {
        $this->validateLocation($directoryName, $folderName);
        $statement = $this->pdo->prepare('SELECT id FROM storage_drives WHERE storage_key = :storage_key');
        $statement->execute(['storage_key' => $directoryName]);
        if ($statement->fetchColumn() === false) {
            throw new RuntimeException('Storage drive is not configured.');
        }
    }

    public function removeEmptyFolderForUser(string $directoryName, string $folderName): void
    {
        $this->validateLocation($directoryName, $folderName);
        if ($this->listContents($directoryName, $folderName) !== []) {
            throw new RuntimeException('Only empty folders can be deleted.');
        }
    }

    public function storeUploadedFile(
        string $directoryName,
        string $folderName,
        string $temporaryPath,
        string $fileName
    ): int {
        $this->validateLocation($directoryName, $folderName);
        $this->validateFileName($fileName);
        if ($this->legacyLocalStorage->hasFolderForUser($directoryName, $folderName)) {
            foreach ($this->legacyLocalStorage->listContents($directoryName, $folderName) as $entry) {
                if ($entry['name'] === $fileName) {
                    throw new RuntimeException('An item with that name already exists.');
                }
            }
        }
        if (!$this->trustServerFile && !is_uploaded_file($temporaryPath)) {
            throw new RuntimeException('The uploaded file could not be verified.');
        }
        $contents = file_get_contents($temporaryPath);
        if ($contents === false) {
            throw new RuntimeException('Unable to read the uploaded file.');
        }

        try {
            $this->pdo->prepare(
                'INSERT INTO storage_blobs
                 (storage_key, folder_name, file_name, contents, created_at, updated_at)
                 VALUES (:storage_key, :folder_name, :file_name, :contents, :created_at, :updated_at)'
            )->execute([
                'storage_key' => $directoryName,
                'folder_name' => $folderName,
                'file_name' => $fileName,
                'contents' => $contents,
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (PDOException $exception) {
            if ($this->isUniqueViolation($exception)) {
                throw new RuntimeException('An item with that name already exists.', 0, $exception);
            }
            throw $exception;
        }

        return strlen($contents);
    }

    public function writeFileForUser(string $directoryName, string $folderName, string $fileName, string $contents): int
    {
        $this->validateLocation($directoryName, $folderName);
        $this->validateFileName($fileName);
        $folder = $this->pdo->prepare(
            'SELECT 1 FROM storage_drives d
             JOIN storage_drive_folders f ON f.drive_id = d.id
             WHERE d.storage_key = :storage_key AND f.folder_name = :folder_name'
        );
        $folder->execute(['storage_key' => $directoryName, 'folder_name' => $folderName]);
        if ($folder->fetchColumn() === false) {
            throw new RuntimeException('The calendar storage folder is not available.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'DELETE FROM storage_blobs
                 WHERE storage_key = :storage_key AND folder_name = :folder_name AND file_name = :file_name'
            )->execute([
                'storage_key' => $directoryName,
                'folder_name' => $folderName,
                'file_name' => $fileName,
            ]);
            $this->pdo->prepare(
                'INSERT INTO storage_blobs
                 (storage_key, folder_name, file_name, contents, created_at, updated_at)
                 VALUES (:storage_key, :folder_name, :file_name, :contents, :created_at, :updated_at)'
            )->execute([
                'storage_key' => $directoryName,
                'folder_name' => $folderName,
                'file_name' => $fileName,
                'contents' => $contents,
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return strlen($contents);
    }

    public function fileSizeForUser(string $directoryName, string $folderName, string $fileName): int
    {
        $this->validateLocation($directoryName, $folderName);
        $this->validateFileName($fileName);
        $statement = $this->pdo->prepare(
            'SELECT LENGTH(contents) FROM storage_blobs
             WHERE storage_key = :storage_key AND folder_name = :folder_name AND file_name = :file_name'
        );
        $statement->execute([
            'storage_key' => $directoryName,
            'folder_name' => $folderName,
            'file_name' => $fileName,
        ]);
        $size = $statement->fetchColumn();
        if ($size === false) {
            if ($this->legacyLocalStorage->hasFolderForUser($directoryName, $folderName)) {
                return $this->legacyLocalStorage->fileSizeForUser($directoryName, $folderName, $fileName);
            }
            throw new StorageItemNotFound('File not found.');
        }

        return (int) $size;
    }

    public function streamFileForUser(string $directoryName, string $folderName, string $fileName, $destination): void
    {
        $this->validateLocation($directoryName, $folderName);
        $this->validateFileName($fileName);
        $statement = $this->pdo->prepare(
            'SELECT contents FROM storage_blobs
             WHERE storage_key = :storage_key AND folder_name = :folder_name AND file_name = :file_name'
        );
        $statement->execute([
            'storage_key' => $directoryName,
            'folder_name' => $folderName,
            'file_name' => $fileName,
        ]);
        $contents = $statement->fetchColumn();
        if (!is_string($contents)) {
            if ($this->legacyLocalStorage->hasFolderForUser($directoryName, $folderName)) {
                $this->legacyLocalStorage->streamFileForUser($directoryName, $folderName, $fileName, $destination);
                return;
            }
            throw new StorageItemNotFound('File not found.');
        }
        if (fwrite($destination, $contents) !== strlen($contents)) {
            throw new RuntimeException('Unable to stream the storage file.');
        }
    }

    public function deleteFileForUser(string $directoryName, string $folderName, string $fileName): int
    {
        $size = $this->fileSizeForUser($directoryName, $folderName, $fileName);
        $existsInDatabase = $this->hasDatabaseFile($directoryName, $folderName, $fileName);
        if (!$existsInDatabase) {
            return $this->legacyLocalStorage->deleteFileForUser($directoryName, $folderName, $fileName);
        }
        $statement = $this->pdo->prepare(
            'DELETE FROM storage_blobs
             WHERE storage_key = :storage_key AND folder_name = :folder_name AND file_name = :file_name'
        );
        $statement->execute([
            'storage_key' => $directoryName,
            'folder_name' => $folderName,
            'file_name' => $fileName,
        ]);
        if ($statement->rowCount() === 0) {
            throw new StorageItemNotFound('File not found.');
        }

        return $size;
    }

    public function readiness(PDO $pdo): array
    {
        try {
            $pdo->query('SELECT 1 FROM storage_drives LIMIT 1');
            $pdo->query('SELECT 1 FROM storage_blobs LIMIT 1');

            return ['ready' => true, 'detail' => 'Database-backed file storage is available.', 'fix' => ''];
        } catch (PDOException) {
            return [
                'ready' => false,
                'detail' => 'Database-backed storage tables are not available.',
                'fix' => 'Run the application database migrations before selecting APP_STORAGE_DRIVER=database.',
            ];
        }
    }

    private function validateLocation(string $directoryName, string $folderName): void
    {
        $this->validateDirectoryName($directoryName);
        if (!preg_match('/\A[A-Za-z0-9 _-]{1,64}\z/', $folderName) || $folderName === '.' || $folderName === '..') {
            throw new RuntimeException('That folder name is not allowed.');
        }
    }

    private function validateDirectoryName(string $directoryName): void
    {
        if (!preg_match('/\AUCSD-(?:[A-Za-z0-9]{9}|[A-Za-z0-9]{12})-(?!000)[0-9]{3}\z/', $directoryName)) {
            throw new RuntimeException('Invalid private storage location.');
        }
    }

    private function validateFileName(string $fileName): void
    {
        if ($fileName === '' || $fileName === '.' || $fileName === '..'
            || strlen($fileName) > 255 || preg_match('/[\/\\\\\x00-\x1F\x7F]/', $fileName)) {
            throw new RuntimeException('That file name is not allowed.');
        }
    }

    private function hasDatabaseFile(string $directoryName, string $folderName, string $fileName): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM storage_blobs
             WHERE storage_key = :storage_key AND folder_name = :folder_name AND file_name = :file_name'
        );
        $statement->execute([
            'storage_key' => $directoryName,
            'folder_name' => $folderName,
            'file_name' => $fileName,
        ]);

        return $statement->fetchColumn() !== false;
    }

}
