<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * The Admin Terminal. It runs only the website's own commands (the same ones as php bin/console),
 * never arbitrary server commands. Commands that change data need the Admin PIN, and every run is logged.
 */
final class AdminTerminalService
{
    /** command => [needs PIN, description] */
    public const COMMANDS = [
        'help' => [false, 'List the commands you can run here'],
        'clear' => [false, 'Clear the screen'],
        'status' => [false, 'Show PHP, database, storage, and update status'],
        'migrate:status' => [false, 'List database updates that are waiting'],
        'migrate' => [true, 'Apply waiting database updates'],
        'db:tables' => [false, 'Show every database table and how many rows it has'],
        'users:list' => [false, 'Newest members, or search: users:list sam'],
        'users:find' => [false, 'Everything about one member: users:find name@example.com'],
        'users:verify-email' => [true, 'Mark a member\'s email as confirmed: users:verify-email name@example.com'],
        'users:reset-2fa' => [true, 'Turn off two-step sign-in for a locked-out member: users:reset-2fa name@example.com'],
        'users:sign-out' => [true, 'Sign a member out on every device: users:sign-out name@example.com'],
        'users:developer' => [true, 'Give or remove the Developer role: users:developer name@example.com on|off'],
        'security:events' => [false, 'Latest security events: security:events 30'],
        'logs:errors' => [false, 'Last lines of the PHP error log: logs:errors 50'],
        'site:offline' => [true, 'Show visitors the "back soon" page (admins can still use the site)'],
        'site:online' => [true, 'Open the site to everyone again'],
        'mail:test' => [true, 'Send a test email: mail:test name@example.com'],
        'usage:sweep' => [true, 'Check storage and AI limits for every member now'],
        'assistant:usage' => [false, 'AI tokens used this month, busiest members first'],
        'storage:usage' => [false, 'Storage used by the busiest members'],
        'storage:recount' => [true, 'Count the files on every drive in R2'],
        'storage:start-fresh' => [true, 'Give every drive empty folders in R2 and reset space used'],
        'storage:check-r2' => [false, 'Check the Cloudflare R2 settings'],
        'storage:test-r2' => [false, 'Test both R2 buckets for real (write, read, list, signed link, copy, delete)'],
        'storage:move-buckets' => [true, 'Copy files from the old R2 bucket to the storage bucket, checking each copy'],
        'storage:copy-to-r2' => [true, 'Copy files into R2 (add --dry-run to only preview, --folders-only for empty folders)'],
        'demo:seed' => [true, 'Add demo users, e.g. demo:seed 100'],
    ];

    public function __construct(private readonly PDO $pdo, private readonly string $root)
    {
    }

    /** @return list<string> */
    public function parse(string $line): array
    {
        $line = trim($line);
        if ($line === '' || strlen($line) > 200) {
            throw new \InvalidArgumentException('Type a command, for example: help');
        }
        $parts = preg_split('/\s+/', $line) ?: [];
        if (($parts[0] ?? '') === 'php' && ($parts[1] ?? '') === 'bin/console') {
            $parts = array_slice($parts, 2);
        }
        foreach ($parts as $part) {
            if (preg_match('/\A[A-Za-z0-9:_\-.@+]+\z/', $part) !== 1) {
                throw new \InvalidArgumentException('Only letters, numbers, and : _ - . @ + are allowed in commands.');
            }
        }
        if ($parts === [] || !array_key_exists($parts[0], self::COMMANDS)) {
            throw new \InvalidArgumentException('Unknown command "' . ($parts[0] ?? '') . '". Type help to see what you can run.');
        }

        return array_values($parts);
    }

    /** @param list<string> $parts */
    public function needsPin(array $parts): bool
    {
        if ($parts[0] === 'storage:copy-to-r2' && in_array('--dry-run', $parts, true)) {
            return false;
        }

        return self::COMMANDS[$parts[0]][0];
    }

