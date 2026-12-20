<?php

declare(strict_types=1);

// Cloudflare R2 storage and apps tests against a local S3-compatible fake (tests/support/fake-s3.php).
// Included from tests/run.php after the main suite; uses $pdo, $root and assertTrue() from there.

use App\Services\AppStorageService;
use App\Services\FileContentValidator;
use App\Services\R2BucketService;
use App\Services\R2Client;
use App\Services\R2StorageDriver;
use App\Services\StorageDriveService;

$fakeDir = sys_get_temp_dir() . '/onslo-fake-s3-' . bin2hex(random_bytes(4));
foreach (['storage', 'apps', 'onsloai-user-storage'] as $bucketName) {
    mkdir($fakeDir . '/' . $bucketName, 0777, true);
}
$port = 18000 + random_int(0, 999);
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, dirname(__DIR__) . '/tests/support/fake-s3.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', getenv('FAKE_S3_LOG') ?: '/dev/null', 'a']],
    $serverPipes,
    null,
    ['FAKE_S3_DIR' => $fakeDir]
);
for ($wait = 0; $wait < 50 && @fsockopen('127.0.0.1', $port) === false; $wait++) {
    usleep(100000);
}
$r2Env = [
    'APP_STORAGE_DRIVER' => 'r2', 'R2_ENDPOINT' => 'http://127.0.0.1:' . $port, 'R2_ALLOW_INSECURE_ENDPOINT' => 'true',
    'R2_ACCESS_KEY_ID' => 'test-key', 'R2_SECRET_ACCESS_KEY' => 'test-secret', 'R2_ENV' => 'staging',
    'R2_STORAGE_BUCKET' => 'storage', 'R2_APPS_BUCKET' => 'apps', 'R2_OLD_BUCKET' => 'onsloai-user-storage',
];
foreach ($r2Env as $name => $value) {
    putenv($name . '=' . $value);
}

