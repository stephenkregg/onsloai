<?php

declare(strict_types=1);

// A tiny S3-compatible server for tests (php -S 127.0.0.1:PORT tests/support/fake-s3.php).
// Objects live in FAKE_S3_DIR as <bucket>/<sha1 of key>.{bin,json}. Supports what R2Client uses:
// PUT (plain, If-None-Match: *, copy, upload part), POST (create / complete multipart),
// HEAD, GET (object, presigned object, ListObjectsV2), DELETE (object, abort multipart).

$dir = getenv('FAKE_S3_DIR') ?: sys_get_temp_dir() . '/fake-s3';
$method = $_SERVER['REQUEST_METHOD'];
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$query = [];
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);
$parts = explode('/', ltrim($path, '/'), 2);
$bucket = $parts[0] ?? '';
$key = $parts[1] ?? '';
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);

$signed = isset($headers['authorization']) && str_starts_with($headers['authorization'], 'AWS4-HMAC-SHA256 Credential=')
    || isset($query['X-Amz-Signature'], $query['X-Amz-Credential']);
if (!$signed) {
    http_response_code(403);
    exit;
}
if ($bucket === '' || !is_dir($dir . '/' . $bucket)) {
    http_response_code(404);
    echo '<Error><Code>NoSuchBucket</Code></Error>';
    exit;
}
$file = static fn (string $bucket, string $key): string => $dir . '/' . $bucket . '/' . sha1($key);
$meta = static function (string $bucket, string $key) use ($file): ?array {
    $json = @file_get_contents($file($bucket, $key) . '.json');

    return is_string($json) ? json_decode($json, true) : null;
};
$save = static function (string $bucket, string $key, string $body, ?string $etag = null) use ($file): string {
    $etag ??= md5($body);
    file_put_contents($file($bucket, $key) . '.bin', $body);
    file_put_contents($file($bucket, $key) . '.json', json_encode(['key' => $key, 'size' => strlen($body), 'etag' => $etag, 'modified' => gmdate('Y-m-d\TH:i:s.000\Z')]));

    return $etag;
};