    /**
     * @param list<string> $parts
     * @return array{output: string, code: int}
     */
    public function run(array $parts): array
    {
        if ($parts[0] === 'help') {
            $lines = ['Commands you can run here:'];
            foreach (self::COMMANDS as $name => [$pin, $description]) {
                $lines[] = '  ' . str_pad($name, 22) . $description . ($pin ? '  [PIN]' : '');
            }
            $lines[] = '';
            $lines[] = 'Tips: press ↑ / ↓ for earlier commands, Tab to finish a command name.';
            $lines[] = 'For anything else, use Terminal in cPanel.';

            return ['output' => implode("\n", $lines) . "\n", 'code' => 0];
        }
        if ($parts[0] === 'status') {
            return ['output' => $this->status(), 'code' => 0];
        }
        $own = $this->ownCommand($parts);
        if ($own !== null) {
            return $own;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(600);
        }
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        $in = fopen('php://memory', 'r');
        $commands = require $this->root . '/app/Console/commands.php';
        try {
            $code = (int) $commands(['bin/console', ...$parts], $out, $err, $in, $this->pdo, $this->root);
        } catch (\Throwable $exception) {
            fwrite($err, 'Error: ' . $exception->getMessage() . "\n");
            $code = 1;
        }
        rewind($out);
        rewind($err);
        $output = (string) stream_get_contents($out) . (string) stream_get_contents($err);
        fclose($out);
        fclose($err);
        fclose($in);

        return ['output' => $output === '' ? "(no output)\n" : $output, 'code' => $code];
    }

    /** Commands that run here rather than in bin/console. @param list<string> $parts */
    private function ownCommand(array $parts): ?array
    {
        $arg = $parts[1] ?? '';
        $number = static fn (string $value, int $default, int $max): int => ctype_digit($value) ? max(1, min($max, (int) $value)) : $default;
        $table = static function (array $rows, array $columns): string {
            if ($rows === []) {
                return "(nothing found)\n";
            }
            $widths = [];
            foreach ($columns as $key => $label) {
                $widths[$key] = max(mb_strlen($label), ...array_map(static fn (array $row): int => min(40, mb_strlen((string) ($row[$key] ?? ''))), $rows));
            }
            $line = static fn (array $values): string => rtrim(implode('  ', array_map(static fn ($key) => str_pad(mb_substr((string) ($values[$key] ?? ''), 0, 40), $widths[$key] + (strlen((string) ($values[$key] ?? '')) - mb_strlen((string) ($values[$key] ?? '')))), array_keys($columns))));
            $out = [$line($columns), $line(array_map(static fn (int $w): string => str_repeat('-', $w), $widths))];
            foreach ($rows as $row) {
                $out[] = $line($row);
            }

            return implode("\n", $out) . "\n";
        };
        $member = function (string $email): array {
            $statement = $this->pdo->prepare('SELECT * FROM users WHERE LOWER(email) = :email');
            $statement->execute(['email' => mb_strtolower($email)]);
            $user = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($user)) {
                throw new \InvalidArgumentException('No member uses ' . ($email === '' ? 'that email' : $email) . '.');
            }

            return $user;
        };
        $done = static fn (string $text): array => ['output' => $text . "\n", 'code' => 0];

