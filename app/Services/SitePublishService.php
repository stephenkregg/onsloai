<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Connection;
use App\Database\Migrator;
use App\Support\Env;
use PDO;
use RuntimeException;

/**
 * Admin → Settings → Update Live Site on builder.onsloai.com: copies the builder site's code into the live site's
 * folder (www.onsloai.com) on the same hosting account. No GitHub involved.
 *
 * Only code is copied (see PUBLISHED); the live site's .env, database (var/), member uploads,
 * SSL files (.well-known) and logs are never touched, and nothing on the live site is deleted.
 * Every file about to be replaced is first saved to var/publish-backups/<time>/ on the builder
 * site, so rollBack() can put the previous version back.
 *
 * Database: Update also brings the live database up to date. It opens the live database from the
 * live site's own .env and runs the pending migrations (from this site's database/migrations)
 * BEFORE copying any file: if one fails, nothing is copied and the live site keeps running as it
 * was. Migrations only add tables and columns, so the old code keeps working on the updated
 * database, and Roll back (code only) stays safe. A SQLite live database is copied into the
 * backup first; for MySQL/PostgreSQL use your host's database backups.
 *
 * Turned on by LIVE_SITE_PATH in the builder site's .env (e.g. /home/<cpanel user>/public_html).
 */
final class SitePublishService
{
    /** Top-level files and folders that make up the site's code. Everything else is left alone. */
    public const PUBLISHED = [
        '.htaccess', '.env.example', 'app', 'bin', 'bootstrap.php', 'composer.json', 'composer.lock',
        'database', 'index.php', 'public', 'resources', 'vendor',
    ];

    /** Never copied, at any depth (paths relative to the site root, or bare names). */
    private const SKIP_PATHS = ['public/uploads', 'public/.well-known'];
    private const SKIP_NAMES = ['.env', '.well-known', 'error_log', '.user.ini', 'php.ini', '.DS_Store'];

    private const KEEP_BACKUPS = 5;

    public function __construct(private readonly string $root, private readonly ?string $livePath = null)
    {
    }

    public static function fromEnv(string $root): self
    {
        $path = trim((string) Env::get('LIVE_SITE_PATH', ''));

        return new self($root, $path !== '' ? $path : null);
    }

    /** @return array{enabled: bool, error: ?string, live: ?string} */
    public function configuration(): array
    {
        if ($this->livePath === null) {
            return ['enabled' => false, 'error' => 'Set LIVE_SITE_PATH in this site\'s .env to the live site\'s folder (for example /home/your-cpanel-user/public_html).', 'live' => null];
        }
        $live = realpath($this->livePath);
        $own = realpath($this->root);
        if ($live === false || !is_dir($live)) {
            return ['enabled' => false, 'error' => 'LIVE_SITE_PATH points to a folder that does not exist: ' . $this->livePath, 'live' => null];
        }
        if ($live === $own) {
            return ['enabled' => false, 'error' => 'LIVE_SITE_PATH is this site\'s own folder. Updates only run from the builder site.', 'live' => $live];
        }
        if (str_starts_with($own . '/', $live . '/') || str_starts_with($live . '/', $own . '/')) {
            return ['enabled' => false, 'error' => 'The builder and live folders are nested inside each other. Give the builder site its own folder next to public_html.', 'live' => $live];
        }
        if (!is_file($live . '/index.php') && !is_file($live . '/bootstrap.php') && $this->isEmptyish($live) === false) {
            return ['enabled' => false, 'error' => 'LIVE_SITE_PATH does not look like an ONSLO site (no index.php). Check the folder.', 'live' => $live];
        }
        if (!is_writable($live)) {
            return ['enabled' => false, 'error' => 'The website cannot write to ' . $live . '. Check folder permissions in cPanel.', 'live' => $live];
        }

        return ['enabled' => true, 'error' => null, 'live' => $live];
    }

