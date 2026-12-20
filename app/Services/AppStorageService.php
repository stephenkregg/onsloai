<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * The private "apps" R2 bucket. Each app has a folder named after it plus its permanent
 * internal app ID, so renaming an app never moves its objects:
 *
 *   <R2_ENV>/applications/<app name>/<APP-ID>/assets/...      listing images and other assets
 *   <R2_ENV>/applications/<app name>/<APP-ID>/uploads/...     developer uploads
 *   <R2_ENV>/applications/<app name>/<APP-ID>/versions/<v>/...  work in progress for a version
 *   <R2_ENV>/applications/<app name>/<APP-ID>/releases/<v>/package.app   published, never replaced
 */
final class AppStorageService
{
    public const KINDS = ['asset' => 'assets', 'upload' => 'uploads', 'version' => 'versions', 'release' => 'releases'];

    private readonly R2Client $client;
    private readonly string $prefix;
    private readonly bool $environmentSet;

    public function __construct(private readonly PDO $pdo, ?R2Client $client = null)
    {
        $root = trim((string) Env::get('R2_ROOT', ''), '/');
        $environment = strtolower(trim((string) Env::get('R2_ENV', '')));
        $this->environmentSet = in_array($environment, ['staging', 'production'], true);
        $this->prefix = ($root !== '' ? $root . '/' : '') . ($this->environmentSet ? $environment : 'unset') . '/applications/';
        $this->client = $client ?? R2Client::fromEnv((string) Env::get('R2_APPS_BUCKET', ''), [$this->prefix]);
    }