if ($method === 'POST' && isset($query['uploads'])) {
    $id = bin2hex(random_bytes(8));
    mkdir($dir . '/.uploads/' . $id, 0777, true);
    echo '<InitiateMultipartUploadResult><UploadId>' . $id . '</UploadId></InitiateMultipartUploadResult>';
    exit;
}
if ($method === 'PUT' && isset($query['partNumber'], $query['uploadId'])) {
    $body = (string) file_get_contents('php://input');
    file_put_contents($dir . '/.uploads/' . basename($query['uploadId']) . '/' . (int) $query['partNumber'], $body);
    header('ETag: "' . md5($body) . '"');
    exit;
}
if ($method === 'POST' && isset($query['uploadId'])) {
    $uploadDir = $dir . '/.uploads/' . basename($query['uploadId']);
    preg_match_all('/<PartNumber>(\d+)<\/PartNumber>/', (string) file_get_contents('php://input'), $numbers);
    $body = '';
    $md5s = '';
    foreach ($numbers[1] as $number) {
        $chunk = (string) file_get_contents($uploadDir . '/' . $number);
        $body .= $chunk;
        $md5s .= md5($chunk, true);
    }
    $etag = $save($bucket, $key, $body, md5($md5s) . '-' . count($numbers[1]));
    array_map('unlink', glob($uploadDir . '/*') ?: []);
    rmdir($uploadDir);
    echo '<CompleteMultipartUploadResult><ETag>"' . $etag . '"</ETag></CompleteMultipartUploadResult>';
    exit;
}
if ($method === 'DELETE' && isset($query['uploadId'])) {
    $uploadDir = $dir . '/.uploads/' . basename($query['uploadId']);
    array_map('unlink', glob($uploadDir . '/*') ?: []);
    @rmdir($uploadDir);
    http_response_code(204);
    exit;
}
if ($method === 'PUT') {
    if (($headers['if-none-match'] ?? '') === '*' && $meta($bucket, $key) !== null) {
        http_response_code(412);
        exit;
    }
    if (isset($headers['x-amz-copy-source'])) {
        [$sourceBucket, $sourceKey] = explode('/', ltrim(rawurldecode($headers['x-amz-copy-source']), '/'), 2);
        $source = $meta($sourceBucket, $sourceKey);
        if ($source === null) {
            http_response_code(404);
            exit;
        }
        $etag = $save($bucket, $key, (string) file_get_contents($file($sourceBucket, $sourceKey) . '.bin'), $source['etag']);
        echo '<CopyObjectResult><ETag>"' . $etag . '"</ETag></CopyObjectResult>';
        exit;
    }
    header('ETag: "' . $save($bucket, $key, (string) file_get_contents('php://input')) . '"');
    exit;
}
if (($method === 'GET' || $method === 'HEAD') && $key !== '') {
    $object = $meta($bucket, $key);
    if ($object === null) {
        http_response_code(404);
        exit;
    }
    header('ETag: "' . $object['etag'] . '"');
    header('Content-Length: ' . $object['size']);
    if ($method === 'GET') {
        readfile($file($bucket, $key) . '.bin');
    }
    exit;
}
if ($method === 'DELETE') {
    @unlink($file($bucket, $key) . '.bin');
    @unlink($file($bucket, $key) . '.json');
    http_response_code(204);
    exit;
}
if ($method === 'GET' && $key === '') {
    $prefix = (string) ($query['prefix'] ?? '');
    $delimiter = (string) ($query['delimiter'] ?? '');
    $max = (int) ($query['max-keys'] ?? 1000);
    $after = (string) ($query['continuation-token'] ?? ($query['start-after'] ?? ''));
    $objects = [];
    foreach (glob($dir . '/' . $bucket . '/*.json') ?: [] as $metaFile) {
        $object = json_decode((string) file_get_contents($metaFile), true);
        if (str_starts_with($object['key'], $prefix)) {
            $objects[$object['key']] = $object;
        }
    }
    ksort($objects, SORT_STRING);
    $contents = '';
    $prefixes = [];
    $count = 0;
    $last = '';
    $truncated = false;
    foreach ($objects as $objectKey => $object) {
        if ($after !== '' && strcmp($objectKey, $after) <= 0) {
            continue;
        }
        if ($delimiter !== '' && ($pos = strpos(substr($objectKey, strlen($prefix)), $delimiter)) !== false) {
            $common = substr($objectKey, 0, strlen($prefix) + $pos + 1);
            if (isset($prefixes[$common])) {
                continue;
            }
            if ($count >= $max) {
                $truncated = true;
                break;
            }
            $prefixes[$common] = true;
            $count++;
            $last = $common . "\xff";
            continue;
        }
        if ($count >= $max) {
            $truncated = true;
            break;
        }
        $contents .= '<Contents><Key>' . htmlspecialchars($objectKey, ENT_XML1) . '</Key><Size>' . $object['size'] . '</Size><ETag>"' . $object['etag'] . '"</ETag><LastModified>' . $object['modified'] . '</LastModified></Contents>';
        $count++;
        $last = $objectKey;
    }
    $common = '';
    foreach (array_keys($prefixes) as $commonPrefix) {
        $common .= '<CommonPrefixes><Prefix>' . htmlspecialchars($commonPrefix, ENT_XML1) . '</Prefix></CommonPrefixes>';
    }
    echo '<ListBucketResult><IsTruncated>' . ($truncated ? 'true' : 'false') . '</IsTruncated>'
        . ($truncated ? '<NextContinuationToken>' . htmlspecialchars($last, ENT_XML1) . '</NextContinuationToken>' : '')
        . $contents . $common . '</ListBucketResult>';
    exit;
}
http_response_code(400);
