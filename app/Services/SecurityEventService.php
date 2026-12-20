<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/** Security audit trail: sign-ins, failed sign-ins, password and two-factor changes, session sign-outs. */
final class SecurityEventService
{
    public const LABELS = [
        'login.success' => 'Signed in',
        'login.failed' => 'Failed sign-in',
        'login.two_factor_failed' => 'Wrong two-factor code',
        'login.recovery_code_used' => 'Signed in with a recovery code',
        'password.changed' => 'Password changed',
        'password.reset_requested' => 'Password reset requested',
        'password.reset' => 'Password reset with an email link',
        'email.verified' => 'Email address verified',
        'email.change_requested' => 'Email change requested',
        'email.changed' => 'Email address changed',
        'profile.updated' => 'Name or picture changed',
        'two_factor.enabled' => 'Two-factor sign-in turned on',
        'two_factor.disabled' => 'Two-factor sign-in turned off',
        'two_factor.recovery_regenerated' => 'New recovery codes made',
        'session.revoked' => 'Signed out a session',
        'session.revoked_others' => 'Signed out all other sessions',
        'logout' => 'Signed out',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function log(?int $userId, string $type, string $detail = ''): void
    {
        try {
            $this->pdo->prepare(
                'INSERT INTO security_events (user_id, event_type, detail, ip_hash, user_agent, created_at)
                 VALUES (:user_id, :event_type, :detail, :ip_hash, :user_agent, :created_at)'
            )->execute([
                'user_id' => $userId,
                'event_type' => substr($type, 0, 60),
                'detail' => mb_substr($detail, 0, 250),
                'ip_hash' => self::ipHash(),
                'user_agent' => self::userAgent(),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\PDOException) {
            // Logging must never break sign-in, including before the security migration runs.
        }
    }

    /** @return list<array<string, mixed>> */
    public function recentForUser(int $userId, int $limit = 20): array
    {
        try {
            $statement = $this->pdo->prepare(
                'SELECT event_type, detail, user_agent, created_at FROM security_events
                 WHERE user_id = :user_id ORDER BY id DESC LIMIT ' . max(1, min(100, $limit))
            );
            $statement->execute(['user_id' => $userId]);

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return [];
        }
    }

    public static function ipHash(): string
    {
        return hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'));
    }

    public static function userAgent(): string
    {
        return mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown device'), 0, 250);
    }

    /** "Chrome on Windows"-style label for a user agent string. */
    public static function deviceLabel(string $userAgent): string
    {
        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'Firefox/') => 'Firefox',
            str_contains($userAgent, 'Chrome/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $system = match (true) {
            str_contains($userAgent, 'iPhone') || str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS') => 'Mac',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => 'unknown device',
        };

        return $browser . ' on ' . $system;
    }
}