    /** True when the apps bucket and R2_ENV are set up; otherwise apps stay on this server only. */
    public function enabled(): bool
    {
        return $this->environmentSet && $this->client->configured();
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function client(): R2Client
    {
        return $this->client;
    }

    /** Finds or creates the app's row, giving it a permanent internal ID the first time. */
    public function application(string $name, ?int $ownerUserId, ?int $appzonePackageId = null): array
    {
        if (preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/', $name) !== 1) {
            throw new InvalidArgumentException('App folder names use lowercase letters, numbers and hyphens.');
        }
        $find = $this->pdo->prepare('SELECT * FROM applications WHERE folder = :key ORDER BY id LIMIT 1');
        $find->execute(['key' => $name]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            if ($appzonePackageId !== null && (int) ($row['appzone_package_id'] ?? 0) !== $appzonePackageId) {
                $this->pdo->prepare('UPDATE applications SET appzone_package_id = :package, updated_at = :now WHERE id = :id')
                    ->execute(['package' => $appzonePackageId, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $row['id']]);
                $row['appzone_package_id'] = $appzonePackageId;
            }

            return $row;
        }
        $now = gmdate('Y-m-d H:i:s');
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $appId = 'APP-';
            for ($i = 0; $i < 12; $i++) {
                $appId .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            try {
                $this->pdo->prepare(
                    'INSERT INTO applications (app_id, name, folder, owner_user_id, appzone_package_id, created_at, updated_at)
                     VALUES (:app_id, :name, :folder, :owner, :package, :now, :now)'
                )->execute(['app_id' => $appId, 'name' => $name, 'folder' => $name, 'owner' => $ownerUserId, 'package' => $appzonePackageId, 'now' => $now]);
                $find->execute(['key' => $name]);

                return $find->fetch(PDO::FETCH_ASSOC);
            } catch (\PDOException $exception) {
                if ($attempt === 4) {
                    throw $exception;
                }
            }
        }
        throw new RuntimeException('Could not create the app record.');
    }

    public function objectKey(array $application, string $kind, string $relative): string
    {
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Unknown app storage area.');
        }
        $segments = explode('/', str_replace('\\', '/', $relative));
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/[\x00-\x1F\x7F]/', $segment) === 1 || strlen($segment) > 200) {
                throw new InvalidArgumentException('That app file path is not allowed.');
            }
        }

        return $this->prefix . $application['folder'] . '/' . $application['app_id'] . '/' . self::KINDS[$kind] . '/' . implode('/', $segments);
    }

    /** Stores an asset, upload or work-in-progress file (these may be replaced). */
    public function putFile(array $application, string $kind, string $relative, string $path, ?int $versionId = null): array
    {
        if ($kind === 'release') {
            throw new InvalidArgumentException('Releases are stored with publishRelease().');
        }
        $key = $this->objectKey($application, $kind, $relative);
        $bytes = $this->client->putFile($key, $path);
        $this->recordFile((int) $application['id'], $versionId, $kind, $key, $bytes, hash_file('sha256', $path) ?: null);

        return ['key' => $key, 'bytes' => $bytes];
    }

    /**
     * Publishes a version's package. A published release can never be replaced: sending the same
     * file again is fine, a different file for the same version is refused.
     */
    public function publishRelease(array $application, string $version, string $packagePath): array
    {
        if (preg_match('/\A[0-9A-Za-z][0-9A-Za-z.+-]{0,39}\z/', $version) !== 1) {
            throw new InvalidArgumentException('That version number is not allowed.');
        }
        $sha = hash_file('sha256', $packagePath);
        if ($sha === false) {
            throw new RuntimeException('The package could not be read.');
        }
        $existing = $this->pdo->prepare('SELECT * FROM application_versions WHERE application_id = :app AND version = :version');
        $existing->execute(['app' => $application['id'], 'version' => $version]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && $row['status'] === 'published') {
            if ($row['package_sha256'] === $sha) {
                return ['key' => (string) $row['package_key'], 'bytes' => (int) $row['package_bytes'], 'already' => true];
            }
            throw new InvalidArgumentException('Version ' . $version . ' is already published and cannot be changed. Raise the version number in appzone.json.');
        }
        $key = $this->objectKey($application, 'release', $version . '/package.app');
        $stored = $this->client->head($key);
        if ($stored !== null) {
            throw new InvalidArgumentException('Version ' . $version . ' is already published and cannot be changed. Raise the version number in appzone.json.');
        }
        $bytes = $this->client->putFile($key, $packagePath, onlyIfNew: true);
        $now = gmdate('Y-m-d H:i:s');
        if (is_array($row)) {
            $this->pdo->prepare(
                "UPDATE application_versions SET status = 'published', package_key = :key, package_bytes = :bytes, package_sha256 = :sha, published_at = :now WHERE id = :id"
            )->execute(['key' => $key, 'bytes' => $bytes, 'sha' => $sha, 'now' => $now, 'id' => $row['id']]);
            $versionId = (int) $row['id'];
        } else {
            $this->pdo->prepare(
                "INSERT INTO application_versions (application_id, version, status, package_key, package_bytes, package_sha256, published_at, created_at)
                 VALUES (:app, :version, 'published', :key, :bytes, :sha, :now, :now)"
            )->execute(['app' => $application['id'], 'version' => $version, 'key' => $key, 'bytes' => $bytes, 'sha' => $sha, 'now' => $now]);
            $versionId = (int) $this->pdo->lastInsertId();
        }
        $this->recordFile((int) $application['id'], $versionId ?: null, 'release', $key, $bytes, $sha);

        return ['key' => $key, 'bytes' => $bytes, 'already' => false];
    }

    /** Keeps the .app package as an immutable release before AppZone installs it; does nothing until the apps bucket is set up. */
    public static function archivePackage(PDO $pdo, string $packageName, int $ownerUserId, string $version, string $packagePath): void
    {
        $service = new self($pdo);
        if (!$service->enabled()) {
            return;
        }
        $application = $service->application($packageName, $ownerUserId);
        $service->publishRelease($application, $version, $packagePath);
    }

    /** Links the app's storage record to its AppZone listing once that exists. */
    public static function linkPackage(PDO $pdo, string $packageName, int $appzoneAppId): void
    {
        try {
            $pdo->prepare('UPDATE applications SET appzone_package_id = :package WHERE folder = :folder')
                ->execute(['package' => $appzoneAppId, 'folder' => $packageName]);
        } catch (\Throwable) {
            // Before the migration runs there is nothing to link.
        }
    }

    /** @return array{applications: int, versions: int, files: int, bytes: int} */
    public function stats(): array
    {
        try {
            return [
                'applications' => (int) $this->pdo->query('SELECT COUNT(*) FROM applications')->fetchColumn(),
                'versions' => (int) $this->pdo->query("SELECT COUNT(*) FROM application_versions WHERE status = 'published'")->fetchColumn(),
                'files' => (int) $this->pdo->query('SELECT COUNT(*) FROM application_files')->fetchColumn(),
                'bytes' => (int) $this->pdo->query('SELECT COALESCE(SUM(bytes), 0) FROM application_files')->fetchColumn(),
            ];
        } catch (\Throwable) {
            return ['applications' => 0, 'versions' => 0, 'files' => 0, 'bytes' => 0];
        }
    }

    private function recordFile(int $applicationId, ?int $versionId, string $kind, string $key, int $bytes, ?string $sha): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare('UPDATE application_files SET bytes = :bytes, sha256 = :sha, version_id = :version, created_at = :now WHERE object_key = :key');
        $update->execute(['bytes' => $bytes, 'sha' => $sha, 'version' => $versionId, 'now' => $now, 'key' => $key]);
        if ($update->rowCount() === 0) {
            $this->pdo->prepare(
                'INSERT INTO application_files (application_id, version_id, kind, object_key, bytes, sha256, created_at)
                 VALUES (:app, :version, :kind, :key, :bytes, :sha, :now)'
            )->execute(['app' => $applicationId, 'version' => $versionId, 'kind' => $kind, 'key' => $key, 'bytes' => $bytes, 'sha' => $sha, 'now' => $now]);
        }
    }
}
