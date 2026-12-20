<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use PDO;
use RuntimeException;

/**
 * Admin → Storage tools for Cloudflare R2:
 *   - moveFromOldBucket(): copies every drive object from the old bucket (R2_OLD_BUCKET, default the old
 *     R2_BUCKET) into the storage bucket under <R2_ENV>/drives/, checks each copy matches, and never
 *     deletes anything from the old bucket. It works in short batches and can be pressed again to continue.
 *   - liveCheck(): real round trips against both buckets (write, read back, list, signed link, copy, delete).
 *   - recount(): counts files and bytes per drive from the bucket itself.
 */
final class R2BucketService
{
    private const CURSOR = 'r2_move_cursor';

    public function __construct(private readonly PDO $pdo, private ?R2StorageDriver $storage = null, private ?AppStorageService $apps = null)
    {
    }

    private function storage(): R2StorageDriver
    {
        return $this->storage ??= new R2StorageDriver();
    }

    private function apps(): AppStorageService
    {
        return $this->apps ??= new AppStorageService($this->pdo);
    }

    public function oldBucket(): ?string
    {
        $old = trim((string) Env::get('R2_OLD_BUCKET', ''));
        if ($old === '') {
            $legacy = trim((string) Env::get('R2_BUCKET', ''));
            $old = $legacy !== '' && $legacy !== $this->storage()->client()->bucket() ? $legacy : '';
        }

        return R2Client::validBucket($old) && $old !== $this->storage()->client()->bucket() ? $old : null;
    }

    /** Where an old-bucket key goes in the storage bucket. Only drive objects (USD-...) are moved. */
    public function targetKey(string $oldKey): ?string
    {
        $root = trim((string) Env::get('R2_OLD_ROOT', ''), '/');
        $relative = $oldKey;
        if ($root !== '') {
            if (!str_starts_with($oldKey, $root . '/')) {
                return null;
            }
            $relative = substr($oldKey, strlen($root) + 1);
        }
        if (preg_match('/\AUSD-[A-Za-z0-9]{9,12}\//', $relative) !== 1) {
            return null;
        }

        return $this->storage()->basePrefix() . $relative;
    }

    /**
     * Copies the next batch. Safe to run again and again: finished objects are skipped,
     * and an object that is already in place with the same size and checksum is just marked done.
     *
     * @return array{copied: int, already: int, failed: int, done: bool, message: string}
     */
    public function moveFromOldBucket(int $seconds = 20): array
    {
        $old = $this->oldBucket();
        if ($old === null) {
            throw new RuntimeException('Set R2_OLD_BUCKET to the old bucket name (onsloai-user-storage) first.');
        }
        if ($this->storage()->environment() === '') {
            throw new RuntimeException('Set R2_ENV to staging or production first, so files go to the right place.');
        }
        $client = $this->storage()->client();
        $source = $client->forBucket($old, []);
        $target = (string) $client->bucket();
        $started = microtime(true);
        $copied = $already = $failed = 0;
        $cursor = $this->setting(self::CURSOR) ?? '';
        $done = false;
        while (microtime(true) - $started < $seconds) {
            $page = $source->listPage(trim((string) Env::get('R2_OLD_ROOT', ''), '/'), null, null, 200, $cursor !== '' ? $cursor : null);
            if ($page['objects'] === []) {
                $done = true;
                break;
            }
            foreach ($page['objects'] as $object) {
                $cursor = $object['key'];
                $targetKey = $this->targetKey($object['key']);
                if ($targetKey === null) {
                    continue;
                }
                try {
                    $existing = $client->head($targetKey);
                    if ($existing !== null && $existing['size'] === $object['size'] && ($object['etag'] === '' || str_contains($object['etag'], '-') || $existing['etag'] === $object['etag'])) {
                        $this->recordMove($old, $object['key'], $target, $targetKey, $object['size'], $existing['etag'], 'verified', null);
                        $already++;
                    } else {
                        $copy = $client->copyVerified($old, $object['key'], $targetKey);
                        $this->recordMove($old, $object['key'], $target, $targetKey, $copy['size'], $copy['etag'], 'verified', null);
                        $copied++;
                    }
                } catch (\Throwable $exception) {
                    $failed++;
                    $this->recordMove($old, $object['key'], $target, $targetKey, $object['size'], null, 'failed', $exception->getMessage());
                    StorageActivityService::failed($this->pdo, 'bucket-move', null, $object['key'], $exception->getMessage());
                }
                if (microtime(true) - $started >= $seconds) {
                    break;
                }
            }
            $this->saveSetting(self::CURSOR, $cursor);
            if ($page['next'] === null && $cursor === end($page['objects'])['key']) {
                $done = true;
                break;
            }
        }
        $this->saveSetting(self::CURSOR, $cursor);
        if ($done) {
            $done = $this->retryFailed($client, $old, $target) === 0;
        }
        $totals = $this->moveStatus();
        $message = $done
            ? 'All ' . number_format($totals['verified']) . ' objects are in the ' . $target . ' bucket and match the originals. Nothing was deleted from ' . $old . '.'
            : 'Copied ' . number_format($copied) . ' more (' . number_format($totals['verified']) . ' done so far' . ($totals['failed'] > 0 ? ', ' . $totals['failed'] . ' failed' : '') . '). Press Move files again to continue.';

        return ['copied' => $copied, 'already' => $already, 'failed' => $failed, 'done' => $done, 'message' => $message];
    }

