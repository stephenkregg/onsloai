<?php

declare(strict_types=1);

/*
 * Installs this copy of ONSLO (a download of the builder-dist branch) into a site folder.
 * Run by bin/pull-update.sh; not meant to be run by hand.
 *
 *   php bin/install-update.php /home/you/builder.onsloai.com
 *
 * Same steps as Update on System Overview: database updates first (a SQLite database is backed up),
 * then only the code files that changed are copied. The site's .env, var/ and uploads are never touched.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$source = dirname(__DIR__);
$target = $argv[1] ?? '';
if ($target === '' || !is_dir($target)) {
    fwrite(STDERR, "Usage: php bin/install-update.php <site folder>\n");
    exit(2);
}
if (!is_file($target . '/.env')) {
    fwrite(STDERR, "No .env in {$target}. Upload the site and create its .env first.\n");
    exit(2);
}

require $source . '/vendor/autoload.php';

try {
    $result = (new App\Services\SitePublishService($source, $target))->publish('', 'Installed from GitHub automatically');
    $migrated = count($result['migrated']);
    fwrite(STDOUT, sprintf(
        "Installed: %d database update%s, %d file%s copied%s.\n",
        $migrated,
        $migrated === 1 ? '' : 's',
        $result['copied'],
        $result['copied'] === 1 ? '' : 's',
        $result['migrated'] !== [] ? ' (' . implode(', ', $result['migrated']) . ')' : ''
    ));
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Not installed: ' . $exception->getMessage() . "\n");
    exit(1);
}
