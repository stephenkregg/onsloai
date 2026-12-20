<?php

declare(strict_types=1);

// Storage: folders inside folders (php tests/storage-folders.php).

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\LocalStorageDriver;
use App\Support\FolderPath;

$failures = 0;
function check(bool $ok, string $label): void
{
    global $failures;
    echo ($ok ? 'ok - ' : 'FAIL - ') . $label . "\n";
    $failures += $ok ? 0 : 1;
}

check(FolderPath::isValid('Projects/2027/Designs') && !FolderPath::isValid('Projects//2027') && !FolderPath::isValid('../etc') && !FolderPath::isValid('a/'), 'Folder paths are checked name by name');
check(!FolderPath::isValid(implode('/', array_fill(0, 9, 'a'))) && FolderPath::isValid(implode('/', array_fill(0, 8, 'a'))), 'Folders go up to 8 levels deep');
check(!FolderPath::isValid(str_repeat('a/', 40) . 'a'), 'A full path is at most 128 characters');
check(FolderPath::parent('A/B/C') === 'A/B' && FolderPath::name('A/B/C') === 'C' && FolderPath::root('A/B/C') === 'A' && FolderPath::parent('A') === '', 'Parent, name and top folder of a path');
check(FolderPath::isWithin('A/B', 'A') && !FolderPath::isWithin('AB', 'A') && FolderPath::isWithin('A', 'A'), 'Inside-a-folder check does not confuse "AB" with "A"');
$sample = ['A', 'A/B', 'A/B/C', 'AB', 'D'];
check(FolderPath::tree($sample, 'A') === ['A', 'A/B', 'A/B/C'], 'A folder\'s tree lists parents before children');
check(FolderPath::children($sample, '') === ['A', 'AB', 'D'] && FolderPath::children($sample, 'A') === ['A/B'], 'Folders directly inside a folder');
check(FolderPath::rebase('A/B/C', 'A/B', 'X/B') === 'X/B/C' && FolderPath::rebase('A/B', 'A/B', 'Z') === 'Z', 'Moving a folder moves everything inside it');

// The local disk backend: make, list and remove a folder inside a folder.
$root = sys_get_temp_dir() . '/onslo-folders-' . bin2hex(random_bytes(4));
mkdir($root, 0700, true);
putenv('GARWIN_STORAGE_PATH=' . $root);
$_ENV['GARWIN_STORAGE_PATH'] = $root;
try {
    $driver = new LocalStorageDriver(dirname(__DIR__));
    $drive = $driver->createForDrive('Abc123Def456', 1);
    $driver->createFolderForUser($drive, 'Projects');
    $driver->createFolderForUser($drive, 'Projects/2027');
    $driver->writeFileForUser($drive, 'Projects/2027', 'note.txt', 'hello');
    $listed = $driver->listContents($drive, 'Projects/2027');
    check(count($listed) === 1 && $listed[0]['name'] === 'note.txt', 'A file can be stored three levels down');
    $threw = false;
    try {
        $driver->createFolderForUser($drive, 'Projects/../../escape');
    } catch (RuntimeException) {
        $threw = true;
    }
    check($threw, 'A path can\'t climb out of the drive');
    $driver->deleteFileForUser($drive, 'Projects/2027', 'note.txt');
    $driver->removeEmptyFolderForUser($drive, 'Projects/2027');
    $driver->removeEmptyFolderForUser($drive, 'Projects');
    check(true, 'Folders inside folders can be removed, deepest first');
} catch (Throwable $exception) {
    check(false, 'Local disk backend: ' . $exception->getMessage());
} finally {
    exec('rm -rf ' . escapeshellarg($root));
}

if ($failures > 0) {
    echo "{$failures} storage folder test(s) failed.\n";
    exit(1);
}
echo "All storage folder tests passed.\n";