    /** Tries failed objects once more. Returns how many are still failing. */
    private function retryFailed(R2Client $client, string $old, string $target): int
    {
        $rows = $this->pdo->query("SELECT source_key, target_key FROM storage_bucket_moves WHERE status = 'failed'")->fetchAll(PDO::FETCH_ASSOC);
        $still = 0;
        foreach ($rows as $row) {
            try {
                $copy = $client->copyVerified($old, (string) $row['source_key'], (string) $row['target_key']);
                $this->recordMove($old, (string) $row['source_key'], $target, (string) $row['target_key'], $copy['size'], $copy['etag'], 'verified', null);
            } catch (\Throwable $exception) {
                $still++;
                $this->recordMove($old, (string) $row['source_key'], $target, (string) $row['target_key'], 0, null, 'failed', $exception->getMessage());
            }
        }

        return $still;
    }

    /** @return array{verified: int, failed: int, bytes: int, started: bool} */
    public function moveStatus(): array
    {
        try {
            $rows = $this->pdo->query('SELECT status, COUNT(*) AS objects, COALESCE(SUM(bytes), 0) AS bytes FROM storage_bucket_moves GROUP BY status')->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return ['verified' => 0, 'failed' => 0, 'bytes' => 0, 'started' => false];
        }
        $status = ['verified' => 0, 'failed' => 0, 'bytes' => 0, 'started' => $this->setting(self::CURSOR) !== null];
        foreach ($rows as $row) {
            if (isset($status[$row['status']])) {
                $status[$row['status']] = (int) $row['objects'];
            }
            if ($row['status'] === 'verified') {
                $status['bytes'] = (int) $row['bytes'];
            }
        }

        return $status;
    }

