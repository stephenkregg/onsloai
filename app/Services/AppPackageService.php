<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use ZipArchive;

/**
 * AppZone .app packages (Package Format 1.0): a ZIP archive renamed to .app with appzone.json in its root.
 * See docs/appzone-developers.md. Validates an upload, stores its files privately, copies the listing
 * pictures to public/uploads/appzone/<name>/ and creates or updates the AppZone listing.
 */
final class AppPackageService
{
    public const MAX_PACKAGE_BYTES = 52428800;      // 50 MB
    public const MAX_UNPACKED_BYTES = 209715200;    // 200 MB
    public const MAX_FILES = 2000;
    public const MAX_GALLERY = 6;

    private const BLOCKED_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps', 'pht', 'cgi', 'pl', 'py', 'pyc', 'rb',
        'sh', 'bash', 'bat', 'cmd', 'com', 'exe', 'dll', 'so', 'dylib', 'jar', 'msi', 'scr', 'ps1', 'vbs', 'asp', 'aspx', 'jsp',
    ];
    private const BLOCKED_NAMES = ['.htaccess', '.htpasswd', '.user.ini', 'web.config', 'php.ini'];

    /** File types the sandboxed runner will serve, and as what. Anything else is sent as a download. */
    public const SERVE_TYPES = [
        'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8', 'map' => 'application/json; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8', 'md' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8',
        'xml' => 'application/xml; charset=utf-8', 'svg' => 'image/svg+xml',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'ico' => 'image/x-icon', 'avif' => 'image/avif', 'bmp' => 'image/bmp',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'pdf' => 'application/pdf', 'wasm' => 'application/wasm',
    ];

    public function __construct(private readonly PDO $pdo, private readonly string $root)
    {
    }

    public static function packageRoot(string $root): string
    {
        $configured = Env::get('APPZONE_PACKAGE_PATH', 'var/appzone-packages');
        $path = str_starts_with($configured, '/') ? $configured : $root . '/' . $configured;

        return rtrim($path, '/');
    }

    /**
     * Check an uploaded .app file. Returns the cleaned manifest plus the archive file list.
     *
     * @return array{manifest: array<string, mixed>, files: array<string, int>, totalBytes: int}
     */
    public function validate(string $path, string $originalName): array
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, ['app', 'zip'], true)) {
            throw new InvalidArgumentException('Upload an .app file (a ZIP archive renamed to .app).');
        }
        $size = filesize($path);
        if ($size === false || $size < 1) {
            throw new InvalidArgumentException('The package is empty.');
        }
        if ($size > self::MAX_PACKAGE_BYTES) {
            throw new InvalidArgumentException('The package is larger than 50 MB.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('Invalid package: this is not a valid ZIP archive.');
        }
        try {
            if ($zip->numFiles > self::MAX_FILES) {
                throw new InvalidArgumentException('The package has more than ' . self::MAX_FILES . ' files.');
            }
            $files = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    throw new InvalidArgumentException('Extraction fails: the archive is damaged.');
                }
                $name = (string) $stat['name'];
                // Junk files that macOS and Windows add to ZIPs are skipped, not rejected.
                if (str_starts_with($name, '__MACOSX/') || in_array(strtolower(basename(rtrim($name, '/'))), ['.ds_store', 'thumbs.db', 'desktop.ini'], true)) {
                    continue;
                }
                if (str_ends_with($name, '/')) {
                    $this->assertSafePath(rtrim($name, '/'));
                    continue;
                }
                $this->assertSafePath($name);
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                    throw new InvalidArgumentException('Links are not allowed in a package: ' . $name);
                }
                $base = strtolower(basename($name));
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (in_array($base, self::BLOCKED_NAMES, true) || in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
                    throw new InvalidArgumentException('Server or executable files are not allowed: ' . $name);
                }
                $total += (int) $stat['size'];
                if ($total > self::MAX_UNPACKED_BYTES) {
                    throw new InvalidArgumentException('The package unpacks to more than 200 MB.');
                }
                $files[$name] = (int) $stat['size'];
            }
            if (!isset($files['appzone.json'])) {
                throw new InvalidArgumentException('Missing manifest: put appzone.json in the root of the archive (not inside a folder).');
            }
            $raw = $zip->getFromName('appzone.json');
            if (!is_string($raw) || strlen($raw) > 65536) {
                throw new InvalidArgumentException('appzone.json could not be read (it must be under 64 KB).');
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                throw new InvalidArgumentException('Invalid JSON in appzone.json: check commas, quotation marks and brackets.');
            }
            $manifest = $this->cleanManifest($data, $files);
            foreach (array_merge([$manifest['icon'], $manifest['mainImage']], $manifest['gallery']) as $image) {
                $head = $zip->getFromName($image, 16);
                if (!is_string($head) || $this->imageExtension($head) === null) {
                    throw new InvalidArgumentException('Missing images: ' . $image . ' must be a real PNG, JPG or WEBP picture.');
                }
            }
        } finally {
            $zip->close();
        }

        return ['manifest' => $manifest, 'files' => $files, 'totalBytes' => $total];
    }

    /**
     * Validate, store and list (or update) an app. Returns the AppZone app id.
     */
    public function install(int $ownerUserId, string $path, string $originalName, bool $private = false): array
    {
        $checked = $this->validate($path, $originalName);
        $manifest = $checked['manifest'];
        // A private upload (My Apps → Upload App) gets its own internal name so it never clashes with AppZone apps.
        $name = $private ? substr($manifest['name'], 0, 48) . '-u' . $ownerUserId : $manifest['name'];

        $existing = $this->pdo->prepare('SELECT app_id, owner_user_id FROM appzone_packages WHERE package_name = :name');
        $existing->execute(['name' => $name]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && (int) $row['owner_user_id'] !== $ownerUserId) {
            throw new InvalidArgumentException('Another developer already uses the app name "' . $name . '". Choose a different "name" in appzone.json.');
        }

        // Keep the package in the apps bucket as an immutable release (refuses a changed file for a published version).
        AppStorageService::archivePackage($this->pdo, $name, $ownerUserId, (string) $manifest['version'], $path);

        // Unpack into a fresh folder, then swap it in.
        $packageRoot = self::packageRoot($this->root);
        if (!is_dir($packageRoot) && !mkdir($packageRoot, 0750, true) && !is_dir($packageRoot)) {
            throw new RuntimeException('AppZone package storage is not available.');
        }
        $target = $packageRoot . '/' . $name;
        $staging = $packageRoot . '/.' . $name . '-' . bin2hex(random_bytes(6));
        mkdir($staging, 0750, true);
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('Invalid package: this is not a valid ZIP archive.');
        }
        try {
            foreach (array_keys($checked['files']) as $file) {
                $destination = $staging . '/' . $file;
                $dir = dirname($destination);
                if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                    throw new RuntimeException('Could not unpack ' . $file);
                }
                $in = $zip->getStream($file);
                $out = fopen($destination, 'xb');
                if ($in === false || $out === false) {
                    throw new RuntimeException('Could not unpack ' . $file);
                }
                $written = stream_copy_to_stream($in, $out, $checked['files'][$file] + 1);
                fclose($in);
                fclose($out);
                if ($written !== $checked['files'][$file]) {
                    throw new InvalidArgumentException('Extraction fails: ' . $file . ' is damaged.');
                }
            }
        } catch (\Throwable $exception) {
            $zip->close();
            self::removeTree($staging);
            throw $exception;
        }
        $zip->close();

        // Listing pictures go to public/uploads/appzone/<name>/
        $publicDir = $this->root . '/public/uploads/appzone/' . $name;
        $publicStaging = $publicDir . '.new-' . bin2hex(random_bytes(4));
        mkdir($publicStaging, 0755, true);
        $version = preg_replace('/[^0-9A-Za-z]+/', '-', $manifest['version']);
        $copyImage = function (string $source, string $baseName) use ($staging, $publicStaging, $name, $version): string {
            $head = (string) file_get_contents($staging . '/' . $source, false, null, 0, 16);
            $ext = $this->imageExtension($head) ?? 'png';
            copy($staging . '/' . $source, $publicStaging . '/' . $baseName . '.' . $ext);

            return '/uploads/appzone/' . $name . '/' . $baseName . '.' . $ext . '?v=' . $version;
        };
        $iconUrl = $copyImage($manifest['icon'], 'icon');
        $mainUrl = $copyImage($manifest['mainImage'], 'main');
        $galleryUrls = [];
        foreach ($manifest['gallery'] as $index => $image) {
            $galleryUrls[] = $copyImage($image, 'gallery-' . ($index + 1));
        }

        $now = gmdate('Y-m-d H:i:s');
        $description = $manifest['category'] . ' · ' . $manifest['description'];
        $this->pdo->beginTransaction();
        try {
            if (is_array($row)) {
                $appId = (int) $row['app_id'];
                $this->pdo->prepare(
                    'UPDATE appzone_items SET name = :name, description = :description, image_path = :image_path,
                     price_cents = :price_cents, updated_at = :updated_at WHERE id = :id'
                )->execute([
                    'name' => $manifest['displayName'], 'description' => $description, 'image_path' => $mainUrl,
                    'price_cents' => $private ? 0 : $manifest['monthlyCents'], 'updated_at' => $now, 'id' => $appId,
                ]);
            } else {
                $sql = 'INSERT INTO appzone_items (name, description, launch_url, image_path, price_cents, is_published, owner_user_id, is_premium, created_at, updated_at)
                        VALUES (:name, :description, :launch_url, :image_path, :price_cents, ' . ($private ? '0' : '1') . ', :owner_user_id, 0, :created_at, :updated_at)';
                if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                    $sql .= ' RETURNING id';
                }
                $insert = $this->pdo->prepare($sql);
                $insert->execute([
                    'name' => $manifest['displayName'], 'description' => $description, 'launch_url' => '/appzone/app',
                    'image_path' => $mainUrl, 'price_cents' => $private ? 0 : $manifest['monthlyCents'], 'owner_user_id' => $ownerUserId,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $appId = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? (int) $insert->fetchColumn() : (int) $this->pdo->lastInsertId();
                $this->pdo->prepare('UPDATE appzone_items SET launch_url = :url WHERE id = :id')
                    ->execute(['url' => '/appzone/app?app=' . $appId, 'id' => $appId]);
            }
            $values = [
                'version' => $manifest['version'], 'category' => $manifest['category'], 'entry_path' => $manifest['entry'],
                'icon_path' => $iconUrl, 'gallery_json' => json_encode(array_merge([$mainUrl], $galleryUrls), JSON_THROW_ON_ERROR),
                'is_free' => $manifest['free'] ? 1 : 0, 'yearly_price_cents' => $manifest['yearlyCents'],
                'developer_name' => $manifest['developer']['name'], 'developer_website' => $manifest['developer']['website'],
                'developer_email' => $manifest['developer']['email'], 'copyright_text' => $manifest['copyright'],
                'create_menu_link' => $manifest['createMenuLink'] ? 1 : 0, 'window_mode' => $manifest['window'],
                'documentation_path' => $manifest['documentation'], 'terms_path' => $manifest['terms'], 'privacy_path' => $manifest['privacy'],
                'manifest_json' => json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'file_count' => count($checked['files']), 'total_bytes' => $checked['totalBytes'], 'updated_at' => $now,
            ];
            if (is_array($row)) {
                $set = implode(', ', array_map(static fn (string $key): string => $key . ' = :' . $key, array_keys($values)));
                $this->pdo->prepare('UPDATE appzone_packages SET ' . $set . ' WHERE app_id = :app_id')
                    ->execute($values + ['app_id' => $appId]);
            } else {
                $values += ['app_id' => $appId, 'owner_user_id' => $ownerUserId, 'package_name' => $name, 'created_at' => $now];
                $this->pdo->prepare(
                    'INSERT INTO appzone_packages (' . implode(', ', array_keys($values)) . ') VALUES (:' . implode(', :', array_keys($values)) . ')'
                )->execute($values);
            }
            $this->pdo->commit();
            AppStorageService::linkPackage($this->pdo, $name, $appId);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            self::removeTree($staging);
            self::removeTree($publicStaging);
            throw $exception;
        }

        // Swap the new files in.
        $old = $target . '.old-' . bin2hex(random_bytes(4));
        if (is_dir($target)) {
            rename($target, $old);
        }
        rename($staging, $target);
        self::removeTree($old);
        $oldPublic = $publicDir . '.old-' . bin2hex(random_bytes(4));
        if (is_dir($publicDir)) {
            rename($publicDir, $oldPublic);
        }
        rename($publicStaging, $publicDir);
        self::removeTree($oldPublic);

        if ($private) {
            $install = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? $this->pdo->prepare('INSERT IGNORE INTO appzone_installs (app_id, user_id, installed_at) VALUES (:app_id, :user_id, :installed_at)')
                : $this->pdo->prepare('INSERT INTO appzone_installs (app_id, user_id, installed_at) VALUES (:app_id, :user_id, :installed_at) ON CONFLICT (app_id, user_id) DO NOTHING');
            $install->execute(['app_id' => $appId, 'user_id' => $ownerUserId, 'installed_at' => $now]);
            self::addMenuLinkAfterInstall($this->pdo, $ownerUserId, $appId);
        }

        return ['appId' => $appId, 'name' => $manifest['displayName'], 'version' => $manifest['version'], 'updated' => is_array($row)];
    }

    /** After someone installs a packaged app whose manifest says "createMenuLink": true, add it to their menu. */
    public static function addMenuLinkAfterInstall(PDO $pdo, int $userId, int $appId): void
    {
        try {
            $statement = $pdo->prepare(
                'SELECT p.create_menu_link, i.name, i.launch_url FROM appzone_packages p JOIN appzone_items i ON i.id = p.app_id WHERE p.app_id = :app_id'
            );
            $statement->execute(['app_id' => $appId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || (int) $row['create_menu_link'] !== 1) {
                return;
            }
            $navigation = new NavigationService($pdo);
            foreach ($navigation->menuLinks($userId) as $link) {
                if ($link['url'] === $row['launch_url']) {
                    return;
                }
            }
            $navigation->saveMenuLink($userId, null, mb_substr((string) $row['name'], 0, 40), (string) $row['launch_url'], 'app', 'blue');
        } catch (\Throwable) {
            // A missing menu link never blocks an install.
        }
    }

    /** @return array<string, mixed>|null package details for one app */
    public function packageForApp(int $appId): ?array
    {
        try {
            $statement = $this->pdo->prepare('SELECT * FROM appzone_packages WHERE app_id = :app_id');
            $statement->execute(['app_id' => $appId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return null;
        }

        return is_array($row) ? $row : null;
    }

    /** Safe absolute path of one file inside an installed package, or null. */
    public function packageFile(string $packageName, string $relative): ?string
    {
        try {
            $this->assertSafePath($relative);
        } catch (InvalidArgumentException) {
            return null;
        }
        $base = realpath(self::packageRoot($this->root) . '/' . $packageName);
        $file = $base === false ? false : realpath($base . '/' . $relative);
        if ($base === false || $file === false || !is_file($file) || !str_starts_with($file, $base . '/')) {
            return null;
        }

        return $file;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, int> $files
     * @return array<string, mixed>
     */
    private function cleanManifest(array $data, array $files): array
    {
        $text = static function (array $source, string $key, int $min, int $max, string $label) {
            $value = $source[$key] ?? null;
            if (!is_string($value) || mb_strlen(trim($value)) < $min || mb_strlen(trim($value)) > $max) {
                throw new InvalidArgumentException('appzone.json: "' . $label . '" is required (' . $min . ' to ' . $max . ' characters).');
            }

            return trim($value);
        };
        $file = function (array $source, string $key, string $label) use ($files): string {
            $value = $source[$key] ?? null;
            if (!is_string($value) || $value === '') {
                throw new InvalidArgumentException('appzone.json: "' . $label . '" is required.');
            }
            $value = ltrim(str_replace('\\', '/', $value), './');
            $this->assertSafePath($value);
            if (!isset($files[$value])) {
                throw new InvalidArgumentException('The file named in "' . $label . '" was not found in the package: ' . $value);
            }

            return $value;
        };
        if (($data['format'] ?? null) !== 'appzone') {
            throw new InvalidArgumentException('appzone.json: "format" must be "appzone".');
        }
        if (!in_array((string) ($data['formatVersion'] ?? ''), ['1', '1.0'], true)) {
            throw new InvalidArgumentException('appzone.json: "formatVersion" must be "1.0".');
        }
        $name = $text($data, 'name', 3, 60, 'name');
        if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $name) !== 1) {
            throw new InvalidArgumentException('appzone.json: "name" must use lowercase letters, numbers and dashes, like "my-first-app".');
        }
        $version = $text($data, 'version', 1, 40, 'version');
        if (preg_match('/\A\d+(?:\.\d+){0,3}(?:-[0-9A-Za-z.]+)?\z/', $version) !== 1) {
            throw new InvalidArgumentException('appzone.json: "version" must look like 1.0.0.');
        }
        if (($data['type'] ?? null) !== 'web') {
            throw new InvalidArgumentException('Unsupported application type: only "web" apps run in AppZone today.');
        }
        $entry = $file($data, 'entry', 'entry');
        if (!in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), ['html', 'htm'], true)) {
            throw new InvalidArgumentException('appzone.json: "entry" must be an .html page.');
        }
        $gallery = $data['gallery'] ?? null;
        if (!is_array($gallery) || $gallery === [] || count($gallery) > self::MAX_GALLERY) {
            throw new InvalidArgumentException('appzone.json: "gallery" needs 1 to 6 image paths.');
        }
        $galleryPaths = [];
        foreach (array_values($gallery) as $index => $image) {
            $galleryPaths[] = $file(['g' => $image], 'g', 'gallery[' . $index . ']');
        }
        $pricing = is_array($data['pricing'] ?? null) ? $data['pricing'] : [];
        if (!is_bool($pricing['free'] ?? null)) {
            throw new InvalidArgumentException('appzone.json: "pricing.free" must be true or false.');
        }
        $money = static function (mixed $value, string $label): ?int {
            if ($value === null || $value === '') {
                return null;
            }
            $value = is_int($value) || is_float($value) ? (string) $value : $value;
            if (!is_string($value) || preg_match('/\A\d{1,5}(?:\.\d{1,2})?\z/', trim($value)) !== 1) {
                throw new InvalidArgumentException('appzone.json: "' . $label . '" must be a price like "4.99".');
            }

            return (int) round((float) $value * 100);
        };
        $monthly = $money($pricing['monthly'] ?? null, 'pricing.monthly');
        $yearly = $money($pricing['yearly'] ?? null, 'pricing.yearly');
        if ($pricing['free'] === true && (($monthly ?? 0) > 0 || ($yearly ?? 0) > 0)) {
            throw new InvalidArgumentException('appzone.json: a free app cannot have a monthly or yearly price.');
        }
        if ($pricing['free'] === false && ($monthly === null || $monthly < 1)) {
            throw new InvalidArgumentException('appzone.json: a paid app needs "pricing.monthly" above 0.');
        }
        $developer = is_array($data['developer'] ?? null) ? $data['developer'] : [];
        $developerName = $text($developer, 'name', 2, 120, 'developer.name');
        $website = $text($developer, 'website', 10, 255, 'developer.website');
        if (!str_starts_with($website, 'https://') || filter_var($website, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('appzone.json: "developer.website" must be a full https:// address.');
        }
        $email = $text($developer, 'email', 6, 255, 'developer.email');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('appzone.json: "developer.email" must be a valid email address.');
        }
        if (!is_bool($data['createMenuLink'] ?? null)) {
            throw new InvalidArgumentException('appzone.json: "createMenuLink" must be true or false.');
        }
        $window = $data['window'] ?? null;
        if (!in_array($window, [1, 2, 3, '1', '2', '3'], true)) {
            throw new InvalidArgumentException('appzone.json: "window" must be 1, 2 or 3.');
        }
        if (($data['permissions'] ?? []) !== []) {
            throw new InvalidArgumentException('appzone.json: "permissions" must be empty ([]). Permissions are not available yet.');
        }
        $category = isset($data['category']) ? $text($data, 'category', 2, 60, 'category') : 'Productivity';

        return [
            'format' => 'appzone',
            'formatVersion' => '1.0',
            'name' => $name,
            'displayName' => $text($data, 'displayName', 2, 60, 'displayName'),
            'version' => $version,
            'description' => $text($data, 'description', 20, 2000, 'description'),
            'category' => $category,
            'type' => 'web',
            'entry' => $entry,
            'icon' => $file($data, 'icon', 'icon'),
            'mainImage' => $file($data, 'mainImage', 'mainImage'),
            'gallery' => $galleryPaths,
            'free' => $pricing['free'],
            'monthlyCents' => $pricing['free'] ? 0 : (int) $monthly,
            'yearlyCents' => $pricing['free'] ? null : $yearly,
            'developer' => ['name' => $developerName, 'website' => $website, 'email' => $email],
            'copyright' => $this->copyright($text($data, 'copyright', 4, 160, 'copyright')),
            'createMenuLink' => $data['createMenuLink'],
            'window' => (int) $window,
            'documentation' => $file($data, 'documentation', 'documentation'),
            'terms' => $file($data, 'terms', 'terms'),
            'privacy' => $file($data, 'privacy', 'privacy'),
        ];
    }

    private function copyright(string $value): string
    {
        if (preg_match('/\b(19|20)\d{2}\b/', $value) !== 1) {
            throw new InvalidArgumentException('appzone.json: "copyright" must include the year, like "2026 Your Company".');
        }

        return $value;
    }

    private function assertSafePath(string $path): void
    {
        if ($path === '' || strlen($path) > 255 || str_starts_with($path, '/') || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F:*?"<>|]/', $path) === 1) {
            throw new InvalidArgumentException('Unsafe path in package: ' . $path);
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || ($part[0] === '.' && $part !== '.well-known')) {
                throw new InvalidArgumentException('Unsafe or hidden path in package: ' . $path);
            }
        }
    }

    private function imageExtension(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'png',
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpg',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
    }

    public static function removeTree(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