    /**
     * What an Update would change on the live site.
     *
     * @return array{enabled: bool, error: ?string, changed: int, added: int, files: list<string>, live_info: ?array, backups: list<array{id: string, created: string, files: int}>, migrations: list<string>, database_error: ?string}
     */
    public function status(): array
    {
        $config = $this->configuration();
        $result = ['enabled' => $config['enabled'], 'error' => $config['error'], 'changed' => 0, 'added' => 0, 'files' => [], 'live_info' => null, 'backups' => $this->backups(), 'migrations' => [], 'database_error' => null];
        if (!$config['enabled']) {
            return $result;
        }
        foreach ($this->differences($config['live']) as $path => $kind) {
            $result[$kind]++;
            $result['files'][] = $path;
        }
        $info = @file_get_contents($config['live'] . '/deploy-info.json');
        $decoded = is_string($info) ? json_decode($info, true) : null;
        $result['live_info'] = is_array($decoded) ? $decoded : null;
        try {
            $result['migrations'] = (new Migrator($this->liveDatabase($config['live'])))->pending($this->root . '/database/migrations');
        } catch (\Throwable $exception) {
            $result['database_error'] = $this->databaseMessage($exception);
        }

        return $result;
    }

    /**
     * Updates the live site: first its database (pending migrations), then its code.
     *
     * @return array{copied: int, backup: ?string, migrated: list<string>}
     */
    public function publish(string $byName, ?string $message = null): array
    {
        $config = $this->configuration();
        if (!$config['enabled']) {
            throw new RuntimeException((string) $config['error']);
        }
        $live = $config['live'];
        $changes = $this->differences($live);
        $backupId = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $backupDir = $this->backupRoot() . '/' . $backupId;

        // 1. Database first. If an update fails, stop before any file is copied.
        $migrated = $this->migrateLive($live, $backupDir);

        if ($changes === []) {
            $this->writeDeployInfo($live, $byName, $message);
            if (is_dir($backupDir)) {
                $this->writeJson($backupDir . '/manifest.json', ['created' => gmdate('Y-m-d H:i:s'), 'by' => $byName, 'live' => $live, 'replaced' => [], 'added' => [], 'migrated' => $migrated, 'deploy_info' => null]);
            }

            return ['copied' => 0, 'backup' => is_dir($backupDir) ? $backupId : null, 'migrated' => $migrated];
        }

        // 2. Back up every live file that will be replaced, before touching anything.
        $replaced = [];
        foreach ($changes as $path => $kind) {
            if ($kind === 'changed') {
                $this->copyFile($live . '/' . $path, $backupDir . '/files/' . $path);
                $replaced[] = $path;
            }
        }
        $added = array_keys(array_filter($changes, static fn (string $kind): bool => $kind === 'added'));
        $this->writeJson($backupDir . '/manifest.json', [
            'created' => gmdate('Y-m-d H:i:s'),
            'by' => $byName,
            'live' => $live,
            'replaced' => $replaced,
            'added' => $added,
            'migrated' => $migrated,
            'deploy_info' => @file_get_contents($live . '/deploy-info.json') ?: null,
        ]);

        // 3. Copy the new code (each file written to a temporary name, then swapped in).
        $copied = 0;
        foreach (array_keys($changes) as $path) {
            $this->copyFile($this->root . '/' . $path, $live . '/' . $path);
            $copied++;
        }
        $this->writeDeployInfo($live, $byName, $message);
        $this->pruneBackups();

        return ['copied' => $copied, 'backup' => $backupId, 'migrated' => $migrated];
    }