    /**
     * Real round trips against both buckets. Each step is reported; R2 is only "working"
     * when every step passed.
     *
     * @return list<array{bucket: string, step: string, ok: bool, detail: string}>
     */
    public function liveCheck(): array
    {
        $results = [];
        $areas = [
            ['storage', $this->storage()->client(), $this->storage()->basePrefix()],
            ['apps', $this->apps()->client(), $this->apps()->prefix()],
        ];
        foreach ($areas as [$label, $client, $prefix]) {
            /** @var R2Client $client */
            $name = (string) ($client->bucket() ?? $label);
            if (!$client->configured()) {
                $results[] = ['bucket' => $name, 'step' => 'Settings', 'ok' => false, 'detail' => 'The R2 keys or bucket name for ' . $label . ' are missing in .env.'];
                continue;
            }
            $probe = $prefix . '.onslo-check/' . bin2hex(random_bytes(6));
            $body = 'ONSLO check ' . gmdate('c') . ' ' . bin2hex(random_bytes(8));
            $steps = [
                'Write a test object' => function () use ($client, $probe, $body): string {
                    $client->putString($probe . '/one.txt', $body);

                    return $probe . '/one.txt';
                },
                'Read it back' => function () use ($client, $probe, $body): string {
                    if ($client->getString($probe . '/one.txt') !== $body) {
                        throw new RuntimeException('The object read back did not match what was written.');
                    }

                    return strlen($body) . ' bytes matched';
                },
                'List the folder' => function () use ($client, $probe): string {
                    $page = $client->listPage($probe . '/');
                    if (count($page['objects']) !== 1) {
                        throw new RuntimeException('Expected 1 object, found ' . count($page['objects']) . '.');
                    }

                    return '1 object listed';
                },
                'Signed download link' => function () use ($client, $probe, $body): string {
                    $url = $client->presignedGetUrl($probe . '/one.txt', 60);
                    $curl = curl_init($url);
                    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true]);
                    $got = curl_exec($curl);
                    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                    curl_close($curl);
                    if ($status !== 200 || $got !== $body) {
                        throw new RuntimeException('The signed link returned HTTP ' . $status . '.');
                    }

                    return 'link works and expires in 60 seconds';
                },
                'Copy and verify' => function () use ($client, $probe): string {
                    $client->copyVerified((string) $client->bucket(), $probe . '/one.txt', $probe . '/two.txt');

                    return 'copy matches the original';
                },
                'Refuse to replace a published file' => function () use ($client, $probe): string {
                    try {
                        $client->putString($probe . '/one.txt', 'changed', onlyIfNew: true);
                    } catch (RuntimeException) {
                        return 'refused, as it should be';
                    }
                    throw new RuntimeException('R2 replaced an object that should have been kept.');
                },
                'Refuse to touch another area' => function () use ($client, $prefix): string {
                    $other = str_contains($prefix, 'staging/') ? str_replace('staging/', 'production/', $prefix) : str_replace('production/', 'staging/', $prefix);
                    if ($other === $prefix || $client->canWrite($other . 'x')) {
                        throw new RuntimeException('This site could write outside ' . $prefix);
                    }

                    return 'cannot write to ' . $other;
                },
                'Delete test objects' => function () use ($client, $probe): string {
                    $client->delete($probe . '/one.txt');
                    $client->delete($probe . '/two.txt');
                    if ($client->head($probe . '/one.txt') !== null) {
                        throw new RuntimeException('The test object is still there.');
                    }

                    return 'removed';
                },
            ];
            foreach ($steps as $step => $run) {
                try {
                    $results[] = ['bucket' => $name, 'step' => $step, 'ok' => true, 'detail' => $run()];
                } catch (\Throwable $exception) {
                    $results[] = ['bucket' => $name, 'step' => $step, 'ok' => false, 'detail' => $exception->getMessage()];
                    try {
                        $client->delete($probe . '/one.txt');
                        $client->delete($probe . '/two.txt');
                    } catch (\Throwable) {
                    }
                    break;
                }
            }
        }

        return $results;
    }

    /**
     * Fresh start: gives every drive its empty folders in the storage bucket (no old files are
     * copied) and sets each member's space used back to the starting amount. Safe to run again.
     */
    public function startFresh(): int
    {
        if ($this->storage()->environment() === '') {
            throw new RuntimeException('Set R2_ENV to staging or production first, so drives go to the right place.');
        }
        $drives = $this->pdo->query('SELECT id, storage_key FROM storage_drives ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $folders = $this->pdo->prepare('SELECT folder_name FROM storage_drive_folders WHERE drive_id = :drive_id');
        foreach ($drives as $drive) {
            $folders->execute(['drive_id' => $drive['id']]);
            $names = array_values(array_filter(
                $folders->fetchAll(PDO::FETCH_COLUMN),
                static fn (string $name): bool => preg_match('/\A[A-Za-z0-9 _-]{1,64}\z/', $name) === 1
            ));
            $this->storage()->ensureDrive((string) $drive['storage_key'], $names);
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE storage_drives SET used_bytes = CASE WHEN drive_number = 1 THEN :system ELSE 0 END, file_count = 0, counted_at = :counted, updated_at = :now')
            ->execute(['system' => StorageProvisioner::SYSTEM_FILES_BYTES, 'counted' => $now, 'now' => $now]);
        $this->pdo->prepare('UPDATE storage_accounts SET used_bytes = :system, updated_at = :now')
            ->execute(['system' => StorageProvisioner::SYSTEM_FILES_BYTES, 'now' => $now]);
        $this->saveSetting('r2_fresh_start', $now);

        return count($drives);
    }

    public function freshStartAt(): ?string
    {
        try {
            return $this->setting('r2_fresh_start');
        } catch (\Throwable) {
            return null;
        }
    }

    /** Counts files per drive straight from the bucket and saves them for the admin page. */
    public function recount(): int
    {
        $drives = $this->pdo->query('SELECT id, storage_key FROM storage_drives')->fetchAll(PDO::FETCH_ASSOC);
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare('UPDATE storage_drives SET file_count = :files, counted_at = :now WHERE id = :id');
        foreach ($drives as $drive) {
            $usage = $this->storage()->client()->usage($this->storage()->driveKey((string) $drive['storage_key']));
            $update->execute(['files' => $usage['objects'], 'now' => $now, 'id' => $drive['id']]);
        }

        return count($drives);
    }

    private function recordMove(string $sourceBucket, string $sourceKey, string $targetBucket, string $targetKey, int $bytes, ?string $etag, string $status, ?string $error): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare(
            'UPDATE storage_bucket_moves SET target_bucket = :target_bucket, target_key = :target_key, bytes = :bytes, etag = :etag,
             status = :status, error = :error, updated_at = :now WHERE source_bucket = :source_bucket AND source_key = :source_key'
        );
        $values = ['source_bucket' => $sourceBucket, 'source_key' => $sourceKey, 'target_bucket' => $targetBucket, 'target_key' => $targetKey,
            'bytes' => $bytes, 'etag' => $etag, 'status' => $status, 'error' => $error !== null ? mb_substr($error, 0, 2000) : null, 'now' => $now];
        $update->execute($values);
        if ($update->rowCount() === 0) {
            $this->pdo->prepare(
                'INSERT INTO storage_bucket_moves (source_bucket, source_key, target_bucket, target_key, bytes, etag, status, error, updated_at)
                 VALUES (:source_bucket, :source_key, :target_bucket, :target_key, :bytes, :etag, :status, :error, :now)'
            )->execute($values);
        }
    }

    private function setting(string $key): ?string
    {
        $statement = $this->pdo->prepare('SELECT value_text FROM platform_settings WHERE setting_key = :key');
        $statement->execute(['key' => $key]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    private function saveSetting(string $key, string $value): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare('UPDATE platform_settings SET value_text = :value, updated_at = :now WHERE setting_key = :key');
        $update->execute(['value' => $value, 'now' => $now, 'key' => $key]);
        if ($update->rowCount() === 0) {
            $this->pdo->prepare('INSERT INTO platform_settings (setting_key, value_text, updated_at) VALUES (:key, :value, :now)')
                ->execute(['key' => $key, 'value' => $value, 'now' => $now]);
        }
    }
}
