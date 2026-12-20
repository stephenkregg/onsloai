<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use PDO;
use RuntimeException;

/**
 * Stores user files in a private Cloudflare R2 bucket through R2's S3-compatible API.
 *
 * Every host gets their own folder, with one sub-folder per storage drive:
 *   [R2_ROOT/]<R2_ENV>/drives/USD-<host id>/USD-<host id>-001/<Folder>/<file name>
 * R2_ENV is "staging" or "production"; each site can only change its own area.
 * Without R2_ENV the older layout (no environment folder) is used.
 * The app's storage key UCSD-<host id>-NNN maps to that drive folder (NNN = 001-999).
 * Folders are zero-byte marker objects whose keys end in "/".
 */
final class R2StorageDriver implements StorageDriver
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

    private readonly R2Client $client;
    /** @var list<string>|null */
    private readonly ?array $rootSegments;
    private readonly ?string $environment;

    public function __construct(?R2Client $client = null)
    {
        $this->rootSegments = $this->parseRoot(Env::get('R2_ROOT', ''));
        $environment = strtolower(trim((string) Env::get('R2_ENV', '')));
        $this->environment = in_array($environment, ['staging', 'production'], true) ? $environment : ($environment === '' ? '' : null);
        $bucket = trim((string) Env::get('R2_STORAGE_BUCKET', ''));
        if ($bucket === '') {
            $bucket = (string) Env::get('R2_BUCKET', '');
        }
        $this->client = $client ?? R2Client::fromEnv($bucket, [$this->basePrefix()]);
    }

    /** Where this site's drives live in the bucket, e.g. "staging/drives/". */
    public function basePrefix(): string
    {
        $segments = $this->rootSegments ?? [];
        if (($this->environment ?? '') !== '') {
            array_push($segments, $this->environment, 'drives');
        }

        return $segments === [] ? '' : implode('/', $segments) . '/';
    }

    public function environment(): string
    {
        return (string) $this->environment;
    }

    public function client(): R2Client
    {
        return $this->client;
    }

    /** Object key of a drive folder, e.g. "staging/drives/USD-x/USD-x-001/". */
    public function driveKey(string $directoryName): string
    {
        $this->validateDirectoryName($directoryName);

        return $this->prefix([$directoryName]);
    }

    /** A five-minute private download link straight from R2. */
    public function downloadUrl(string $directoryName, string $folderName, string $fileName, int $seconds = 300): string
    {
        $this->validateLocation($directoryName, $folderName, $fileName);

        return $this->client->presignedGetUrl($this->key([$directoryName, $folderName, $fileName]), $seconds, $fileName);
    }

    public function createForUser(string $publicUserId): string
    {
        return $this->createForDrive($publicUserId, 1);
    }

    public function createForDrive(string $publicUserId, int $driveNumber): string
    {
        if (!preg_match('/\A[A-Za-z0-9]{12}\z/', $publicUserId) || $driveNumber < 1 || $driveNumber > 999) {
            throw new RuntimeException('Invalid public user ID for storage provisioning.');
        }

        $directoryName = 'UCSD-' . $publicUserId . '-' . str_pad((string) $driveNumber, 3, '0', STR_PAD_LEFT);
        $userPrefix = $this->prefix([$directoryName]);
        if ($this->listKeys($userPrefix, 1) !== []) {
            throw new RuntimeException('The private user storage directory already exists.');
        }

        try {
            $this->putMarker($userPrefix);
            foreach (StorageProvisioner::DEFAULT_FOLDERS as $folder) {
                $this->putMarker($this->prefix([$directoryName, $folder]));
            }
        } catch (\Throwable $exception) {
            $this->deletePrefix($userPrefix);
            throw $exception;
        }

        return $directoryName;
    }

    /**
     * Creates the drive's markers when they are missing, without failing if some already exist.
     * Used when copying existing drives into R2.
     */
    public function ensureDrive(string $directoryName, array $folders): void
    {
        $this->validateDirectoryName($directoryName);
        $this->putMarker($this->prefix([$directoryName]));
        foreach (array_unique([...StorageProvisioner::DEFAULT_FOLDERS, ...$folders]) as $folder) {
            $this->validateFolderName($folder);
            $this->putMarker($this->prefix([$directoryName, $folder]));
        }
    }

    public function removeForUser(string $directoryName): void
    {
        $this->validateDirectoryName($directoryName);
        $this->deletePrefix($this->prefix([$directoryName]));
    }

    public function listContents(string $directoryName, string $folderName): array
    {
        $this->validateDirectoryName($directoryName);
        $this->validateFolderName($folderName);
        $folderPrefix = $this->prefix([$directoryName, $folderName]);
        $this->assertFolder($folderPrefix);

        return $this->listEntries($folderPrefix);
    }

    public function createFolderForUser(string $directoryName, string $folderName): void
    {
        $this->validateDirectoryName($directoryName);
        $this->validateFolderName($folderName);
        $this->assertFolder($this->prefix([$directoryName]));
        $folderPrefix = $this->prefix([$directoryName, $folderName]);
        if ($this->listKeys($folderPrefix, 1) !== [] || $this->objectSize($this->key([$directoryName, $folderName])) !== null) {
            throw new RuntimeException('A folder with that name already exists.');
        }
        $this->putMarker($folderPrefix);
    }

    public function removeEmptyFolderForUser(string $directoryName, string $folderName): void
    {
        if ($this->listContents($directoryName, $folderName) !== []) {
            throw new RuntimeException('Only empty folders can be deleted.');
        }

        $this->deleteObject($this->prefix([$directoryName, $folderName]));
    }

    public function storeUploadedFile(
        string $directoryName,
        string $folderName,
        string $temporaryPath,
        string $fileName
    ): int {
        $this->validateLocation($directoryName, $folderName, $fileName);
        if (!$this->trustServerFile && !is_uploaded_file($temporaryPath)) {
            throw new RuntimeException('The uploaded file could not be verified.');
        }

        return $this->putLocalFile($directoryName, $folderName, $fileName, $temporaryPath, false);
    }

    /**
     * Copies a file that is already on this server into R2 (used by the storage:copy-to-r2 command).
     */
    public function putLocalFile(
        string $directoryName,
        string $folderName,
        string $fileName,
        string $path,
        bool $overwrite
    ): int {
        $this->validateLocation($directoryName, $folderName, $fileName);
        $this->assertFolder($this->prefix([$directoryName, $folderName]));
        $key = $this->key([$directoryName, $folderName, $fileName]);
        if (!$overwrite && ($this->objectSize($key) !== null || $this->listKeys($key . '/', 1) !== [])) {
            throw new RuntimeException('An item with that name already exists.');
        }

        $size = $this->client->putFile($key, $path);

        return $size;
    }

    public function writeFileForUser(string $directoryName, string $folderName, string $fileName, string $contents): int
    {
        $this->validateLocation($directoryName, $folderName, $fileName);
        $this->assertFolder($this->prefix([$directoryName, $folderName]));
        $this->client->putString($this->key([$directoryName, $folderName, $fileName]), $contents);

        return strlen($contents);
    }

    public function fileSizeForUser(string $directoryName, string $folderName, string $fileName): int
    {
        $this->validateLocation($directoryName, $folderName, $fileName);
        $size = $this->objectSize($this->key([$directoryName, $folderName, $fileName]));
        if ($size === null) {
            throw new StorageItemNotFound('The requested storage file is unavailable.');
        }

        return $size;
    }

    public function streamFileForUser(
        string $directoryName,
        string $folderName,
        string $fileName,
        $destination
    ): void {
        $this->fileSizeForUser($directoryName, $folderName, $fileName);
        $this->client->getToStream($this->key([$directoryName, $folderName, $fileName]), $destination);
    }

    public function deleteFileForUser(string $directoryName, string $folderName, string $fileName): int
    {
        $size = $this->fileSizeForUser($directoryName, $folderName, $fileName);
        $this->deleteObject($this->key([$directoryName, $folderName, $fileName]));

        return $size;
    }

    public function readiness(PDO $pdo): array
    {
        $configurationError = $this->configurationError();
        if ($configurationError !== null) {
            return [
                'ready' => false,
                'detail' => $configurationError,
                'fix' => 'Set APP_STORAGE_DRIVER=r2 and configure R2_ACCOUNT_ID, R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY, R2_STORAGE_BUCKET, R2_APPS_BUCKET and R2_ENV (staging or production). Use a private bucket and an R2 API token with Object Read & Write access to that bucket only.',
            ];
        }

        try {
            if ($this->environment === null) {
                throw new RuntimeException('R2_ENV must be staging or production.');
            }
            $probeKey = $this->key(['.onsloai-check-' . bin2hex(random_bytes(6))]);
            $this->client->putString($probeKey, 'ok');
            $this->client->delete($probeKey);

            $accounts = $pdo->query('SELECT storage_key FROM storage_drives')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($accounts as $account) {
                $storageKey = (string) $account['storage_key'];
                $this->validateDirectoryName($storageKey);
                if ($this->listKeys($this->prefix([$storageKey]), 1) === []) {
                    throw new RuntimeException(
                        'Storage drive ' . $storageKey . ' is missing from R2. In Admin → Storage, press Start fresh (empty drives).'
                    );
                }
            }
        } catch (RuntimeException $exception) {
            return [
                'ready' => false,
                'detail' => $exception->getMessage(),
                'fix' => 'Check that the R2 bucket exists, the API token can read, write, and delete objects in it, and that existing drives were copied with php bin/console storage:copy-to-r2.',
            ];
        }

        return [
            'ready' => true,
            'detail' => 'The private Cloudflare R2 bucket ' . $this->client->bucket() . ' is writable in ' . ($this->basePrefix() !== '' ? $this->basePrefix() : 'its top level') . ' and every storage drive has its own area.',
            'fix' => 'No action required.',
        ];
    }

    /** @return list<array{name: string, type: string, size: int, modified_at: int}> */
    private function listEntries(string $prefix): array
    {
        $entries = [];
        $token = null;
        do {
            $page = $this->client->listPage($prefix, '/', $token);
            foreach ($page['objects'] as $object) {
                if ($object['key'] === $prefix) {
                    continue;
                }
                $entries[] = [
                    'name' => substr($object['key'], strlen($prefix)),
                    'type' => 'file',
                    'size' => $object['size'],
                    'modified_at' => $object['modified_at'],
                ];
            }
            foreach ($page['prefixes'] as $common) {
                $entries[] = [
                    'name' => rtrim(substr($common, strlen($prefix)), '/'),
                    'type' => 'folder',
                    'size' => 0,
                    'modified_at' => 0,
                ];
            }
            $token = $page['next'];
        } while ($token !== null);

        usort($entries, static fn (array $a, array $b): int => [$a['type'] !== 'folder', strtolower($a['name'])]
            <=> [$b['type'] !== 'folder', strtolower($b['name'])]);

        return $entries;
    }

    /** @return list<string> */
    private function listKeys(string $prefix, ?int $limit = null): array
    {
        $keys = [];
        $token = null;
        do {
            $page = $this->client->listPage($prefix, null, $token, min(1000, $limit ?? 1000));
            foreach ($page['objects'] as $object) {
                $keys[] = $object['key'];
                if ($limit !== null && count($keys) >= $limit) {
                    return $keys;
                }
            }
            $token = $page['next'];
        } while ($token !== null);

        return $keys;
    }

    private function assertFolder(string $folderPrefix): void
    {
        if ($this->objectSize($folderPrefix) === null && $this->listKeys($folderPrefix, 1) === []) {
            throw new RuntimeException('The requested private storage folder is unavailable.');
        }
    }

    private function objectSize(string $key): ?int
    {
        return $this->client->head($key)['size'] ?? null;
    }

    private function putMarker(string $prefix): void
    {
        $this->client->putString($prefix, '');
    }

    private function deleteObject(string $key): void
    {
        $this->client->delete($key);
    }

    private function deletePrefix(string $prefix): void
    {
        foreach ($this->listKeys($prefix) as $key) {
            $this->deleteObject($key);
        }
    }

    /** @param list<string> $segments */
    private function key(array $segments): string
    {
        $this->requireConfiguration();

        if ($segments !== [] && preg_match('/\AUCSD-([A-Za-z0-9]{9}|[A-Za-z0-9]{12})-((?!000)[0-9]{3})\z/', $segments[0], $match) === 1) {
            $userFolder = 'USD-' . $match[1];
            array_splice($segments, 0, 1, [$userFolder, $userFolder . '-' . $match[2]]);
        }

        return $this->basePrefix() . implode('/', $segments);
    }

    /** @param list<string> $segments */
    private function prefix(array $segments): string
    {
        return $this->key($segments) . '/';
    }

    /** @return list<string>|null */
    private function parseRoot(?string $root): ?array
    {
        if (!is_string($root) || trim($root, '/') === '') {
            return [];
        }
        $segments = explode('/', trim($root, '/'));
        foreach ($segments as $segment) {
            if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\z/', $segment) || $segment === '..') {
                return null;
            }
        }

        return $segments;
    }

    private function configurationError(): ?string
    {
        if (!$this->client->configured() || $this->rootSegments === null) {
            return 'The Cloudflare R2 account ID, API keys, bucket name, or root path are missing or invalid.';
        }
        if ($this->environment === null) {
            return 'R2_ENV must be staging or production.';
        }

        return null;
    }

    private function requireConfiguration(): void
    {
        if ($this->configurationError() !== null) {
            throw new RuntimeException('Configure the Cloudflare R2 account ID, API keys, and bucket name.');
        }
    }

    private function validateLocation(string $directoryName, string $folderName, string $fileName): void
    {
        $this->validateDirectoryName($directoryName);
        $this->validateFolderName($folderName);
        $this->validateFileName($fileName);
    }

    private function validateDirectoryName(string $directoryName): void
    {
        if (!preg_match('/\AUCSD-(?:[A-Za-z0-9]{9}|[A-Za-z0-9]{12})-(?!000)[0-9]{3}\z/', $directoryName)) {
            throw new RuntimeException('Invalid private storage location.');
        }
    }

    private function validateFolderName(string $folderName): void
    {
        if (!preg_match('/\A[A-Za-z0-9 _-]{1,64}\z/', $folderName)) {
            throw new RuntimeException('Folder names may contain letters, numbers, spaces, hyphens, and underscores only.');
        }
    }

    private function validateFileName(string $fileName): void
    {
        if ($fileName === '' || strlen($fileName) > 255 || $fileName === '.' || $fileName === '..'
            || str_contains($fileName, '/') || str_contains($fileName, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $fileName)) {
            throw new RuntimeException('That file name is not allowed.');
        }
    }
}
