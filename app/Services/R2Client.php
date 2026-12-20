<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use RuntimeException;
use SimpleXMLElement;

/**
 * A small S3 client for one private Cloudflare R2 bucket (SigV4 signed, credentials stay on the server).
 *
 * Writes are fenced: the client refuses to put, copy into or delete any key outside its
 * write prefixes, so a staging client can never change production objects.
 */
final class R2Client
{
    private const REGION = 'auto';
    private const SERVICE = 's3';
    /** Files larger than this are uploaded in parts. */
    public const MULTIPART_THRESHOLD = 32 * 1024 * 1024;
    public const PART_SIZE = 16 * 1024 * 1024;

    /** @param list<string> $writePrefixes keys that may be written; [] = read only */
    public function __construct(
        private readonly ?string $endpoint,
        private readonly ?string $accessKeyId,
        private readonly ?string $secretAccessKey,
        private readonly ?string $bucket,
        private readonly array $writePrefixes
    ) {
    }

    /** Builds a client from the shared R2_* settings for the named bucket. */
    public static function fromEnv(?string $bucket, array $writePrefixes): self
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
        $bucket = trim((string) $bucket);

        return new self(
            is_string($endpoint) ? rtrim($endpoint, '/') : null,
            is_string($accessKeyId) && $accessKeyId !== '' ? $accessKeyId : null,
            is_string($secret) && $secret !== '' ? $secret : null,
            self::validBucket($bucket) ? $bucket : null,
            $writePrefixes
        );
    }

    public static function validBucket(string $bucket): bool
    {
        return preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', $bucket) === 1;
    }

    public function configured(): bool
    {
        return $this->endpoint !== null && $this->accessKeyId !== null
            && $this->secretAccessKey !== null && $this->bucket !== null;
    }

    public function bucket(): ?string
    {
        return $this->bucket;
    }

    /** Same account and keys, another bucket (used to read the old bucket while moving files). */
    public function forBucket(string $bucket, array $writePrefixes): self
    {
        return new self($this->endpoint, $this->accessKeyId, $this->secretAccessKey, self::validBucket($bucket) ? $bucket : null, $writePrefixes);
    }

    public function canWrite(string $key): bool
    {
        foreach ($this->writePrefixes as $prefix) {
            if ($prefix === '' || str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function assertWritable(string $key): void
    {
        if (!$this->canWrite($key)) {
            throw new RuntimeException('Refused to change an object outside this site\'s storage area.');
        }
    }

    // ---- objects -------------------------------------------------------------------------

    public function putString(string $key, string $contents, bool $onlyIfNew = false): void
    {
        $this->assertWritable($key);
        $this->request('PUT', $key, body: $contents, headers: $onlyIfNew ? ['If-None-Match: *'] : []);
    }

    /** Uploads a local file, in parts when it is large. Returns the stored size. */
    public function putFile(string $key, string $path, bool $onlyIfNew = false): int
    {
        $this->assertWritable($key);
        clearstatcache(true, $path);
        $size = filesize($path);
        if ($size === false) {
            throw new RuntimeException('Unable to read the file to upload.');
        }
        if ($size > self::MULTIPART_THRESHOLD) {
            $this->multipartUpload($key, $path, $size);
        } else {
            $source = fopen($path, 'rb');
            if ($source === false) {
                throw new RuntimeException('Unable to read the file to upload.');
            }
            try {
                $this->request('PUT', $key, input: $source, inputSize: $size, headers: $onlyIfNew ? ['If-None-Match: *'] : []);
            } finally {
                fclose($source);
            }
        }
        $stored = $this->head($key);
        if ($stored === null || $stored['size'] !== $size) {
            throw new RuntimeException('The stored file could not be verified.');
        }

        return $size;
    }

    /** @return array{size: int, etag: string}|null */
    public function head(string $key): ?array
    {
        $response = $this->request('HEAD', $key, allowMissing: true);
        if ($response['status'] === 404) {
            return null;
        }

        return ['size' => $response['content_length'], 'etag' => $response['etag']];
    }

    /** @param resource $destination */
    public function getToStream(string $key, $destination): void
    {
        $this->request('GET', $key, output: $destination);
    }

    public function getString(string $key): ?string
    {
        $response = $this->request('GET', $key, allowMissing: true);

        return $response['status'] === 404 ? null : $response['body'];
    }

    public function delete(string $key): void
    {
        $this->assertWritable($key);
        $this->request('DELETE', $key, allowMissing: true);
    }

    /**
     * Server-side copy (no download), then checks the copy has the same size and checksum
     * as the original. Source may be another bucket in the same account.
     */
    public function copyVerified(string $sourceBucket, string $sourceKey, string $targetKey): array
    {
        $this->assertWritable($targetKey);
        $source = $this->forBucket($sourceBucket, [])->head($sourceKey);
        if ($source === null) {
            throw new RuntimeException('The original object is missing: ' . $sourceKey);
        }
        $copySource = '/' . $sourceBucket . '/' . implode('/', array_map('rawurlencode', explode('/', $sourceKey)));
        $this->request('PUT', $targetKey, headers: ['x-amz-copy-source: ' . $copySource]);
        $copy = $this->head($targetKey);
        if ($copy === null || $copy['size'] !== $source['size'] || ($source['etag'] !== '' && !str_contains($source['etag'], '-') && $copy['etag'] !== $source['etag'])) {
            throw new RuntimeException('The copy of ' . $sourceKey . ' did not match the original.');
        }

        return $copy;
    }

    /**
     * One page of a listing.
     * @return array{objects: list<array{key: string, size: int, etag: string, modified_at: int}>, prefixes: list<string>, next: ?string}
     */
    public function listPage(string $prefix, ?string $delimiter = null, ?string $token = null, int $max = 1000, ?string $startAfter = null): array
    {
        $query = ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => (string) max(1, min(1000, $max))];
        if ($delimiter !== null) {
            $query['delimiter'] = $delimiter;
        }
        if ($token !== null && $token !== '') {
            $query['continuation-token'] = $token;
        } elseif ($startAfter !== null && $startAfter !== '') {
            $query['start-after'] = $startAfter;
        }
        $response = $this->request('GET', '', query: $query);
        $xml = simplexml_load_string($response['body'], SimpleXMLElement::class, LIBXML_NONET);
        if (!$xml instanceof SimpleXMLElement) {
            throw new RuntimeException('Cloudflare R2 returned an invalid listing.');
        }
        $objects = [];
        foreach ($xml->Contents as $object) {
            $modified = strtotime((string) $object->LastModified);
            $objects[] = [
                'key' => (string) $object->Key,
                'size' => max(0, (int) $object->Size),
                'etag' => trim((string) $object->ETag, '"'),
                'modified_at' => $modified === false ? 0 : $modified,
            ];
        }
        $prefixes = [];
        foreach ($xml->CommonPrefixes as $common) {
            $prefixes[] = (string) $common->Prefix;
        }
        $next = (string) $xml->IsTruncated === 'true' ? (string) $xml->NextContinuationToken : null;

        return ['objects' => $objects, 'prefixes' => $prefixes, 'next' => $next !== '' ? $next : null];
    }

    /** Counts objects and bytes under a prefix. @return array{objects: int, bytes: int} */
    public function usage(string $prefix): array
    {
        $objects = 0;
        $bytes = 0;
        $token = null;
        do {
            $page = $this->listPage($prefix, null, $token);
            foreach ($page['objects'] as $object) {
                if (!str_ends_with($object['key'], '/')) {
                    $objects++;
                    $bytes += $object['size'];
                }
            }
            $token = $page['next'];
        } while ($token !== null);

        return ['objects' => $objects, 'bytes' => $bytes];
    }

    /**
     * A short-lived link that downloads one private object directly from R2.
     * The link carries a signature only; the secret key never leaves the server.
     */
    public function presignedGetUrl(string $key, int $seconds = 300, ?string $downloadName = null): string
    {
        $this->requireConfiguration();
        $seconds = max(1, min(3600, $seconds));
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $scope = $date . '/' . self::REGION . '/' . self::SERVICE . '/aws4_request';
        $host = $this->hostHeader();
        $path = $this->path($key);
        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $this->accessKeyId . '/' . $scope,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $seconds,
            'X-Amz-SignedHeaders' => 'host',
        ];
        if ($downloadName !== null) {
            $safe = str_replace(['"', "\r", "\n", '\\'], '', $downloadName);
            $query['response-content-disposition'] = 'attachment; filename="' . $safe . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName);
        }
        $queryString = $this->queryString($query);
        $canonical = implode("\n", ['GET', $path, $queryString, 'host:' . $host, '', 'host', 'UNSIGNED-PAYLOAD']);
        $signature = hash_hmac('sha256', implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]), $this->signingKey($date));

        return $this->endpoint . $path . '?' . $queryString . '&X-Amz-Signature=' . $signature;
    }

    // ---- multipart -----------------------------------------------------------------------

    private function multipartUpload(string $key, string $path, int $size): void
    {
        $created = $this->request('POST', $key, query: ['uploads' => ''], body: '');
        $xml = simplexml_load_string($created['body'], SimpleXMLElement::class, LIBXML_NONET);
        $uploadId = $xml instanceof SimpleXMLElement ? (string) $xml->UploadId : '';
        if ($uploadId === '') {
            throw new RuntimeException('Cloudflare R2 did not start the multipart upload.');
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            $this->request('DELETE', $key, query: ['uploadId' => $uploadId], allowMissing: true);
            throw new RuntimeException('Unable to read the file to upload.');
        }
        $parts = [];
        try {
            $number = 1;
            while (!feof($handle)) {
                $chunk = '';
                while (strlen($chunk) < self::PART_SIZE && !feof($handle)) {
                    $read = fread($handle, self::PART_SIZE - strlen($chunk));
                    if ($read === false) {
                        throw new RuntimeException('Unable to read the file to upload.');
                    }
                    $chunk .= $read;
                }
                if ($chunk === '' && $number > 1) {
                    break;
                }
                $part = $this->request('PUT', $key, query: ['partNumber' => (string) $number, 'uploadId' => $uploadId], body: $chunk);
                if ($part['etag'] === '') {
                    throw new RuntimeException('Cloudflare R2 did not confirm part ' . $number . '.');
                }
                $parts[] = '<Part><PartNumber>' . $number . '</PartNumber><ETag>"' . htmlspecialchars($part['etag'], ENT_XML1) . '"</ETag></Part>';
                $number++;
            }
            $this->request('POST', $key, query: ['uploadId' => $uploadId], body: '<CompleteMultipartUpload>' . implode('', $parts) . '</CompleteMultipartUpload>');
        } catch (\Throwable $exception) {
            try {
                $this->request('DELETE', $key, query: ['uploadId' => $uploadId], allowMissing: true);
            } catch (\Throwable) {
                // The unfinished upload expires on its own.
            }
            throw $exception;
        } finally {
            fclose($handle);
        }
        unset($size);
    }

    // ---- signing and transport -----------------------------------------------------------

    private function requireConfiguration(): void
    {
        if (!$this->configured()) {
            throw new RuntimeException('Configure the Cloudflare R2 account ID, API keys, and bucket name.');
        }
    }

    private function hostHeader(): string
    {
        $host = (string) parse_url((string) $this->endpoint, PHP_URL_HOST);
        $port = parse_url((string) $this->endpoint, PHP_URL_PORT);

        return $host . ($port !== null ? ':' . $port : '');
    }

    private function path(string $key): string
    {
        return '/' . $this->bucket . ($key === '' ? '' : '/' . implode('/', array_map('rawurlencode', explode('/', $key))));
    }

    /** @param array<string, string> $query */
    private function queryString(array $query): string
    {
        ksort($query, SORT_STRING);

        return implode('&', array_map(
            static fn (string $name, string $value): string => rawurlencode($name) . '=' . rawurlencode($value),
            array_keys($query),
            array_values($query)
        ));
    }

    private function signingKey(string $date): string
    {
        return hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', self::SERVICE, hash_hmac(
            'sha256',
            self::REGION,
            hash_hmac('sha256', $date, 'AWS4' . $this->secretAccessKey, true),
            true
        ), true), true);
    }

    /**
     * @param array<string, string> $query
     * @param resource|null $input
     * @param resource|null $output
     * @param list<string> $headers extra headers; x-amz-* ones are signed
     * @return array{status: int, body: string, content_length: int, etag: string}
     */
    public function request(
        string $method,
        string $key,
        array $query = [],
        ?string $body = null,
        $input = null,
        ?int $inputSize = null,
        $output = null,
        bool $allowMissing = false,
        array $headers = []
    ): array {
        $this->requireConfiguration();

        $path = $this->path($key);
        $queryString = $this->queryString($query);
        $hostHeader = $this->hostHeader();
        $payloadHash = is_resource($input) ? 'UNSIGNED-PAYLOAD' : hash('sha256', $body ?? '');
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $scope = $date . '/' . self::REGION . '/' . self::SERVICE . '/aws4_request';

        $signed = ['host' => $hostHeader, 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => $amzDate];
        $unsigned = [];
        foreach ($headers as $header) {
            [$name, $value] = array_map('trim', explode(':', $header, 2)) + [1 => ''];
            if (str_starts_with(strtolower($name), 'x-amz-')) {
                $signed[strtolower($name)] = $value;
            } else {
                $unsigned[] = $name . ': ' . $value;
            }
        }
        ksort($signed, SORT_STRING);
        $canonicalHeaders = '';
        foreach ($signed as $name => $value) {
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }
        $signedNames = implode(';', array_keys($signed));
        $canonicalRequest = implode("\n", [$method, $path, $queryString, $canonicalHeaders, $signedNames, $payloadHash]);
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);
        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($date));

        $sendHeaders = ['Authorization: AWS4-HMAC-SHA256 Credential=' . $this->accessKeyId . '/' . $scope
            . ', SignedHeaders=' . $signedNames . ', Signature=' . $signature];
        foreach ($signed as $name => $value) {
            if ($name !== 'host') {
                $sendHeaders[] = $name . ': ' . $value;
            }
        }
        $sendHeaders[] = 'Expect:';
        array_push($sendHeaders, ...$unsigned);
        if ($method === 'PUT' && !isset($query['partNumber'])) {
            $sendHeaders[] = 'Content-Type: application/octet-stream';
        }

        $curl = curl_init($this->endpoint . $path . ($queryString !== '' ? '?' . $queryString : ''));
        if ($curl === false) {
            throw new RuntimeException('Unable to start the Cloudflare R2 request.');
        }
        $contentLength = 0;
        $etag = '';
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => !is_resource($output),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$contentLength, &$etag): int {
                if (stripos($line, 'content-length:') === 0) {
                    $contentLength = (int) trim(substr($line, 15));
                } elseif (stripos($line, 'etag:') === 0) {
                    $etag = trim(trim(substr($line, 5)), '"');
                }

                return strlen($line);
            },
        ];
        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
            $sendHeaders[] = 'Content-Length: ' . strlen($body);
        } elseif ($method === 'PUT' && !is_resource($input)) {
            $options[CURLOPT_POSTFIELDS] = '';
            $sendHeaders[] = 'Content-Length: 0';
        }
        if (is_resource($input)) {
            $options[CURLOPT_UPLOAD] = true;
            $options[CURLOPT_INFILE] = $input;
            $options[CURLOPT_INFILESIZE] = $inputSize ?? 0;
        }
        if (is_resource($output)) {
            $options[CURLOPT_FILE] = $output;
        }
        $options[CURLOPT_HTTPHEADER] = $sendHeaders;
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
            return ['status' => 404, 'body' => $responseBody, 'content_length' => 0, 'etag' => ''];
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException(match ($status) {
                401, 403 => 'Cloudflare R2 rejected the API token. Check its access keys and bucket permissions.',
                404 => 'The Cloudflare R2 bucket or storage item was not found.',
                412 => 'That object already exists and cannot be replaced.',
                default => 'Cloudflare R2 returned HTTP ' . $status . '.',
            });
        }

        return ['status' => $status, 'body' => $responseBody, 'content_length' => $contentLength, 'etag' => $etag];
    }
}
