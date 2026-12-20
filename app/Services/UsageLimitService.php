<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use PDO;

/**
 * Storage and Assistant usage rules:
 *   80%+  a warning each time the member signs in
 *   90%+  also a warning every time they open Storage or the Assistant
 *   98%+  a final warning: they may start losing files or access
 *   100%  Storage and the Assistant are blocked until they upgrade (or buy more storage / tokens)
 *   30 days blocked without upgrading: the account is flagged for deletion and admins are told.
 *         Nothing is deleted automatically; an admin decides in Admin → Members.
 * Admins are never limited.
 */
final class UsageLimitService
{
    public const GRACE_DAYS = 30;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{storage: int, tokens: int, worst: int, worst_resource: string, blocked: bool} */
    public function status(int $userId): array
    {
        $storage = 0;
        try {
            $statement = $this->pdo->prepare('SELECT used_bytes, quota_bytes FROM storage_accounts WHERE user_id = :user_id');
            $statement->execute(['user_id' => $userId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && (int) $row['quota_bytes'] > 0) {
                $storage = (int) floor((int) $row['used_bytes'] / (int) $row['quota_bytes'] * 100);
            }
        } catch (\PDOException) {
        }

        $tokens = 0;
        try {
            $budget = (new AiBudgetService($this->pdo))->status($userId);
            $spent = (int) $budget['spent_tokens'];
            $available = (int) $budget['available_tokens'];
            if ($spent + $available > 0) {
                $tokens = $available <= 0 ? 100 : (int) floor($spent / ($spent + $available) * 100);
            }
        } catch (\Throwable) {
        }

        $storage = max(0, min(100, $storage));
        $tokens = max(0, min(100, $tokens));

        return [
            'storage' => $storage,
            'tokens' => $tokens,
            'worst' => max($storage, $tokens),
            'worst_resource' => $tokens > $storage ? 'tokens' : 'storage',
            'blocked' => $storage >= 100 || $tokens >= 100,
        ];
    }

    /** 0, 80, 90, 98 or 100. */
    public static function level(int $percent): int
    {
        foreach ([100, 98, 90, 80] as $step) {
            if ($percent >= $step) {
                return $step;
            }
        }

        return 0;
    }

    /** True when $area ("storage" or "assistant") is blocked for this member right now. */
    public function isBlocked(array $user, string $area): bool
    {
        if ($user['is_admin'] ?? false) {
            return false;
        }
        $status = $this->status((int) $user['id']);

        return $area === 'storage' ? $status['storage'] >= 100 : $status['tokens'] >= 100;
    }

    /**
     * Which pop-up to show on this page, if any.
     * $justSignedIn: the first page after sign-in. $area: "storage", "assistant" or "".
     *
     * @return array{level: int, storage: int, tokens: int, resource: string}|null
     */
    public function alertFor(array $user, bool $justSignedIn, string $area): ?array
    {
        if ($user['is_admin'] ?? false) {
            return null;
        }
        $status = $this->status((int) $user['id']);
        $this->recordBlockState((int) $user['id'], $status['blocked']);
        $this->emailAtThresholds((int) $user['id'], $status);
        $level = self::level($status['worst']);
        if ($level === 0) {
            return null;
        }
        $resourcePercent = $area === 'storage' ? $status['storage'] : ($area === 'assistant' ? $status['tokens'] : 0);
        $show = $justSignedIn || ($area !== '' && self::level($resourcePercent) >= 90);
        if (!$show) {
            return null;
        }
        // On the Storage or Assistant page, talk about that resource; otherwise the fuller one.
        $resource = $area !== '' && self::level($resourcePercent) >= 90 ? ($area === 'storage' ? 'storage' : 'tokens') : $status['worst_resource'];

        return [
            'level' => self::level($resource === 'storage' ? $status['storage'] : $status['tokens']),
            'storage' => $status['storage'],
            'tokens' => $status['tokens'],
            'resource' => $resource,
        ];
    }

    /** Optional email (Settings → Account → Notifications) once at 90% and once at 100%, reset below 80%. */
    public function emailAtThresholds(int $userId, array $status): void
    {
        try {
            $profiles = new AccountProfileService($this->pdo, dirname(__DIR__, 2));
            $emailed = (int) ($profiles->preferences($userId)['usage_emailed_level'] ?? 0);
            $level = self::level($status['worst']);
            if ($level < 80 && $emailed > 0) {
                $profiles->savePreferences($userId, ['usage_emailed_level' => 0]);

                return;
            }
            $step = $level >= 100 ? 100 : ($level >= 90 ? 90 : 0);
            if ($step === 0 || $emailed >= $step) {
                return;
            }
            $profiles->savePreferences($userId, ['usage_emailed_level' => $step]);
            $what = $status['worst_resource'] === 'storage' ? 'storage' : 'Assistant tokens';
            $profiles->notify($userId, 'notify_usage_email',
                $step >= 100 ? 'Your ONSLO AI ' . $what . ' are used up' : 'You\'ve used ' . $status['worst'] . '% of your ONSLO AI ' . $what,
                $step >= 100
                    ? 'You\'ve reached 100% of your ' . $what . ', so ' . ($what === 'storage' ? 'Storage' : 'the Assistant') . ' is paused until you upgrade. '
                      . 'Upgrade or add a pack here: ' . AccountEmailService::url('/upgrade') . "\n\nIf the account stays full for " . self::GRACE_DAYS . ' days it is marked for deletion.'
                    : 'You\'re running low on ' . $what . '. At 100% ' . ($what === 'storage' ? 'Storage' : 'the Assistant') . ' pauses until you upgrade: ' . AccountEmailService::url('/upgrade')
            );
        } catch (\Throwable) {
            // Emails must never break page loads.
        }
    }

    /** Remembers when the account first hit 100%, and forgets it (and any deletion flag) once it's back under. */
    public function recordBlockState(int $userId, bool $blocked): void
    {
        try {
            if ($blocked) {
                $this->pdo->prepare('UPDATE users SET usage_blocked_since = :now WHERE id = :id AND usage_blocked_since IS NULL')
                    ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $userId]);
            } else {
                $this->pdo->prepare('UPDATE users SET usage_blocked_since = NULL, deletion_flagged_at = NULL WHERE id = :id AND usage_blocked_since IS NOT NULL')
                    ->execute(['id' => $userId]);
            }
        } catch (\PDOException) {
        }
    }

    /**
     * Flags accounts that have been at 100% for 30 days without upgrading and tells admins.
     * Runs when an admin opens System Overview, and from `php bin/console usage:sweep` (for a daily cron).
     *
     * @return int accounts newly flagged
     */
    public function sweep(): int
    {
        try {
            $candidates = $this->pdo->prepare(
                "SELECT u.id, u.user_id, u.email, u.first_name, u.last_name FROM users u
                 LEFT JOIN admin_users a ON a.user_id = u.id
                 WHERE a.user_id IS NULL AND u.usage_blocked_since IS NOT NULL AND u.deletion_flagged_at IS NULL
                   AND u.usage_blocked_since <= :cutoff AND u.is_demo = 0"
            );
            $candidates->execute(['cutoff' => gmdate('Y-m-d H:i:s', time() - self::GRACE_DAYS * 86400)]);
            $rows = $candidates->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return 0;
        }

        $flagged = [];
        foreach ($rows as $row) {
            $status = $this->status((int) $row['id']);
            if (!$status['blocked']) {
                $this->recordBlockState((int) $row['id'], false); // they freed space or the month reset
                continue;
            }
            $this->pdo->prepare('UPDATE users SET deletion_flagged_at = :now WHERE id = :id AND deletion_flagged_at IS NULL')
                ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $row['id']]);
            $flagged[] = $row;
            $this->auditSafely('usage.flagged_for_deletion', (string) $row['user_id'],
                'At 100% of ' . ($status['storage'] >= 100 ? 'storage' : 'Assistant tokens') . ' for ' . self::GRACE_DAYS . ' days without upgrading');
        }

        if ($flagged !== []) {
            $list = implode("\n", array_map(static fn (array $r): string => '- ' . trim($r['first_name'] . ' ' . $r['last_name']) . ' (' . $r['email'] . ', ' . $r['user_id'] . ')', $flagged));
            $adminEmail = (string) Env::get('GARWIN_ADMIN_EMAIL', '');
            if ($adminEmail !== '') {
                (new MailService($this->pdo))->send(
                    $adminEmail,
                    count($flagged) . ' ONSLO account(s) marked for deletion',
                    "These members have been at 100% of their storage or Assistant tokens for " . self::GRACE_DAYS . " days without upgrading:\n\n{$list}\n\n"
                    . "Nothing has been deleted. Review them in Admin → Members (filter: Marked for deletion).\n\n— ONSLO AI"
                );
            }
        }

        return count($flagged);
    }

    /** @return list<array<string, mixed>> */
    public function flaggedAccounts(): array
    {
        try {
            return $this->pdo->query(
                'SELECT id, user_id, email, first_name, last_name, usage_blocked_since, deletion_flagged_at FROM users
                 WHERE deletion_flagged_at IS NOT NULL ORDER BY deletion_flagged_at'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return [];
        }
    }

    private function auditSafely(string $action, string $target, string $detail): void
    {
        try {
            $this->pdo->prepare(
                'INSERT INTO admin_audit_log (admin_user_id, action, target_user_id, detail, created_at) VALUES (NULL, :action, :target, :detail, :now)'
            )->execute(['action' => $action, 'target' => $target, 'detail' => $detail, 'now' => gmdate('Y-m-d H:i:s')]);
        } catch (\PDOException) {
        }
    }
}
