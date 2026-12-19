<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;

/**
 * A stable way for any app to point at a stored file: "file:<drive id>/<folder>/<file name>".
 * Apps keep the reference; resolve() checks, every time, that the member may still read the
 * file before handing back URLs to view or download it.
 */
final class FileReferenceService
{
    private const PREFIX = 'file:';

    public function __construct(private readonly PDO $pdo, private readonly StorageDriveService $drives)
    {
    }

    public static function make(int $driveId, string $folder, string $file): string
    {
        foreach ([$folder, $file] as $part) {
            if ($part === '' || str_contains($part, '/') || str_contains($part, '\\') || $part === '.' || $part === '..') {
                throw new InvalidArgumentException('Folder and file names cannot contain slashes.');
            }
        }

        return self::PREFIX . $driveId . '/' . rawurlencode($folder) . '/' . rawurlencode($file);
    }

    /** @return array{drive_id: int, folder: string, file: string} */
    public static function parse(string $reference): array
    {
        if (!str_starts_with($reference, self::PREFIX)) {
            throw new InvalidArgumentException('Not a file reference.');
        }
        $parts = explode('/', substr($reference, strlen(self::PREFIX)));
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || (int) $parts[0] < 1) {
            throw new InvalidArgumentException('Not a file reference.');
        }
        $folder = rawurldecode($parts[1]);
        $file = rawurldecode($parts[2]);
        self::make((int) $parts[0], $folder, $file); // Validates the names.

        return ['drive_id' => (int) $parts[0], 'folder' => $folder, 'file' => $file];
    }

    /**
     * Checks the member can read the file and returns where to open it.
     *
     * @return array{drive_id: int, folder: string, file: string, view_url: string, download_url: string, can_download: bool}
     * @throws InvalidArgumentException when the file is not available to this member
     */
    public function resolve(int $userId, string $reference): array
    {
        $ref = self::parse($reference);
        $drive = $this->drives->driveForUser($userId, $ref['drive_id']); // Throws if no drive access.
        $access = new StorageFolderAccess($this->pdo);
        if (!$access->can($drive, $userId, $ref['folder'], 'read')) {
            throw new InvalidArgumentException('That file is not available to your account.');
        }
        $query = http_build_query(['drive_id' => $ref['drive_id'], 'folder' => $ref['folder'], 'file' => $ref['file']]);

        return $ref + [
            'view_url' => '/storage/view?' . $query,
            'download_url' => '/storage/download?' . $query,
            'can_download' => $access->can($drive, $userId, $ref['folder'], 'download'),
        ];
    }
}