        switch ($parts[0]) {
            case 'migrate:status':
                $pending = (new \App\Database\Migrator($this->pdo))->pending($this->root . '/database/migrations');

                return $done($pending === [] ? 'Database is up to date.' : "Waiting:\n  " . implode("\n  ", array_map('basename', $pending)) . "\nRun: migrate");
            case 'db:tables':
                $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                $names = match ($driver) {
                    'sqlite' => $this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN),
                    'mysql' => $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),
                    default => $this->pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename")->fetchAll(PDO::FETCH_COLUMN),
                };
                sort($names);
                $rows = [];
                foreach ($names as $name) {
                    if (preg_match('/\A[A-Za-z0-9_]+\z/', (string) $name) === 1) {
                        $rows[] = ['table' => $name, 'rows' => number_format((int) $this->pdo->query('SELECT COUNT(*) FROM ' . $name)->fetchColumn())];
                    }
                }

                return ['output' => $table($rows, ['table' => 'Table', 'rows' => 'Rows']), 'code' => 0];
            case 'users:list':
                $sql = 'SELECT u.user_id, u.first_name, u.last_name, u.email, u.created_at, COALESCE(m.plan_key, \'-\') AS plan FROM users u LEFT JOIN memberships m ON m.user_id = u.id';
                $params = [];
                if ($arg !== '') {
                    $sql .= ' WHERE LOWER(u.email) LIKE :q OR LOWER(u.first_name) LIKE :q2 OR LOWER(u.last_name) LIKE :q3 OR u.user_id = :id';
                    $like = '%' . mb_strtolower($arg) . '%';
                    $params = ['q' => $like, 'q2' => $like, 'q3' => $like, 'id' => $arg];
                }
                $statement = $this->pdo->prepare($sql . ' ORDER BY u.id DESC LIMIT 25');
                $statement->execute($params);
                $rows = array_map(static fn (array $r): array => ['id' => $r['user_id'], 'name' => trim($r['first_name'] . ' ' . $r['last_name']), 'email' => $r['email'], 'plan' => $r['plan'], 'joined' => substr((string) $r['created_at'], 0, 10)], $statement->fetchAll(PDO::FETCH_ASSOC));

                return ['output' => $table($rows, ['id' => 'User ID', 'name' => 'Name', 'email' => 'Email', 'plan' => 'Plan', 'joined' => 'Joined']), 'code' => 0];
            case 'users:find':
                $user = $member($arg);
                $plan = $this->pdo->prepare('SELECT plan_key, status, billing_period FROM memberships WHERE user_id = :id');
                $plan->execute(['id' => $user['id']]);
                $membership = $plan->fetch(PDO::FETCH_ASSOC) ?: [];
                $usage = (new UsageLimitService($this->pdo))->status((int) $user['id']);
                $twoFactor = (new TwoFactorService($this->pdo))->isEnabled((int) $user['id']);
                $roles = (new RoleService($this->pdo))->rolesFor((int) $user['id']);

                return $done(implode("\n", [
                    'Name             ' . trim($user['first_name'] . ' ' . $user['last_name']),
                    'Email            ' . $user['email'] . (($user['email_verified_at'] ?? null) ? ' (confirmed)' : ' (not confirmed)'),
                    'User ID          ' . $user['user_id'],
                    'Joined           ' . $user['created_at'],
                    'Plan             ' . ($membership['plan_key'] ?? '-') . ' (' . ($membership['status'] ?? '-') . ', ' . ($membership['billing_period'] ?? 'monthly') . ')',
                    'Roles            ' . ($roles === [] ? 'member' : implode(', ', $roles)),
                    'Two-step sign-in ' . ($twoFactor ? 'on' : 'off'),
                    'Storage used     ' . ($usage['storage'] ?? '?') . '%',
                    'AI tokens used   ' . ($usage['tokens'] ?? '?') . '%',
                ]));
            case 'users:verify-email':
                $user = $member($arg);
                $this->pdo->prepare('UPDATE users SET email_verified_at = :now WHERE id = :id')->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $user['id']]);

                return $done($user['email'] . ' is now confirmed.');
            case 'users:reset-2fa':
                $user = $member($arg);
                (new TwoFactorService($this->pdo))->disable((int) $user['id']);
                (new SecurityEventService($this->pdo))->log((int) $user['id'], 'two_factor_reset_by_admin');

                return $done('Two-step sign-in is off for ' . $user['email'] . '. They can turn it on again in Account → Security.');
            case 'users:sign-out':
                $user = $member($arg);
                $count = (new SessionService($this->pdo))->revokeAll((int) $user['id'], false);

                return $done('Signed ' . $user['email'] . ' out of ' . $count . ' session' . ($count === 1 ? '' : 's') . '.');
            case 'users:developer':
                $user = $member($arg);
                $on = ($parts[2] ?? '') === 'on';
                if (!in_array($parts[2] ?? '', ['on', 'off'], true)) {
                    throw new \InvalidArgumentException('Add on or off, for example: users:developer name@example.com on');
                }
                $roles = new RoleService($this->pdo);
                $on ? $roles->grant((int) $user['id'], 'developer', null) : $roles->revoke((int) $user['id'], 'developer');

                return $done($user['email'] . ($on ? ' is now a Developer.' : ' is no longer a Developer.'));
            case 'security:events':
                $statement = $this->pdo->query('SELECT e.created_at, e.event_type, COALESCE(u.email, \'-\') AS email, e.detail FROM security_events e LEFT JOIN users u ON u.id = e.user_id ORDER BY e.id DESC LIMIT ' . $number($arg, 20, 200));
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

                return ['output' => $table($rows, ['created_at' => 'When (UTC)', 'event_type' => 'Event', 'email' => 'Member', 'detail' => 'Detail']), 'code' => 0];
            case 'logs:errors':
                $log = (string) ini_get('error_log');
                $candidates = array_filter([$log, $this->root . '/var/log/php-error.log', $this->root . '/public/error_log', $this->root . '/error_log']);
                foreach ($candidates as $file) {
                    if (is_file($file) && is_readable($file)) {
                        $size = filesize($file);
                        $handle = fopen($file, 'rb');
                        fseek($handle, max(0, (int) $size - 200000));
                        $lines = preg_split('/\R/', trim((string) stream_get_contents($handle))) ?: [];
                        fclose($handle);

                        return $done(basename($file) . ":\n" . implode("\n", array_slice($lines, -$number($arg, 30, 300))));
                    }
                }

                return $done('No PHP error log was found. In cPanel, Metrics → Errors shows recent errors.');
            case 'site:offline':
            case 'site:online':
                (new SiteStatusService($this->pdo, $this->root))->setOffline($parts[0] === 'site:offline');

                return $done($parts[0] === 'site:offline' ? 'The site is offline for visitors. Admins can still sign in. Run site:online to open it again.' : 'The site is open to everyone.');
            case 'mail:test':
                if (filter_var($arg, FILTER_VALIDATE_EMAIL) === false) {
                    throw new \InvalidArgumentException('Add an email address: mail:test name@example.com');
                }
                $result = (new MailService($this->pdo))->send($arg, 'ONSLO test email', "This is a test email from the ONSLO Admin Terminal.\nSent " . gmdate('Y-m-d H:i') . ' UTC.');

                return $done('Sent to ' . $arg . ($result !== '' ? ' (' . $result . ')' : '') . '. Check the inbox and spam folder.');
            case 'assistant:usage':
                $rows = $this->pdo->query('SELECT u.email, b.budget_tokens, b.spent_tokens, b.purchased_tokens FROM ai_budgets b JOIN users u ON u.id = b.user_id ORDER BY b.spent_tokens DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
                $total = (int) $this->pdo->query('SELECT COALESCE(SUM(spent_tokens), 0) FROM ai_budgets')->fetchColumn();

                return ['output' => 'All members this month: ' . number_format($total) . " tokens\n\n" . $table(array_map(static fn (array $r): array => ['email' => $r['email'], 'used' => number_format((int) $r['spent_tokens']), 'allowance' => number_format((int) $r['budget_tokens']), 'bought' => number_format((int) $r['purchased_tokens'])], $rows), ['email' => 'Member', 'used' => 'Used', 'allowance' => 'Monthly', 'bought' => 'Bought']), 'code' => 0];
            case 'storage:usage':
                $rows = $this->pdo->query('SELECT u.email, s.used_bytes, s.quota_bytes FROM storage_accounts s JOIN users u ON u.id = s.user_id ORDER BY s.used_bytes DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
                $gb = static fn ($bytes): string => number_format(((int) $bytes) / 1073741824, 2) . ' GB';

                return ['output' => $table(array_map(static fn (array $r): array => ['email' => $r['email'], 'used' => $gb($r['used_bytes']), 'quota' => $gb($r['quota_bytes'])], $rows), ['email' => 'Member', 'used' => 'Used', 'quota' => 'Allowed']), 'code' => 0];
            case 'storage:recount':
                return $done('Counted the files on ' . (new R2BucketService($this->pdo))->recount() . ' drives.');
            case 'storage:start-fresh':
                return $done((new R2BucketService($this->pdo))->startFresh() . ' drives now have empty folders in R2. Space used was reset.');
        }

        return null;
    }

    private function status(): string
    {
        $pending = (new \App\Database\Migrator($this->pdo))->pending($this->root . '/database/migrations');
        $free = @disk_free_space($this->root);
        $users = (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();

        return implode("\n", [
            'PHP              ' . PHP_VERSION,
            'Database         ' . $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
            'Storage          ' . (\App\Support\Env::get('APP_STORAGE_DRIVER', 'local') ?: 'local'),
            'Database updates ' . ($pending === [] ? 'up to date' : count($pending) . ' waiting (run: migrate)'),
            'Members          ' . $users,
            'Server disk free ' . ($free === false ? 'unknown' : round($free / 1073741824, 1) . ' GB'),
            'Server time UTC  ' . gmdate('Y-m-d H:i:s'),
        ]) . "\n";
    }
}