    /** Runs the live database's pending migrations. A SQLite database is copied to the backup first. @return list<string> */
    private function migrateLive(string $live, string $backupDir): array
    {
        try {
            $pdo = $this->liveDatabase($live);
            $migrator = new Migrator($pdo);
            $pending = $migrator->pending($this->root . '/database/migrations');
        } catch (\Throwable $exception) {
            throw new RuntimeException($this->databaseMessage($exception) . ' Nothing was copied.');
        }
        if ($pending === []) {
            return [];
        }
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $file = $this->liveSqlitePath($live);
            if ($file !== null && is_file($file)) {
                $this->copyFile($file, $backupDir . '/database/' . basename($file));
            }
        }
        try {
            return $migrator->migrate($this->root . '/database/migrations');
        } catch (\Throwable $exception) {
            throw new RuntimeException('A database update on the live site failed (' . $exception->getMessage() . '). That update was undone and no files were copied; the live site is unchanged.');
        }
    }

    /** The live site's database, opened with the live site's own .env settings. */
    private function liveDatabase(string $live): PDO
    {
        if (!is_file($live . '/.env')) {
            throw new RuntimeException('The live site has no .env file yet, so its database can\'t be found.');
        }

        return Connection::connectTo(Env::parse($live . '/.env'), $live);
    }

    private function liveSqlitePath(string $live): ?string
    {
        $config = Env::parse($live . '/.env');
        if (strtolower((string) ($config['DB_CONNECTION'] ?? 'sqlite')) !== 'sqlite') {
            return null;
        }

        return Connection::sqlitePath((string) (($config['DB_DATABASE'] ?? '') !== '' ? $config['DB_DATABASE'] : 'var/garwin.sqlite'), $live);
    }

    private function databaseMessage(\Throwable $exception): string
    {
        return $exception instanceof RuntimeException && str_contains($exception->getMessage(), '.env')
            ? $exception->getMessage()
            : 'Could not open the live site\'s database (' . $exception->getMessage() . '). Check DB_* in the live site\'s .env.';
    }

    /**
     * Puts back the live files saved by an Update (the newest one by default). Files that Update
     * added are removed again only if they still match what it copied. Database updates stay in
     * place (they only add, so the previous code runs on them); a SQLite copy from before the
     * update is kept in the backup folder if it is ever needed.
     *
     * @return array{restored: int, removed: int, backup: string}
     */
    public function rollBack(?string $backupId = null): array
    {
        $config = $this->configuration();
        if (!$config['enabled']) {
            throw new RuntimeException((string) $config['error']);
        }
        $live = $config['live'];
        $backups = $this->backups();
        if ($backups === []) {
            throw new RuntimeException('There is no saved version to roll back to yet.');
        }
        $backup = $backupId === null ? $backups[0] : null;
        foreach ($backups as $candidate) {
            if ($candidate['id'] === $backupId) {
                $backup = $candidate;
            }
        }
        if ($backup === null) {
            throw new RuntimeException('That saved version no longer exists.');
        }
        $dir = $this->backupRoot() . '/' . $backup['id'];
        $manifest = json_decode((string) file_get_contents($dir . '/manifest.json'), true);
        if (!is_array($manifest)) {
            throw new RuntimeException('The saved version is damaged and cannot be restored.');
        }

        $restored = 0;
        foreach ($manifest['replaced'] ?? [] as $path) {
            if (is_string($path) && $this->isPublishable($path) && is_file($dir . '/files/' . $path)) {
                $this->copyFile($dir . '/files/' . $path, $live . '/' . $path);
                $restored++;
            }
        }
        $removed = 0;
        foreach ($manifest['added'] ?? [] as $path) {
            $target = $live . '/' . $path;
            $source = $this->root . '/' . $path;
            // Only remove a file the Update added if nobody has changed it since.
            if (is_string($path) && $this->isPublishable($path) && is_file($target) && is_file($source) && hash_file('sha256', $target) === hash_file('sha256', $source)) {
                @unlink($target);
                $removed++;
            }
        }
        if (is_string($manifest['deploy_info'] ?? null)) {
            file_put_contents($live . '/deploy-info.json', $manifest['deploy_info']);
        }
        if (is_dir($dir . '/database')) {
            // Keep the database copy from before the update; this version can't be rolled back twice.
            $this->removeTree($dir . '/files');
            $this->writeJson($dir . '/manifest.json', ['rolled_back' => gmdate('Y-m-d H:i:s')] + $manifest);
        } else {
            $this->removeTree($dir);
        }

        return ['restored' => $restored, 'removed' => $removed, 'backup' => $backup['id']];
    }

    /** @return list<array{id: string, created: string, files: int, by: string}> newest first */
    public function backups(): array
    {
        $root = $this->backupRoot();
        if (!is_dir($root)) {
            return [];
        }
        $list = [];
        foreach (scandir($root, SCANDIR_SORT_DESCENDING) ?: [] as $id) {
            $manifest = $root . '/' . $id . '/manifest.json';
            if ($id[0] === '.' || !is_file($manifest)) {
                continue;
            }
            $data = json_decode((string) file_get_contents($manifest), true);
            if (is_array($data) && !isset($data['rolled_back'])) {
                $list[] = ['id' => $id, 'created' => (string) ($data['created'] ?? ''), 'files' => count($data['replaced'] ?? []) + count($data['added'] ?? []), 'by' => (string) ($data['by'] ?? ''), 'migrated' => count($data['migrated'] ?? [])];
            }
        }

        return $list;
    }

    /** @return array<string, 'changed'|'added'> relative path => kind */
    private function differences(string $live): array
    {
        $changes = [];
        foreach ($this->sourceFiles() as $path) {
            $target = $live . '/' . $path;
            if (!is_file($target)) {
                $changes[$path] = 'added';
            } elseif (filesize($target) !== filesize($this->root . '/' . $path) || hash_file('sha256', $target) !== hash_file('sha256', $this->root . '/' . $path)) {
                $changes[$path] = 'changed';
            }
        }
        ksort($changes);

        return $changes;
    }

    /** @return list<string> */
    private function sourceFiles(): array
    {
        $files = [];
        foreach (self::PUBLISHED as $entry) {
            $path = $this->root . '/' . $entry;
            if (is_file($path)) {
                $files[] = $entry;
            } elseif (is_dir($path)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveCallbackFilterIterator(
                        new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                        fn (\SplFileInfo $file): bool => !$file->isLink() && $this->isPublishable($this->relative($file->getPathname()))
                    )
                );
                foreach ($iterator as $file) {
                    if ($file->isFile()) {
                        $files[] = $this->relative($file->getPathname());
                    }
                }
            }
        }
        sort($files);

        return $files;
    }

    private function isPublishable(string $path): bool
    {
        if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, '\\')) {
            return false;
        }
        $top = explode('/', $path)[0];
        if (!in_array($top, self::PUBLISHED, true)) {
            return false;
        }
        foreach (self::SKIP_PATHS as $skip) {
            if ($path === $skip || str_starts_with($path, $skip . '/')) {
                return false;
            }
        }
        foreach (explode('/', $path) as $part) {
            if (in_array($part, self::SKIP_NAMES, true) || (str_starts_with($part, '.env') && $part !== '.env.example')) {
                return false;
            }
        }

        return true;
    }

    private function relative(string $absolute): string
    {
        return ltrim(substr($absolute, strlen($this->root)), '/');
    }

    private function copyFile(string $from, string $to): void
    {
        $dir = dirname($to);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create folder ' . $dir . '. Nothing further was copied.');
        }
        $temporary = $dir . '/.onslo-publish-' . bin2hex(random_bytes(4));
        if (!copy($from, $temporary)) {
            throw new RuntimeException('Could not copy ' . $from . '. Nothing further was copied; use Roll back to restore the previous version.');
        }
        @chmod($temporary, (fileperms($from) & 0777) ?: 0644);
        if (!rename($temporary, $to)) {
            @unlink($temporary);
            throw new RuntimeException('Could not replace ' . $to . '. Nothing further was copied; use Roll back to restore the previous version.');
        }
    }

    private function writeDeployInfo(string $live, string $byName, ?string $message = null): void
    {
        $this->writeJson($live . '/deploy-info.json', [
            'commit' => is_file($this->root . '/deploy-info.json') ? (string) (json_decode((string) file_get_contents($this->root . '/deploy-info.json'), true)['commit'] ?? '') : '',
            'message' => $message ?? 'Published from builder.onsloai.com' . ($byName !== '' ? ' by ' . $byName : ''),
            'deployed_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    private function writeJson(string $file, array $data): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create folder ' . $dir . '.');
        }
        if (file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException('Could not write ' . $file . '.');
        }
    }

    private function backupRoot(): string
    {
        return $this->root . '/var/publish-backups';
    }

    private function pruneBackups(): void
    {
        $ids = array_values(array_filter(scandir($this->backupRoot(), SCANDIR_SORT_DESCENDING) ?: [], fn (string $id): bool => $id[0] !== '.' && is_dir($this->backupRoot() . '/' . $id)));
        foreach (array_slice($ids, self::KEEP_BACKUPS) as $old) {
            $this->removeTree($this->backupRoot() . '/' . $old);
        }
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir) || !str_starts_with($dir, $this->backupRoot() . '/')) {
            return; // Only ever deletes inside var/publish-backups.
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    private function isEmptyish(string $dir): bool
    {
        $entries = array_diff(scandir($dir) ?: [], ['.', '..', '.well-known', 'cgi-bin', '.htaccess', 'error_log']);

        return $entries === [];
    }
}
