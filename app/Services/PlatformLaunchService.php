<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Migrator;
use App\Support\Env;
use PDO;
use RuntimeException;

final class PlatformLaunchService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly IntegrationConfigService $integrations,
        private readonly ApiSecretCipher $cipher,
        private readonly StorageProvisioner $storage
    ) {
    }

    /**
     * The launch checklist: Claude for the Assistant, Stripe for subscription payments, Resend for email,
     * Cloudflare R2 for User Storage Drives, and published Terms of Service and Privacy Policy. All must be ready to launch.
     *
     * @return list<array{key: string, label: string, ready: bool, detail: string, fix: string, required: bool}>
     */
    public function requirements(): array
    {
        $providers = [];
        foreach ($this->integrations->statuses() as $provider) {
            $providers[$provider['key']] = $provider;
        }

        $requirements = [];
        foreach ([
            'claude' => ['Claude API credentials for Assistant', 'Claude (Anthropic)'],
            'stripe' => ['Stripe subscription payments', 'Stripe'],
            'resend' => ['Resend email (receipts, payout and support emails)', 'Resend'],
        ] as $key => [$label, $name]) {
            $provider = $providers[$key] ?? ['configured' => false, 'verified_at' => null, 'last_test_message' => null];
            $verified = $provider['configured'] && $provider['verified_at'] !== null;
            $requirements[] = [
                'key' => $key,
                'label' => $label,
                'ready' => $verified,
                'detail' => !$provider['configured']
                    ? 'Enter the ' . $name . ' credentials below.'
                    : ($verified
                        ? (string) ($provider['last_test_message'] ?? 'Connection verified.')
                        : 'Save the credentials and select Save & verify.'),
                'fix' => 'Enter the ' . $name . ' credentials in the card below, then select Save & verify. If the test fails, check the key is live and has the right permissions in the ' . $name . ' dashboard.',
                'required' => true,
            ];
        }

        $driver = strtolower(trim((string) Env::get('APP_STORAGE_DRIVER', 'local')));
        $storage = $driver === 'r2' ? $this->storage->readiness($this->pdo) : null;
        $requirements[] = [
            'key' => 'cloudflare_r2',
            'label' => 'Cloudflare R2 for User Storage Drives',
            'ready' => $storage !== null && $storage['ready'],
            'detail' => $storage === null
                ? 'User storage is not using Cloudflare R2 yet (APP_STORAGE_DRIVER is "' . ($driver === '' ? 'local' : $driver) . '").'
                : $storage['detail'],
            'fix' => 'Add R2_ACCOUNT_ID, R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY, and R2_BUCKET to the server .env, run php bin/console storage:check-r2, then set APP_STORAGE_DRIVER=r2. See docs/godaddy-cpanel-deployment.md.',
            'required' => true,
        ];

        $legal = new LegalPageService($this->pdo);
        foreach (['terms' => 'Terms of Service published', 'privacy' => 'Privacy Policy published'] as $page => $label) {
            $published = $legal->isPublished($page);
            $requirements[] = [
                'key' => $page,
                'label' => $label,
                'ready' => $published,
                'detail' => $published ? 'Live at /' . $page . ' and linked from sign-up and the footer.' : 'A starter draft is ready to review and publish.',
                'fix' => 'Go to Settings → Terms & Privacy, read the draft, fill in the [square-bracket] details, and click Publish.',
                'required' => true,
            ];
        }

        return $requirements;
    }

    /**
     * Server health checks shown under the launch checklist. They help spot deployment problems
     * (such as pending migrations) but do not block launch.
     *
     * @return list<array{key: string, label: string, ready: bool, detail: string, fix: string, required: bool}>
     */
    public function serverChecks(): array
    {
        $missingExtensions = [];
        foreach (['pdo', 'mbstring', 'session', 'curl', 'openssl', 'simplexml'] as $extension) {
            if (!extension_loaded($extension)) {
                $missingExtensions[] = 'ext-' . $extension;
            }
        }
        $phpReady = PHP_VERSION_ID >= 80200 && $missingExtensions === [];
        $appUrl = Env::get('APP_URL', '');
        $parsedUrl = is_string($appUrl) ? parse_url($appUrl) : false;
        $urlReady = is_array($parsedUrl)
            && ($parsedUrl['scheme'] ?? '') === 'https'
            && in_array($parsedUrl['host'] ?? '', ['onsloai.com', 'www.onsloai.com'], true);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $driverExtension = match ($driver) {
            'mysql' => 'pdo_mysql',
            'pgsql' => 'pdo_pgsql',
            'sqlite' => 'pdo_sqlite',
            default => '',
        };
        $databaseReady = $driverExtension !== ''
            && extension_loaded($driverExtension)
            && (int) $this->pdo->query('SELECT 1')->fetchColumn() === 1;
        $pendingMigrations = (new Migrator($this->pdo))
            ->pending(dirname(__DIR__, 2) . '/database/migrations');
        $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $publicRoot = realpath(dirname(__DIR__, 2) . '/public');
        $webRootReady = $documentRoot !== false && $documentRoot === $publicRoot;
        $dependenciesReady = is_file(dirname(__DIR__, 2) . '/vendor/autoload.php')
            && is_file(dirname(__DIR__, 2) . '/public/assets/css/bootstrap.min.css')
            && is_file(dirname(__DIR__, 2) . '/public/assets/js/admin.js');
        $requirements = [
            [
                'key' => 'php_runtime',
                'label' => 'PHP runtime and extensions',
                'ready' => $phpReady,
                'detail' => $phpReady
                    ? 'PHP ' . PHP_VERSION . ' and required extensions are available.'
                    : (PHP_VERSION_ID < 80200
                        ? 'PHP 8.2 or newer is required.'
                        : 'Missing extensions: ' . implode(', ', $missingExtensions) . '.'),
                'fix' => 'Use PHP 8.2+ and install the listed extensions (PDO, mbstring, session, cURL, OpenSSL, and SimpleXML). Enable pdo_pgsql for PostgreSQL, pdo_mysql for MySQL/MariaDB, or pdo_sqlite for SQLite. Restart PHP-FPM/web server and run composer install.',
                'required' => true,
            ],
            [
                'key' => 'composer_assets',
                'label' => 'Composer and frontend assets',
                'ready' => $dependenciesReady,
                'detail' => $dependenciesReady ? 'Composer autoload and local app assets are present.' : 'Required application or frontend assets are missing.',
                'fix' => 'From the project root run composer install, npm ci, and npm run build; deploy the generated vendor/ and public/assets/ files.',
                'required' => true,
            ],
            [
                'key' => 'database',
                'label' => 'Database connection',
                'ready' => $databaseReady,
                'detail' => $databaseReady ? 'PDO ' . $driver . ' connection is responding.' : 'The configured PDO database driver or connection is unavailable.',
                'fix' => 'Check DB_CONNECTION and the DB_* values in the server environment. Install the matching PDO driver (pdo_pgsql, pdo_mysql, or pdo_sqlite), then verify the database is reachable.',
                'required' => true,
            ],
            [
                'key' => 'migrations',
                'label' => 'Database migrations',
                'ready' => $pendingMigrations === [],
                'detail' => $pendingMigrations === []
                    ? 'All application migrations are applied.'
                    : count($pendingMigrations) . ' migration(s) are pending: ' . implode(', ', $pendingMigrations) . '.',
                'fix' => 'Back up the database, then run php bin/console migrate from the project root. Refresh this checklist to confirm.',
                'required' => true,
            ],
            [
                'key' => 'web_root',
                'label' => 'Public web root',
                'ready' => $webRootReady,
                'detail' => $webRootReady ? 'The web server document root is public/.' : 'The web server must serve only the public/ directory.',
                'fix' => 'Set the web server document root to the project’s public/ directory and restart the web server. Do not expose app/, database/, vendor/, .env, or var/.',
                'required' => true,
            ],
            [
                'key' => 'app_key',
                'label' => 'Credential encryption key',
                'ready' => $this->cipher->isConfigured(),
                'detail' => $this->cipher->isConfigured() ? 'Configured' : 'Set a 32-byte APP_KEY in the server environment.',
                'fix' => 'Run php bin/console key:generate, set the printed value as APP_KEY in the ignored .env/server environment, and keep a protected backup. Do not change the key after storing provider credentials.',
                'required' => true,
            ],
            [
                'key' => 'app_url',
                'label' => 'Production URL',
                'ready' => $urlReady,
                'detail' => $urlReady ? 'HTTPS production URL configured' : 'Set APP_URL to https://onsloai.com.',
                'fix' => 'Set APP_URL=https://onsloai.com in the server environment and restart the application.',
                'required' => true,
            ],
            [
                'key' => 'secure_cookie',
                'label' => 'Secure session cookies',
                'ready' => Env::bool('SESSION_SECURE_COOKIE'),
                'detail' => Env::bool('SESSION_SECURE_COOKIE') ? 'Enabled' : 'Set SESSION_SECURE_COOKIE=true.',
                'fix' => 'Terminate TLS at the web server/load balancer and set SESSION_SECURE_COOKIE=true in the server environment.',
                'required' => true,
            ],
            [
                'key' => 'debug',
                'label' => 'Debug mode disabled',
                'ready' => !Env::bool('APP_DEBUG'),
                'detail' => !Env::bool('APP_DEBUG') ? 'Disabled' : 'Set APP_DEBUG=false before launch.',
                'fix' => 'Set APP_DEBUG=false in the server environment and restart the application before launch.',
                'required' => true,
            ],
        ];

        foreach ($requirements as &$check) {
            $check['required'] = false;
        }
        unset($check);

        return $requirements;
    }

    public function isLaunchReady(): bool
    {
        foreach ($this->requirements() as $requirement) {
            if ($requirement['required'] && !$requirement['ready']) {
                return false;
            }
        }

        return true;
    }

    public function isLaunched(): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT value_text FROM platform_settings WHERE setting_key = :setting_key'
        );
        $statement->execute(['setting_key' => 'platform_status']);

        return $statement->fetchColumn() === 'launch_ready' && $this->isLaunchReady();
    }

    public function markLaunchReady(): void
    {
        if (!$this->isLaunchReady()) {
            throw new RuntimeException('Complete and verify every launch requirement first.');
        }

        $now = gmdate('Y-m-d H:i:s');
        foreach (['platform_status' => 'launch_ready', 'platform_launched_at' => $now] as $key => $value) {
            $find = $this->pdo->prepare(
                'SELECT 1 FROM platform_settings WHERE setting_key = :setting_key'
            );
            $find->execute(['setting_key' => $key]);
            $exists = $find->fetchColumn() !== false;
            $statement = $this->pdo->prepare(
                'UPDATE platform_settings SET value_text = :value_text, updated_at = :updated_at
                 WHERE setting_key = :setting_key'
            );
            $statement->execute([
                'value_text' => $value,
                'updated_at' => $now,
                'setting_key' => $key,
            ]);
            if (!$exists) {
                $insert = $this->pdo->prepare(
                    'INSERT INTO platform_settings (setting_key, value_text, updated_at)
                     VALUES (:setting_key, :value_text, :updated_at)'
                );
                $insert->execute([
                    'setting_key' => $key,
                    'value_text' => $value,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
