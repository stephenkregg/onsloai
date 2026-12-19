<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Migrator;
use App\Support\Env;
use PDO;

/**
 * Works out the admin System Health light from checks the app can run on itself.
 *
 * Levels, best to worst:
 *   0 dark green  - online and running properly
 *   1 light green - online, but something needs attention (setup missing, messages or tickets waiting over 24h)
 *   2 yellow      - messages or tickets waiting over 48h, slow responses
 *   3 orange      - messages or tickets waiting over 72h, more tickets than usual
 *   4 red         - critical: missing files, pending database updates, storage down, domain about to expire
 *   5 black       - offline (needs an outside monitor; the site cannot report this about itself)
 */
final class SystemHealthService
{
    public const LEVELS = [
        0 => ['key' => 'dark-green', 'label' => 'Running properly', 'summary' => 'Application is online & running properly.'],
        1 => ['key' => 'light-green', 'label' => 'Needs attention', 'summary' => 'Application is online, however some items need your attention.'],
        2 => ['key' => 'yellow', 'label' => 'Warning', 'summary' => 'Application is online, but things are being left waiting.'],
        3 => ['key' => 'orange', 'label' => 'Serious', 'summary' => 'Application is online, but people have been waiting days for a reply.'],
        4 => ['key' => 'red', 'label' => 'Critical', 'summary' => 'Critical problems need fixing now.'],
        5 => ['key' => 'black', 'label' => 'Offline', 'summary' => 'Website is offline. Visitors can\'t use it.'],
    ];

    private const DOMAIN = 'onsloai.com';
    private const SLOW_SECONDS = 2.0;

    public function __construct(
        private readonly PDO $pdo,
        private readonly IntegrationConfigService $integrations,
        private readonly StorageProvisioner $storage,
        private readonly string $projectRoot
    ) {
    }