try {
    $driver = new R2StorageDriver();
    assertTrue($driver->basePrefix() === 'staging/drives/', 'Staging drives must live under staging/drives/.');

    // A new drive gets its default folders under the staging prefix.
    $storageKey = $driver->createForDrive('AbCdEfGhJk12', 7);
    assertTrue($storageKey === 'UCSD-AbCdEfGhJk12-007', 'Drive numbers must be three digits.');
    $client = $driver->client();
    foreach (['Documents', 'Images', 'Videos', 'Audio', 'System', 'Trash Bin'] as $folder) {
        assertTrue(
            $client->head('staging/drives/USD-AbCdEfGhJk12/USD-AbCdEfGhJk12-007/' . $folder . '/') !== null,
            'A new drive must get the ' . $folder . ' folder in R2.'
        );
    }
    $refused = false;
    try {
        $driver->createForDrive('AbCdEfGhJk12', 1000);
    } catch (RuntimeException) {
        $refused = true;
    }
    assertTrue($refused, 'Drive numbers above 999 must be refused.');

    // Upload, read back, list, verified copy, delete.
    $local = tempnam(sys_get_temp_dir(), 'onslo-r2-');
    file_put_contents($local, str_repeat('ONSLO', 1000));
    $stored = $driver->storeServerFile($storageKey, 'Documents', $local, 'notes.txt');
    assertTrue($stored === 5000 && $driver->fileSizeForUser($storageKey, 'Documents', 'notes.txt') === 5000, 'R2 uploads must be stored and verified.');
    $readBack = fopen('php://temp', 'w+b');
    $driver->streamFileForUser($storageKey, 'Documents', 'notes.txt', $readBack);
    rewind($readBack);
    assertTrue(stream_get_contents($readBack) === str_repeat('ONSLO', 1000), 'R2 downloads must return the stored bytes.');
    $listing = $driver->listContents($storageKey, 'Documents');
    assertTrue(count($listing) === 1 && $listing[0]['name'] === 'notes.txt', 'R2 listings must show the stored file.');
    $url = $driver->downloadUrl($storageKey, 'Documents', 'notes.txt');
    assertTrue(
        str_contains($url, '/storage/staging/drives/USD-AbCdEfGhJk12/USD-AbCdEfGhJk12-007/Documents/notes.txt?')
            && str_contains($url, 'X-Amz-Expires=300') && str_contains($url, 'X-Amz-Signature=') && !str_contains($url, 'test-secret'),
        'Signed links must point at the object, expire in five minutes, and never contain the secret key.'
    );
    assertTrue(file_get_contents($url) === str_repeat('ONSLO', 1000), 'Signed links must download the file.');

    // Large files go up in parts.
    $big = tempnam(sys_get_temp_dir(), 'onslo-r2-big-');
    $handle = fopen($big, 'wb');
    for ($i = 0; $i < 34; $i++) {
        fwrite($handle, str_repeat(chr(65 + $i % 26), 1024 * 1024));
    }
    fclose($handle);
    assertTrue($driver->storeServerFile($storageKey, 'Videos', $big, 'big.bin') === 34 * 1024 * 1024, 'Large files must upload in parts.');
    $bigHead = $client->head('staging/drives/USD-AbCdEfGhJk12/USD-AbCdEfGhJk12-007/Videos/big.bin');
    assertTrue($bigHead !== null && str_ends_with($bigHead['etag'], '-3'), 'A 34 MB file must be sent as three parts.');
    $copy = $client->copyVerified('storage', 'staging/drives/USD-AbCdEfGhJk12/USD-AbCdEfGhJk12-007/Videos/big.bin', 'staging/drives/USD-AbCdEfGhJk12/USD-AbCdEfGhJk12-007/Videos/big copy.bin');
    assertTrue($copy['size'] === 34 * 1024 * 1024, 'Copies of multipart files must be verified by size.');
    @unlink($big);

    // Staging can never change production.
    $blocked = false;
    try {
        $client->putString('production/drives/USD-AbCdEfGhJk12/x.txt', 'no');
    } catch (RuntimeException) {
        $blocked = true;
    }
    assertTrue($blocked && $client->head('production/drives/USD-AbCdEfGhJk12/x.txt') === null, 'The staging site must not be able to write to production.');
    $blocked = false;
    try {
        $client->delete('production/drives/USD-AbCdEfGhJk12/x.txt');
    } catch (RuntimeException) {
        $blocked = true;
    }
    assertTrue($blocked, 'The staging site must not be able to delete production objects.');

    $driver->deleteFileForUser($storageKey, 'Documents', 'notes.txt');
    assertTrue($driver->listContents($storageKey, 'Documents') === [], 'Deleted files must be gone from R2.');

    // Apps bucket: permanent app IDs, immutable releases.
    $apps = new AppStorageService($pdo);
    assertTrue($apps->enabled() && $apps->prefix() === 'staging/applications/', 'Apps must live under staging/applications/.');
    $application = $apps->application('weather-board', null);
    assertTrue(preg_match('/\AAPP-[A-Z2-9]{12}\z/', (string) $application['app_id']) === 1, 'Every app needs a permanent internal ID.');
    assertTrue($apps->application('weather-board', null)['app_id'] === $application['app_id'], 'An app keeps the same ID.');
    file_put_contents($local, 'package v1');
    $release = $apps->publishRelease($application, '1.0.0', $local);
    assertTrue(
        $release['key'] === 'staging/applications/weather-board/' . $application['app_id'] . '/releases/1.0.0/package.app'
            && $apps->client()->getString($release['key']) === 'package v1',
        'Published packages must be stored under the app folder and app ID.'
    );
    assertTrue($apps->publishRelease($application, '1.0.0', $local)['already'], 'Publishing the same file again must be harmless.');
    file_put_contents($local, 'package v1 changed');
    $immutable = false;
    try {
        $apps->publishRelease($application, '1.0.0', $local);
    } catch (InvalidArgumentException) {
        $immutable = true;
    }
    assertTrue($immutable && $apps->client()->getString($release['key']) === 'package v1', 'A published release must never be replaced.');
    $apps->putFile($application, 'asset', 'listing/main.png', $local);
    $stats = $apps->stats();
    assertTrue($stats['applications'] === 1 && $stats['versions'] === 1 && $stats['files'] === 2, 'App storage must be counted for the admin page.');

    // Moving files from the old bucket: copy, verify, never delete; running again is harmless.
    $old = $client->forBucket('onsloai-user-storage', ['']);
    $old->putString('USD-ZyXwVuTs9876/USD-ZyXwVuTs9876-001/', '');
    $old->putString('USD-ZyXwVuTs9876/USD-ZyXwVuTs9876-001/Documents/', '');
    $old->putString('USD-ZyXwVuTs9876/USD-ZyXwVuTs9876-001/Documents/plan.pdf', 'pdf bytes');
    $old->putString('not-a-drive.txt', 'left alone');
    $mover = new R2BucketService($pdo);
    $first = $mover->moveFromOldBucket(20);
    assertTrue($first['done'] && $first['copied'] === 3 && $first['failed'] === 0, 'Every drive object must be copied from the old bucket.');
    assertTrue(
        $client->getString('staging/drives/USD-ZyXwVuTs9876/USD-ZyXwVuTs9876-001/Documents/plan.pdf') === 'pdf bytes'
            && $old->getString('USD-ZyXwVuTs9876/USD-ZyXwVuTs9876-001/Documents/plan.pdf') === 'pdf bytes'
            && $client->head('staging/drives/not-a-drive.txt') === null,
        'Moved files must match the originals, the originals must stay, and non-drive objects are skipped.'
    );
    $pdo->exec("DELETE FROM platform_settings WHERE setting_key = 'r2_move_cursor'");
    $again = $mover->moveFromOldBucket(20);
    assertTrue($again['done'] && $again['copied'] === 0 && $mover->moveStatus()['verified'] === 3, 'Running the move again must not copy anything twice.');

    // Fresh start: every drive gets its empty folders in the storage bucket, and space used is reset.
    $pdo->exec('UPDATE storage_drives SET used_bytes = used_bytes + 12345');
    $freshDrives = $mover->startFresh();
    $someDrive = $pdo->query('SELECT storage_key, used_bytes, drive_number FROM storage_drives ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    preg_match('/\AUCSD-([A-Za-z0-9]+)-(\d{3})\z/', (string) $someDrive['storage_key'], $keyParts);
    assertTrue(
        $freshDrives > 0 && $client->head('staging/drives/USD-' . $keyParts[1] . '/USD-' . $keyParts[1] . '-' . $keyParts[2] . '/Documents/') !== null
            && (int) $someDrive['used_bytes'] === ((int) $someDrive['drive_number'] === 1 ? App\Services\StorageProvisioner::SYSTEM_FILES_BYTES : 0)
            && $mover->freshStartAt() !== null,
        'Start fresh must give every drive empty folders in R2 and reset space used.'
    );

    // The live check passes every step against working buckets.
    $check = $mover->liveCheck();
    $failedSteps = array_filter($check, static fn (array $step): bool => !$step['ok']);
    assertTrue(count($check) === 16 && $failedSteps === [], 'The R2 live check must pass every step: ' . json_encode(array_values($failedSteps)));

    // Drive numbers are never reused.
    $hostId = (int) $pdo->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare('DELETE FROM storage_drive_numbers WHERE owner_user_id = :id')->execute(['id' => $hostId]);
    $highest = (int) $pdo->query('SELECT COALESCE(MAX(drive_number), 0) FROM storage_drives WHERE owner_user_id = ' . $hostId)->fetchColumn();
    $firstNumber = StorageDriveService::nextDriveNumber($pdo, $hostId);
    $secondNumber = StorageDriveService::nextDriveNumber($pdo, $hostId);
    assertTrue($firstNumber === $highest + 1 && $secondNumber === $highest + 2, 'Drive numbers must be handed out in order and never twice.');
    assertTrue(StorageDriveService::defaultTitle(1) === 'Storage Drive' && StorageDriveService::defaultTitle(2) === 'Storage Drive #2', 'Drives get the default titles.');

    // File content checks.
    file_put_contents($local, "MZ\x90\x00" . str_repeat("\x00", 60) . 'PE');
    assertTrue(FileContentValidator::problem($local, 'setup.exe') !== null, 'Programs must be refused.');
    file_put_contents($local, 'just some text, not an image');
    assertTrue(FileContentValidator::problem($local, 'photo.jpg') !== null, 'A file whose content does not match its extension must be refused.');
    file_put_contents($local, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    assertTrue(FileContentValidator::problem($local, 'dot.png') === null, 'A real image must be accepted.');
    file_put_contents($local, 'plain notes');
    assertTrue(FileContentValidator::problem($local, 'notes.txt') === null, 'Ordinary documents must be accepted.');
    @unlink($local);
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (array_keys($r2Env) as $name) {
        putenv($name);
    }
    exec('rm -rf ' . escapeshellarg($fakeDir));
}
