<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Migrator;
use App\Support\Env;
use Closure;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Behind each "Fix" on System Health: first tries to repair the problem itself,
 * then asks Claude for step-by-step directions (with built-in directions as a fallback).
 *
 * It never writes to members on the admin's behalf: unread messages and tickets get directions only.
 */
final class HealthFixService
{
    /** Fixes that change the website: these need the Admin PIN. */
    public const PIN_KEYS = ['offline', 'missing_files', 'migrations', 'app_key'];

    private readonly Closure $ai;

    /**
     * @param null|Closure(string $apiKey, array<string, mixed> $payload): array{status: int, body: string} $ai
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly IntegrationConfigService $integrations,
        private readonly StorageProvisioner $storage,
        private readonly string $projectRoot,
        ?Closure $ai = null
    ) {
        $this->ai = $ai ?? $this->sendToClaude(...);
    }

    public static function needsPin(string $key): bool
    {
        return in_array($key, self::PIN_KEYS, true);
    }

    /**
     * @param array{key: string, title: string, detail: string} $issue
     * @return array{key: string, title: string, fixed: bool, tried: list<string>, result: string, directions: list<string>, directions_by: string, at: string}
     */
    public function fix(array $issue): array
    {
        $tried = [];
        $fixed = false;
        $result = '';

        try {
            [$fixed, $result] = $this->tryAutomaticFix($issue['key'], $tried);
        } catch (Throwable $exception) {
            $tried[] = 'The automatic fix stopped with an error.';
            $result = $this->clean($exception->getMessage());
        }

        $directions = [];
        $by = 'built-in guide';
        if (!$fixed) {
            $ai = $this->aiDirections($issue, $tried, $result);
            if ($ai !== []) {
                $directions = $ai;
                $by = 'Claude';
            } else {
                $directions = $this->builtInDirections($issue['key'], $issue);
            }
        }

        return [
            'key' => $issue['key'],
            'title' => $issue['title'],
            'fixed' => $fixed,
            'tried' => $tried,
            'result' => $result,
            'directions' => $directions,
            'directions_by' => $by,
            'at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param list<string> $tried
     * @return array{0: bool, 1: string}
     */
    private function tryAutomaticFix(string $key, array &$tried): array
    {
        switch ($key) {
            case 'offline':
                $tried[] = 'Turned the website back on.';
                (new SiteStatusService($this->pdo, $this->projectRoot))->setOffline(false);

                return [true, 'The website is back online for everyone.'];

            case 'app_key':
                if ((new ApiSecretCipher())->isConfigured()) {
                    $tried[] = 'Checked APP_KEY: it is already set and valid.';

                    return [true, 'APP_KEY is already set. Nothing to change.'];
                }
                $tried[] = 'Created a new random APP_KEY and saved it in the server .env (a backup copy of .env was made first).';
                \App\Support\AppKey::write($this->projectRoot, 'base64:' . base64_encode(random_bytes(32)));

                return [true, 'APP_KEY is set. You can now save API keys (Settings → API Keys → Save & verify). Don\'t change or delete it later, or saved keys can\'t be read.'];

            case 'migrations':
                $tried[] = 'Ran the waiting database updates (same as php bin/console migrate).';
                $ran = (new Migrator($this->pdo))->migrate($this->projectRoot . '/database/migrations');
                $left = (new Migrator($this->pdo))->pending($this->projectRoot . '/database/migrations');
                if ($left === []) {
                    return [true, count($ran) . ' database update(s) applied. Nothing is waiting now.'];
                }

                return [false, count($left) . ' database update(s) are still waiting after the attempt.'];

            case 'missing_files':
                $site = new SiteStatusService($this->pdo, $this->projectRoot);
                if (!$site->canUpdate()) {
                    $tried[] = 'Checked for a GitHub token to redeploy the site: none is set (GITHUB_DEPLOY_TOKEN).';

                    return [false, 'Can\'t redeploy from here without GITHUB_DEPLOY_TOKEN in the server .env.'];
                }
                $tried[] = 'Started a fresh deploy from GitHub to upload the missing files.';
                $site->startUpdate();

                return [true, 'Redeploy started. Files should be back in 1–3 minutes; refresh System Health then.'];

            case 'stripe':
            case 'assistant':
            case 'email':
                $provider = ['stripe' => 'stripe', 'assistant' => 'claude', 'email' => 'resend'][$key];
                $label = ['stripe' => 'Stripe', 'assistant' => 'Claude', 'email' => 'Resend'][$key];
                try {
                    $credentials = $this->integrations->requiredCredentials($provider);
                } catch (\InvalidArgumentException $exception) {
                    $tried[] = 'Looked for saved ' . $label . ' keys: ' . $exception->getMessage();

                    return [false, 'The ' . $label . ' keys are missing or in the wrong format, so they can\'t be tested.'];
                }
                $tried[] = 'Found saved ' . $label . ' keys and tested them with ' . $label . '.';
                $this->integrations->save($provider, []);
                $test = (new IntegrationVerifier())->verify($provider, $credentials);
                $this->integrations->recordTest($provider, $test['success'], $test['message']);

                return [$test['success'], $this->clean($test['message'])];

            case 'storage':
                $tried[] = 'Re-checked the connection to user storage (Cloudflare R2).';
                $check = $this->storage->readiness($this->pdo);

                return [(bool) $check['ready'], $this->clean((string) $check['detail'])];

            case 'fatal_errors':
                $tried[] = 'Read the latest critical errors from the error log so they can be explained.';

                return [false, 'Code errors can\'t be repaired automatically; see the directions.'];

            case 'messages_unread':
            case 'tickets_waiting':
            case 'tickets_spike':
                $tried[] = 'Replies to members are never sent automatically, so this needs you.';

                return [false, 'Waiting for a reply from you.'];

            default:
                $tried[] = 'There is no safe automatic fix for this one.';

                return [false, 'Needs to be done by hand.'];
        }
    }

    /**
     * @param array{key: string, title: string, detail: string} $issue
     * @param list<string> $tried
     * @return list<string>
     */
    private function aiDirections(array $issue, array $tried, string $result): array
    {
        try {
            $credentials = $this->integrations->credentials('claude');
        } catch (Throwable) {
            return [];
        }
        $apiKey = trim((string) ($credentials['api_key'] ?? ''));
        if ($apiKey === '') {
            return [];
        }

        $context = "Problem: {$issue['title']}\nDetails: {$issue['detail']}\n"
            . 'What was tried automatically: ' . ($tried === [] ? 'nothing' : implode(' ', $tried)) . "\n"
            . "Outcome: {$result}\n";
        if ($issue['key'] === 'fatal_errors') {
            $context .= "Recent PHP fatal errors (secrets removed):\n" . $this->recentErrorLines() . "\n";
        }

        $system = 'You help the non-technical owner of ONSLO AI fix a problem with their website. '
            . 'The site is a PHP 8.2 app hosted on GoDaddy cPanel shared hosting. Code lives on GitHub; every push to main '
            . 'deploys over SSH (rsync) with GitHub Actions ("Deploy to GoDaddy"). Settings and secrets are in a .env file in the '
            . 'site folder (edit it in cPanel File Manager). The admin area has: System Health, Members, Support Tickets, '
            . 'Messenger, Settings (API Keys tab with Stripe/Claude/Resend/Cloudflare R2 key cards and "Save & verify"), '
            . 'and a Terminal page that runs php bin/console commands (migrate, storage:check-r2, ...). '
            . 'Write clear, numbered steps a beginner can follow, naming the exact pages, buttons and menus. '
            . 'Say how to check it worked. Never ask them to paste passwords or keys anywhere except the setting where they belong. '
            . 'Reply with only the steps, one per line, at most 8 steps, no headings.';

        $context = $this->clean($context);

        try {
            $response = ($this->ai)($apiKey, [
                'model' => ClaudeChatService::model(),
                'max_tokens' => 700,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $context]],
            ]);
        } catch (Throwable) {
            return [];
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            return [];
        }
        $data = json_decode($response['body'], true);
        $text = '';
        foreach (is_array($data['content'] ?? null) ? $data['content'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        $steps = [];
        foreach (preg_split('/\R+/', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/^\s*(?:\d+[.)]|[-*•])\s*/u', '', $line));
            if ($line !== '') {
                $steps[] = mb_substr($line, 0, 600);
            }
        }

        return array_slice($steps, 0, 10);
    }

    /** @return list<string> */
    private function builtInDirections(string $key, array $issue): array
    {
        return match ($key) {
            'offline' => [
                'Open Super Admin → System Overview.',
                'In the Website card select Go online and enter your Admin PIN.',
                'Open the site in a private browser window to check visitors see the normal home page.',
            ],
            'app_key' => [
                'In cPanel open Terminal (Advanced → Terminal), go to the site folder (cd public_html), and run: php bin/console key:generate',
                'It prints one line starting with APP_KEY=base64:. Copy the whole line.',
                'In cPanel File Manager, open the site folder, turn on "Show Hidden Files" in Settings, and edit .env.',
                'Paste the line on its own row (replace any empty APP_KEY= line) and save.',
                'Keep a private backup of that line. Never change it later, or saved API keys can\'t be read.',
                'Refresh System Health; this warning should be gone. Then save your API keys in Settings → API Keys.',
            ],
            'missing_files' => [
                'Open GitHub → the onsloai repository → Actions → "Deploy to GoDaddy".',
                'Select Run workflow on the main branch and wait for the green check (about 1 minute).',
                'If it fails, open the failed step: an SSH or "Permission denied" error means the SSH_HOST, SSH_USERNAME or SSH_PRIVATE_KEY secret is wrong, or the key is not Authorized in cPanel → SSH Access (Settings → Secrets and variables → Actions).',
                'To let the Update button do this for you next time, add GITHUB_DEPLOY_TOKEN to the server .env in cPanel File Manager.',
                'Refresh System Health; the missing files issue should be gone.',
            ],
            'migrations' => [
                'Open Super Admin → Terminal.',
                'Type migrate, enter your Admin PIN, and select Run.',
                'Every line should say "Migrated:". If one shows an error, copy the message and check the database settings (DB_*) in the server .env.',
                'Refresh System Health to confirm nothing is waiting.',
            ],
            'storage' => [
                'Open Settings → API Keys → Cloudflare R2 card.',
                'Check the Account ID, Access key ID, Secret access key and Bucket name match the bucket in the Cloudflare dashboard (R2 → your bucket).',
                'Make sure the R2 API token has "Object Read & Write" for that bucket and has not expired; create a new token if unsure.',
                'Select Save & verify. Then in Terminal run storage:check-r2 to test reading and writing.',
                'While R2 is down, members can\'t open or upload files; to switch back temporarily set APP_STORAGE_DRIVER=local in the server .env.',
            ],
            'fatal_errors' => [
                'In cPanel open File Manager and find error_log in the site folder (or cPanel → Metrics → Errors).',
                'Look at the newest lines that start with "PHP Fatal error": they name the file and line number.',
                'If it started after an update, re-run the previous successful deploy in GitHub Actions or ask your developer to fix that file.',
                '"Allowed memory size exhausted" or "Maximum execution time" errors: raise memory_limit or max_execution_time in cPanel → Select PHP Version → Options.',
                'Refresh System Health after 24 hours with no new errors to clear this warning.',
            ],
            'domain_expiring', 'domain_renewal' => [
                'Sign in at godaddy.com and open My Products → Domains → onsloai.com.',
                'Select Renew, choose how many years, and check out.',
                'Turn on Auto-renew and confirm the payment card on file is current, so this doesn\'t happen again.',
                'System Health re-checks the expiry date every 12 hours.',
            ],
            'slow' => [
                'Refresh this page a few times; one slow load can be a busy moment on shared hosting.',
                'If it stays slow, check cPanel → Metrics → Resource Usage for CPU or memory limits being hit.',
                'Make sure cPanel → Select PHP Version uses PHP 8.2 or newer with OPcache turned on.',
                'If the database is large, ask GoDaddy support whether the plan\'s limits are being reached, or upgrade the hosting plan.',
            ],
            'stripe' => [
                'Sign in to dashboard.stripe.com → Developers → API keys. Copy the Secret key and Publishable key (both live or both test).',
                'Developers → Webhooks → Add endpoint: ' . rtrim((string) Env::get('APP_URL', 'https://onsloai.com'), '/') . '/webhooks/stripe, with the events listed on the Stripe card. Copy its Signing secret (whsec_...).',
                'Open Settings → API Keys → Stripe card, paste the three values (or put STRIPE_SECRET_KEY, STRIPE_PUBLISHABLE_KEY, STRIPE_WEBHOOK_SECRET in .env or GitHub secrets).',
                'Select Save & verify and wait for "Verified".',
            ],
            'assistant' => [
                'Sign in to the Claude Console (console.anthropic.com), set up billing, and open API Keys → Create Key. It starts with sk-ant-.',
                'Open Settings → API Keys → Claude (Anthropic) card and paste the key.',
                'Select Save & verify and wait for "Verified".',
                'Open the Assistant and send a test message to confirm it answers.',
            ],
            'messages_unread' => [
                'Open Messenger and read the oldest unread messages first.',
                'Reply to each one, even briefly, so the sender knows it was seen.',
                'Opening a message marks it read; this warning clears once nothing has waited over 24 hours.',
            ],
            'tickets_waiting' => [
                'Open Super Admin → Support Tickets and filter to tickets waiting on you.',
                'Reply to the oldest first; use "Reply & close" when it\'s resolved.',
                'If you\'ll be away, turn on Auto Pilot there so new tickets get an automatic reply.',
            ],
            'tickets_spike' => [
                'Open Super Admin → Support Tickets and read today\'s newest tickets.',
                'Look for a shared cause (same page, same error, payments) and check the Console page for errors at the same times.',
                'Fix the cause, then reply to the affected members; consider a short message on the site while it\'s fixed.',
            ],
            default => [
                'Open the page the Fix link points to and follow the message shown: ' . $issue['detail'],
            ],
        };
    }

    private function recentErrorLines(): string
    {
        $log = (string) ini_get('error_log');
        if ($log === '' || !is_file($log) || !is_readable($log)) {
            return '(error log not readable)';
        }
        $size = (int) filesize($log);
        $handle = fopen($log, 'rb');
        if ($handle === false) {
            return '(error log not readable)';
        }
        fseek($handle, max(0, $size - 65536));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);
        $lines = array_values(array_filter(explode("\n", $tail), static fn (string $l): bool => stripos($l, 'PHP Fatal error') !== false));
        $lines = array_slice($lines, -12);

        return $this->clean(implode("\n", array_map(static fn (string $l): string => mb_substr($l, 0, 400), $lines)));
    }

    /** Removes anything that looks like a secret before it is shown or sent to the AI. */
    private function clean(string $text): string
    {
        $text = (string) preg_replace('/\b(?:sk|rk|pk)_(?:live|test)_[A-Za-z0-9_]+/', '[stripe key]', $text);
        $text = (string) preg_replace('/\bwhsec_[A-Za-z0-9_]+/', '[webhook secret]', $text);
        $text = (string) preg_replace('/\bsk-(?:ant-)?[A-Za-z0-9_\-]{10,}/', '[api key]', $text);
        $text = (string) preg_replace('/((?:password|passwd|pwd|token|secret|key)\s*[=:]\s*)\S+/i', '$1[hidden]', $text);
        $text = (string) preg_replace('#(://[^:/\s]+:)[^@\s]+@#', '$1[hidden]@', $text);

        return mb_substr($text, 0, 4000);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, body: string}
     */
    private function sendToClaude(string $apiKey, array $payload): array
    {
        $request = curl_init('https://api.anthropic.com/v1/messages');
        if ($request === false) {
            throw new RuntimeException('Unable to reach Claude.');
        }
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => [
                'x-api-key: ' . $apiKey,
                'anthropic-version: 2023-06-01',
                'Content-Type: application/json',
            ],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 40,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($request);
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        curl_close($request);
        if (!is_string($body)) {
            throw new RuntimeException('Could not reach Claude.');
        }

        return ['status' => $status, 'body' => $body];
    }
}