    /**
     * @return array{level: int, color: string, label: string, summary: string, issues: list<array{level: int, title: string, detail: string, fix_url: string, key: string}>}
     */
    public function report(): array
    {
        $issues = [];
        $add = static function (int $level, string $title, string $detail, string $fixUrl, string $key = 'other') use (&$issues): void {
            $issues[] = ['level' => $level, 'title' => $title, 'detail' => $detail, 'fix_url' => $fixUrl, 'key' => $key];
        };

        // Black: the admin has turned the website off.
        if ((new SiteStatusService($this->pdo, $this->projectRoot))->isOffline()) {
            $add(5, 'Website is offline', 'Visitors see a "back soon" page. Use Go online below to turn it back on.', '/admin?section=overview#website-status', 'offline');
        }

        // Red: missing files the site needs.
        $missing = [];
        foreach (['vendor/autoload.php', 'public/assets/css/app.css', 'public/assets/js/shell.js', 'public/assets/js/admin.js', 'public/assets/images/logo.png'] as $file) {
            if (!is_file($this->projectRoot . '/' . $file)) {
                $missing[] = $file;
            }
        }
        if ($missing !== []) {
            $add(4, 'Website is missing files', 'Missing: ' . implode(', ', $missing) . '. Redeploy the site.', '/admin?section=overview', 'missing_files');
        }

        // Red: no encryption key, so API keys can't be saved and AppZone apps can't open.
        if (!(new ApiSecretCipher())->isConfigured()) {
            $add(4, 'Encryption key (APP_KEY) missing', 'The server .env has no valid APP_KEY, so API keys can\'t be saved and AppZone apps can\'t open. Press Fix to create one.', '/admin?section=overview', 'app_key');
        }

        // Red: database updates waiting (this is what broke signup before).
        $pending = (new Migrator($this->pdo))->pending($this->projectRoot . '/database/migrations');
        if ($pending !== []) {
            $add(4, 'Database update needed', count($pending) . ' database update(s) waiting. In Terminal run: php bin/console migrate', '/admin/settings?tab=launch', 'migrations');
        }

        // Red: user storage not working.
        if (strtolower(trim((string) Env::get('APP_STORAGE_DRIVER', 'local'))) === 'r2') {
            $storage = $this->storage->readiness($this->pdo);
            if (!$storage['ready']) {
                $add(4, 'User storage is not working', $storage['detail'], '/admin/settings?tab=launch', 'storage');
            }
        }

        // Red: recent critical errors in the PHP error log.
        $fatal = $this->recentFatalErrors();
        if ($fatal > 0) {
            $add(4, 'Critical errors', $fatal . ' critical error(s) in the last 24 hours. Check the error log in cPanel.', '/admin?section=overview', 'fatal_errors');
        }

        // Red / yellow: domain renewal.
        $daysLeft = $this->domainDaysLeft();
        if ($daysLeft !== null && $daysLeft <= 14) {
            $add(4, 'Domain needs to be paid', self::DOMAIN . ' expires in ' . max(0, $daysLeft) . ' day(s). Renew it at GoDaddy.', 'https://dcc.godaddy.com/control/portfolio', 'domain_expiring');
        } elseif ($daysLeft !== null && $daysLeft <= 30) {
            $add(2, 'Domain renewal coming up', self::DOMAIN . ' expires in ' . $daysLeft . ' days.', 'https://dcc.godaddy.com/control/portfolio', 'domain_renewal');
        }

        // Yellow: this page itself took too long.
        $started = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $elapsed = microtime(true) - $started;
        if ($elapsed > self::SLOW_SECONDS) {
            $add(2, 'Website is slow', sprintf('This page took %.1f seconds to prepare.', $elapsed), '/admin?section=overview', 'slow');
        }

        // Light green: setup not finished.
        $providers = [];
        foreach ($this->integrations->statuses() as $provider) {
            $providers[$provider['key']] = $provider['configured'] && $provider['verified_at'] !== null;
        }
        if (!($providers['stripe'] ?? false)) {
            $add(1, 'Stripe payments not set up', 'Members can\'t pay for subscriptions until Stripe is set up.', '/admin/settings?tab=launch', 'stripe');
        }
        $claudeSaved = false;
        foreach ($this->integrations->statuses() as $provider) {
            if ($provider['key'] === 'claude') {
                $claudeSaved = $provider['configured'];
            }
        }
        if (!$claudeSaved) {
            $add(1, 'Assistant not set up', 'Add the Claude API key for the Assistant.', '/admin/settings?tab=launch', 'assistant');
        }
        $resendSaved = false;
        foreach ($this->integrations->statuses() as $provider) {
            if ($provider['key'] === 'resend') {
                $resendSaved = $provider['configured'];
            }
        }
        if (!$resendSaved) {
            $add(1, 'Email not set up', 'Team invitations and receipts can\'t be emailed until Resend is set up.', '/admin/settings?tab=launch', 'email');
        }

        // Unread messages sent to admins.
        $oldestUnread = $this->oldestUnreadAdminMessageHours();
        if ($oldestUnread !== null) {
            if ($oldestUnread >= 72) {
                $add(3, 'Messages unread over 72 hours', 'Someone has been waiting more than 3 days for a reply.', '/messenger', 'messages_unread');
            } elseif ($oldestUnread >= 48) {
                $add(2, 'Messages unread over 48 hours', 'Someone has been waiting more than 2 days for a reply.', '/messenger', 'messages_unread');
            } elseif ($oldestUnread >= 24) {
                $add(1, 'Messages unread over 24 hours', 'Someone has been waiting more than a day for a reply.', '/messenger', 'messages_unread');
            }
        }

        // Support tickets waiting for a reply, and unusually many new tickets.
        try {
            $tickets = (new SupportTicketService($this->pdo))->healthStats();
            $waiting = $tickets['oldest_waiting_hours'];
            if ($waiting !== null && $waiting >= 72) {
                $add(3, 'Support tickets waiting over 72 hours', 'A member has waited more than 3 days for a reply.', '/admin?section=tickets', 'tickets_waiting');
            } elseif ($waiting !== null && $waiting >= 48) {
                $add(2, 'Support tickets waiting over 48 hours', 'A member has waited more than 2 days for a reply.', '/admin?section=tickets', 'tickets_waiting');
            } elseif ($waiting !== null && $waiting >= 24) {
                $add(1, 'Support tickets waiting over 24 hours', 'A member has waited more than a day for a reply.', '/admin?section=tickets', 'tickets_waiting');
            }
            if ($tickets['today'] >= 5 && $tickets['today'] > 2 * max(1.0, $tickets['daily_average'])) {
                $add(3, 'More support tickets than usual', $tickets['today'] . ' tickets in the last 24 hours (usually about ' . round($tickets['daily_average'], 1) . ' a day). Something may be wrong.', '/admin?section=tickets', 'tickets_spike');
            }
        } catch (\PDOException) {
            // Support tickets arrive with a database update.
        }

        usort($issues, static fn (array $a, array $b): int => $b['level'] <=> $a['level']);
        $level = $issues === [] ? 0 : $issues[0]['level'];

        return [
            'level' => $level,
            'color' => self::LEVELS[$level]['key'],
            'label' => self::LEVELS[$level]['label'],
            'summary' => self::LEVELS[$level]['summary'],
            'issues' => $issues,
        ];
    }

