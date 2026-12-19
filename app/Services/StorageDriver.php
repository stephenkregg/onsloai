<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

interface StorageDriver
{
    public function createForUser(string $publicUserId): string;

    public function createForDrive(string $publicUserId, int $driveNumber): string;

    public function removeForUser(string $directoryName): void;

    /** @return list<array{name: string, type: string, size: int, modified_at: int}> */
    public function listContents(string $directoryName, string $folderName): array;

    public function createFolderForUser(string $directoryName, string $folderName): void;

    public function removeEmptyFolderForUser(string $directoryName, string $folderName): void;

    public function storeUploadedFile(
        string $directoryName,
        string $folderName,
        string $temporaryPath,
        string $fileName
    ): int;

    /**
     * Store a server-side temporary file (made by the app itself, e.g. when copying or moving
     * a folder). Same checks as storeUploadedFile except the "came from a browser upload" check.
     */
    public function storeServerFile(string $directoryName, string $folderName, string $temporaryPath, string $fileName): int;

    public function writeFileForUser(string $directoryName, string $folderName, string $fileName, string $contents): int;

    public function fileSizeForUser(string $directoryName, string $folderName, string $fileName): int;

    /** @param resource $destination */
    public function streamFileForUser(
        string $directoryName,
        string $folderName,
        string $fileName,
        $destination
    ): void;

    public function deleteFileForUser(string $directoryName, string $folderName, string $fileName): int;

    /** @return array{ready: bool, detail: string, fix: string} */
    public function readiness(PDO $pdo): array;
}
