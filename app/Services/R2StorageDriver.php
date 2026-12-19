<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use PDO;
use RuntimeException;
use SimpleXMLElement;

/**
 * Stores user files in a private Cloudflare R2 bucket through R2's S3-compatible API.
 *
 * Every user gets their own folder, with one sub-folder per storage drive:
 *   [R2_ROOT/]USD-<user id>/USD-<user id>-001/<Folder>/<file name>
 *   [R2_ROOT/]USD-<user id>/USD-<user id>-002/...
 * The app's storage key UCSD-<user id>-00N maps to that drive folder.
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

    private const REGION = 'auto';
    private const SERVICE = 's3';

    private readonly ?string $endpoint;
    private readonly ?string $accessKeyId;
    private readonly ?string $secretAccessKey;
    private readonly ?string $bucket;
    /** @var list<string>|null */
    private readonly ?array $rootSegments;

    public function __construct()
    {
        $accountId = trim((string) Env::get('R2_ACCOUNT_ID', ''));
        $endpoint = trim((string) Env::get('R2_ENDPOINT', ''));
        if ($endpoint === '' && preg_match('/\A[a-f0-9]{32}\z/i', $accountId) === 1) {
            $endpoint = 'https://' . strtolower($accountId) . '.r2.cloudflarestorage.com';
        }
        $parsed = $endpoint !== '' ? parse_url($endpoint) : false;
        $allowInsecure = Env::get('R2_ALLOW_INSECURE_ENDPOINT', '') === 'true';
        if (!is_array($parsed)
            || !in_array($parsed['scheme'] ?? '', $allowInsecure ? ['https', 'http'] : ['https'], true)
            || !isset($parsed['host'])
            || isset($parsed['user'])
            || isset($parsed['pass'])
            || isset($parsed['query'])
            || isset($parsed['fragment'])
            || trim((string) ($parsed['path'] ?? ''), '/') !== '') {
            $endpoint = null;
        }

        $accessKeyId = Env::get('R2_ACCESS_KEY_ID');
        $secret = Env::get('R2_SECRET_ACCESS_KEY');
        $bucket = trim((string) Env::get('R2_BUCKET', ''));

        $this->endpoint = is_string($endpoint) ? rtrim($endpoint, '/') : null;
        $this->accessKeyId = is_string($accessKeyId) && $accessKeyId !== '' ? $accessKeyId : null;
        $this->secretAccessKey = is_string($secret) && $secret !== '' ? $secret : null;
        $this->bucket = preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', $bucket) === 1 ? $bucket : null;
        $this->rootSegments = $this->parseRoot(Env::get('R2_ROOT', ''));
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

        $size = filesize($path);
        $source = fopen($path, 'rb');
        if ($size === false || $source === false) {
            if (is_resource($source)) {
                fclose($source);
            }
            throw new RuntimeException('Unable to read the uploaded file.');
        }

        try {
            $this->request('PUT', $key, input: $source, inputSize: $size);
        } finally {
            fclose($source);
        }

        return $size;
    }

    public function writeFileForUser(string $directoryName, string $folderName, string $fileName, string $contents): int
    {
        $this->validateLocation($directoryName, $folderName, $fileName);
        $this->assertFolder($this->prefix([$directoryName, $folderName]));
        $this->request('PUT', $this->key([$directoryName, $folderName, $fileName]), body: $contents);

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
        $this->request('GET', $this->key([$directoryName, $folderName, $fileName]), output: $destination);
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
                'fix' => 'Set APP_STORAGE_DRIVER=r2 and configure R2_ACCOUNT_ID, R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY, and R2_BUCKET. Use a private bucket and an R2 API token with Object Read & Write access to that bucket only.',
            ];
        }

        try {
            $probeKey = $this->key(['.onsloai-check-' . bin2hex(random_bytes(6))]);
            $this->request('PUT', $probeKey, body: 'ok');
            $this->deleteObject($probeKey);

            $accounts = $pdo->query('SELECT storage_key FROM storage_drives')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($accounts as $account) {
                $storageKey = (string) $account['storage_key'];
                $this->validateDirectoryName($storageKey);
                $folders = array_column(
                    array_filter(
                        $this->listEntries($this->prefix([$storageKey])),
                        static fn (array $entry): bool => $entry['type'] === 'folder'
                    ),
                    'name'
                );
                foreach (StorageProvisioner::DEFAULT_FOLDERS as $folder) {
                    if (!in_array($folder, $folders, true)) {
                        throw new RuntimeException(
                            'Storage drive ' . $storageKey . ' is missing from R2. Run php bin/console storage:copy-to-r2.'
                        );
                    }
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
            'detail' => 'The private Cloudflare R2 bucket is writable and every storage drive has its own area.',
            'fix' => 'No action required.',
        ];
    }

    /** @return list<array{name: string, type: string, size: int, modified_at: int}> */
    private function listEntries(string $prefix): array
    {
        $entries = [];
        $token = null;
        do {
            $query = ['list-type' => '2', 'prefix' => $prefix, 'delimiter' => '/', 'max-keys' => '1000'];
            if ($token !== null) {
                $query['continuation-token'] = $token;
            }
            $xml = $this->listXml($query);
            foreach ($xml->Contents as $object) {
                $key = (string) $object->Key;
                if ($key === $prefix) {
                    continue;
                }
                $modified = strtotime((string) $object->LastModified);
                $entries[] = [
                    'name' => substr($key, strlen($prefix)),
                    'type' => 'file',
                    'size' => max(0, (int) $object->Size),
                    'modified_at' => $modified === false ? 0 : $modified,
                ];
            }
            foreach ($xml->CommonPrefixes as $common) {
                $entries[] = [
                    'name' => rtrim(substr((string) $common->Prefix, strlen($prefix)), '/'),
                    'type' => 'folder',
                    'size' => 0,
                    'modified_at' => 0,
                ];
            }
            $token = (string) $xml->IsTruncated === 'true' ? (string) $xml->NextContinuationToken : null;
        } while ($token !== null && $token !== '');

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
            $query = ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => (string) min(1000, $limit ?? 1000)];
            if ($token !== null) {
                $query['continuation-token'] = $token;
            }
            $xml = $this->listXml($query);
            foreach ($xml->Contents as $object) {
                $keys[] = (string) $object->Key;
                if ($limit !== null && count($keys) >= $limit) {
                    return $keys;
                }
            }
            $token = (string) $xml->IsTruncated === 'true' ? (string) $xml->NextContinuationToken : null;
        } while ($token !== null && $token !== '');

        return $keys;
    }

    private function listXml(array $query): SimpleXMLElement
    {
        $response = $this->request('GET', '', query: $query);
        $xml = simplexml_load_string($response['body'], SimpleXMLElement::class, LIBXML_NONET);
        if (!$xml instanceof SimpleXMLElement) {
            throw new RuntimeException('Cloudflare R2 returned an invalid listing.');
        }

        return $xml;
    }

    private function assertFolder(string $folderPrefix): void
    {
        if ($this->objectSize($folderPrefix) === null && $this->listKeys($folderPrefix, 1) === []) {
            throw new RuntimeException('The requested private storage folder is unavailable.');
        }
    }

    private function objectSize(string $key): ?int
    {
        $response = $this->request('HEAD', $key, allowMissing: true);
        if ($response['status'] === 404) {
            return null;
        }

        return $response['content_length'];
    }

    private function putMarker(string $prefix): void
    {
        $this->request('PUT', $prefix, body: '');
    }

    private function deleteObject(string $key): void
    {
        $this->request('DELETE', $key, allowMissing: true);
    }

    private function deletePrefix(string $prefix): void
    {
        foreach ($this->listKeys($prefix) as $key) {
            $this->deleteObject($key);
        }
    }

    /**
     * @param array<string, string> $query
     * @param resource|null $input
     * @param resource|null $output
     * @return array{status: int, body: string, content_length: int}
     */
    private function request(
        string $method,
        string $key,
        array $query = [],
        ?string $body = null,
        $input = null,
        ?int $inputSize = null,
        $output = null,
        bool $allowMissing = false
    ): array {
        $this->requireConfiguration();

        $path = '/' . $this->bucket . ($key === '' ? '' : '/' . implode('/', array_map('rawurlencode', explode('/', $key))));
        ksort($query, SORT_STRING);
        $queryString = implode('&', array_map(
            static fn (string $name, string $value): string => rawurlencode($name) . '=' . rawurlencode($value),
            array_keys($query),
            array_values($query)
        ));

        $host = (string) parse_url((string) $this->endpoint, PHP_URL_HOST);
        $port = parse_url((string) $this->endpoint, PHP_URL_PORT);
        $hostHeader = $host . ($port !== null ? ':' . $port : '');
        $payloadHash = is_resource($input) ? 'UNSIGNED-PAYLOAD' : hash('sha256', $body ?? '');
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $scope = $date . '/' . self::REGION . '/' . self::SERVICE . '/aws4_request';

        $canonicalRequest = implode("\n", [
            $method,
            $path,
            $queryString,
            'host:' . $hostHeader,
            'x-amz-content-sha256:' . $payloadHash,
            'x-amz-date:' . $amzDate,
            '',
            'host;x-amz-content-sha256;x-amz-date',
            $payloadHash,
        ]);
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);
        $signingKey = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', self::SERVICE, hash_hmac(
            'sha256',
            self::REGION,
            hash_hmac('sha256', $date, 'AWS4' . $this->secretAccessKey, true),
            true
        ), true), true);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        $headers = [
            'Authorization: AWS4-HMAC-SHA256 Credential=' . $this->accessKeyId . '/' . $scope
                . ', SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=' . $signature,
            'x-amz-content-sha256: ' . $payloadHash,
            'x-amz-date: ' . $amzDate,
            'Expect:',
        ];
        if ($method === 'PUT') {
            $headers[] = 'Content-Type: application/octet-stream';
        }

        $curl = curl_init($this->endpoint . $path . ($queryString !== '' ? '?' . $queryString : ''));
        if ($curl === false) {
            throw new RuntimeException('Unable to start the Cloudflare R2 request.');
        }

        $contentLength = 0;
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => !is_resource($output),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$contentLength): int {
                if (stripos($line, 'content-length:') === 0) {
                    $contentLength = (int) trim(substr($line, 15));
                }

                return strlen($line);
            },
        ];
        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
            $headers[] = 'Content-Length: ' . strlen($body);
            $options[CURLOPT_HTTPHEADER] = $headers;
        }
        if (is_resource($input)) {
            $options[CURLOPT_UPLOAD] = true;
            $options[CURLOPT_INFILE] = $input;
            $options[CURLOPT_INFILESIZE] = $inputSize ?? 0;
        }
        if (is_resource($output)) {
            $options[CURLOPT_FILE] = $output;
        }
        if (!curl_setopt_array($curl, $options)) {
            curl_close($curl);
            throw new RuntimeException('Unable to configure the Cloudflare R2 request.');
        }

        $result = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($result === false) {
            throw new RuntimeException('Cloudflare R2 connection failed: ' . $error);
        }
        $responseBody = is_string($result) ? $result : '';
        if ($allowMissing && $status === 404) {
            return ['status' => 404, 'body' => $responseBody, 'content_length' => 0];
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException(match ($status) {
                401, 403 => 'Cloudflare R2 rejected the API token. Check its access keys and bucket permissions.',
                404 => 'The Cloudflare R2 bucket or storage item was not found.',
                default => 'Cloudflare R2 returned HTTP ' . $status . '.',
            });
        }

        return ['status' => $status, 'body' => $responseBody, 'content_length' => $contentLength];
    }

    /** @param list<string> $segments */
    private function key(array $segments): string
    {
        $this->requireConfiguration();

        if ($segments !== [] && preg_match('/\AUCSD-([A-Za-z0-9]{9}|[A-Za-z0-9]{12})-(00[1-5])\z/', $segments[0], $match) === 1) {
            $userFolder = 'USD-' . $match[1];
            array_splice($segments, 0, 1, [$userFolder, $userFolder . '-' . $match[2]]);
        }

        return implode('/', [...$this->rootSegments, ...$segments]);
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
        if ($this->endpoint === null || $this->accessKeyId === null || $this->secretAccessKey === null
            || $this->bucket === null || $this->rootSegments === null) {
            return 'The Cloudflare R2 account ID, API keys, bucket name, or root path are missing or invalid.';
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
        if (!preg_match('/\AUCSD-(?:[A-Za-z0-9]{9}|[A-Za-z0-9]{12})-00[1-5]\z/', $directoryName)) {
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