    private function oldestUnreadAdminMessageHours(): ?float
    {
        $oldest = $this->pdo->query(
            'SELECT MIN(m.created_at) FROM messages m
             JOIN admin_users a ON a.user_id = m.recipient_user_id
             WHERE m.read_at IS NULL'
        )->fetchColumn();
        if (!is_string($oldest) || $oldest === '') {
            return null;
        }
        $time = strtotime($oldest . ' UTC');

        return $time === false ? null : (time() - $time) / 3600;
    }

    private function recentFatalErrors(): int
    {
        $log = (string) ini_get('error_log');
        if ($log === '' || !is_file($log) || !is_readable($log)) {
            return 0;
        }
        $size = filesize($log);
        $handle = fopen($log, 'rb');
        if ($size === false || $handle === false) {
            return 0;
        }
        fseek($handle, max(0, $size - 262144));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        $count = 0;
        $since = time() - 86400;
        foreach (explode("\n", $tail) as $line) {
            if (stripos($line, 'PHP Fatal error') === false
                || preg_match('/^\[([^\]]+)\]/', $line, $match) !== 1) {
                continue;
            }
            $time = strtotime($match[1]);
            if ($time !== false && $time >= $since) {
                $count++;
            }
        }

        return $count;
    }

    /** Days until the domain expires, from the public RDAP registry. Cached for 12 hours. */
    private function domainDaysLeft(): ?int
    {
        $cached = $this->setting('health_domain_expiry');
        $checkedAt = (int) ($this->setting('health_domain_checked_at') ?? 0);
        if ($checkedAt < time() - 43200) {
            $expiry = $this->fetchDomainExpiry();
            $this->saveSetting('health_domain_checked_at', (string) time());
            if ($expiry !== null) {
                $this->saveSetting('health_domain_expiry', $expiry);
                $cached = $expiry;
            }
        }
        if ($cached === null) {
            return null;
        }
        $time = strtotime($cached);

        return $time === false ? null : (int) floor(($time - time()) / 86400);
    }

    private function fetchDomainExpiry(): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $curl = curl_init('https://rdap.verisign.com/com/v1/domain/' . self::DOMAIN);
        if ($curl === false) {
            return null;
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Accept: application/rdap+json'],
        ]);
        $body = curl_exec($curl);
        curl_close($curl);
        $data = is_string($body) ? json_decode($body, true) : null;
        foreach (is_array($data) ? ($data['events'] ?? []) : [] as $event) {
            if (($event['eventAction'] ?? '') === 'expiration' && is_string($event['eventDate'] ?? null)) {
                return $event['eventDate'];
            }
        }

        return null;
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
