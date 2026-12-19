<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Live activity across the website for the Admin Console: sign-ups, logins, plan changes, purchases,
 * app installs, team joins, messages, and admin actions. Message contents are never shown.
 */
final class ActivityFeedService
{
    public const TYPES = [
        'signup' => 'New users',
        'login' => 'Logins',
        'plan' => 'Plan changes',
        'purchase' => 'Purchases',
        'app' => 'App installs',
        'team' => 'Team joins',
        'message' => 'Messages',
        'admin' => 'Admin edits',
        'ticket' => 'Support tickets',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Events newer than $since (UTC, Y-m-d H:i:s), oldest first.
     *
     * @return list<array{time: string, type: string, text: string}>
     */
    public function since(string $since, int $limit = 200): array
    {
        $name = "COALESCE(u.first_name || ' ' || u.last_name, 'Unknown')";
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $name = "COALESCE(CONCAT(u.first_name, ' ', u.last_name), 'Unknown')";
        }
        $who = "{$name} || ' (' || COALESCE(u.user_id, '?') || ')'";
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $who = "CONCAT({$name}, ' (', COALESCE(u.user_id, '?'), ')')";
        }

        $sources = [
            ['signup', "SELECT u.created_at AS t, {$who} AS who, CASE WHEN u.is_demo = 1 THEN 'demo account' ELSE '' END AS extra
                        FROM users u WHERE u.created_at > :since", static fn (array $r): string => $r['who'] . ' signed up' . ($r['extra'] !== '' ? ' [' . $r['extra'] . ']' : '')],
            ['login', "SELECT e.created_at AS t, {$who} AS who, '' AS extra FROM activity_events e LEFT JOIN users u ON u.id = e.user_id
                       WHERE e.event_type = 'account.login' AND e.created_at > :since", static fn (array $r): string => $r['who'] . ' logged in'],
            ['plan', "SELECT m.updated_at AS t, {$who} AS who, COALESCE(p.display_name, m.plan_key) || ' (' || m.status || ')' AS extra
                      FROM memberships m JOIN users u ON u.id = m.user_id LEFT JOIN membership_plans p ON p.plan_key = m.plan_key
                      WHERE m.updated_at > :since AND m.updated_at > m.created_at
                      AND NOT (m.plan_key = 'free' AND m.status = 'active' AND m.stripe_subscription_id IS NULL)", static fn (array $r): string => $r['who'] . ' plan is now ' . $r['extra']],
            ['purchase', "SELECT x.paid_at AS t, {$who} AS who, x.tokens || ' AI tokens for $' || printf('%.2f', x.amount_cents / 100.0) AS extra
                          FROM ai_token_purchases x LEFT JOIN users u ON u.id = x.user_id WHERE x.paid_at IS NOT NULL AND x.paid_at > :since",
                static fn (array $r): string => $r['who'] . ' bought ' . $r['extra']],
            ['purchase', "SELECT x.paid_at AS t, {$who} AS who, COALESCE(i.name, 'an app') || ' for $' || printf('%.2f', x.amount_cents / 100.0) AS extra
                          FROM appzone_checkout_sessions x LEFT JOIN users u ON u.id = x.user_id LEFT JOIN appzone_items i ON i.id = x.app_id
                          WHERE x.paid_at IS NOT NULL AND x.paid_at > :since", static fn (array $r): string => $r['who'] . ' bought ' . $r['extra']],
            ['purchase', "SELECT x.created_at AS t, {$who} AS who, x.storage_gigabytes || ' GB storage package (' || x.status || ')' AS extra
                          FROM storage_addon_subscriptions x LEFT JOIN users u ON u.id = x.user_id
                          WHERE x.created_at > :since AND x.status IN ('active', 'trialing')", static fn (array $r): string => $r['who'] . ' added a ' . $r['extra']],
            ['app', "SELECT x.installed_at AS t, {$who} AS who, COALESCE(i.name, 'an app') AS extra
                     FROM appzone_installs x LEFT JOIN users u ON u.id = x.user_id LEFT JOIN appzone_items i ON i.id = x.app_id
                     WHERE x.installed_at > :since", static fn (array $r): string => $r['who'] . ' installed ' . $r['extra']],
            ['team', "SELECT tm.joined_at AS t, {$who} AS who, '' AS extra FROM team_members tm JOIN users u ON u.id = tm.user_id
                      WHERE tm.role_key = 'member' AND tm.joined_at > :since", static fn (array $r): string => $r['who'] . ' joined a team'],
            ['team', "SELECT t.created_at AS t, {$who} AS who, '' AS extra FROM teams t JOIN users u ON u.id = t.host_user_id
                      WHERE t.created_at > :since", static fn (array $r): string => $r['who'] . ' started hosting a team'],
            ['message', "SELECT m.created_at AS t, {$who} AS who, COALESCE(r.user_id, '?') AS extra FROM messages m
                         LEFT JOIN users u ON u.id = m.sender_user_id LEFT JOIN users r ON r.id = m.recipient_user_id
                         WHERE m.created_at > :since", static fn (array $r): string => $r['who'] . ' sent a message to ' . $r['extra']],
            ['ticket', "SELECT t.created_at AS t, {$who} AS who, '#' || t.id || ' ' || t.subject AS extra FROM support_tickets t
                        LEFT JOIN users u ON u.id = t.user_id WHERE t.created_at > :since", static fn (array $r): string => $r['who'] . ' opened ticket ' . $r['extra']],
            ['ticket', "SELECT m.created_at AS t, {$who} AS who, '#' || m.ticket_id AS extra FROM support_ticket_messages m
                        LEFT JOIN users u ON u.id = m.sender_user_id WHERE m.created_at > :since AND m.is_admin = 1 AND m.is_auto = 0",
                static fn (array $r): string => $r['who'] . ' replied to ticket ' . $r['extra']],
            ['ticket', "SELECT t.closed_at AS t, {$who} AS who, '#' || t.id AS extra FROM support_tickets t
                        LEFT JOIN users u ON u.id = t.user_id WHERE t.closed_at IS NOT NULL AND t.closed_at > :since",
                static fn (array $r): string => 'Ticket ' . $r['extra'] . ' from ' . $r['who'] . ' was closed'],
            ['admin', "SELECT l.created_at AS t, {$who} AS who, l.action || ' ' || COALESCE(l.target_user_id, '') || ': ' || l.detail AS extra
                       FROM admin_audit_log l LEFT JOIN users u ON u.id = l.admin_user_id WHERE l.created_at > :since",
                static fn (array $r): string => $r['who'] . ' ' . $r['extra']],
        ];

        $events = [];
        foreach ($sources as [$type, $sql, $format]) {
            if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                $sql = $this->portable($sql);
            }
            try {
                $statement = $this->pdo->prepare($sql . ' ORDER BY t DESC LIMIT ' . $limit);
                $statement->execute(['since' => $since]);
                foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (!is_string($row['t']) || $row['t'] === '') {
                        continue;
                    }
                    $events[] = ['time' => substr($row['t'], 0, 19), 'type' => $type, 'text' => $format($row)];
                }
            } catch (\PDOException) {
                // A table that doesn't exist yet (for example before a database update) is skipped.
            }
        }

        usort($events, static fn (array $a, array $b): int => strcmp($a['time'], $b['time']));

        return array_slice($events, -$limit);
    }

    /**
     * Members active in the last 5 minutes (from "last seen"), newest first.
     *
     * @return list<array{id: int, user_id: string, name: string, last_seen: string, is_admin: bool, is_demo: bool}>
     */
    public function onlineUsers(): array
    {
        try {
            $statement = $this->pdo->prepare(
                'SELECT u.id, u.user_id, u.first_name, u.last_name, u.last_seen_at, u.is_demo, a.user_id AS admin_id
                 FROM users u LEFT JOIN admin_users a ON a.user_id = u.id
                 WHERE u.last_seen_at >= :since ORDER BY u.last_seen_at DESC LIMIT 200'
            );
            $statement->execute(['since' => gmdate('Y-m-d H:i:s', time() - 300)]);
        } catch (\PDOException) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'user_id' => (string) $row['user_id'],
            'name' => trim($row['first_name'] . ' ' . $row['last_name']),
            'last_seen' => substr((string) $row['last_seen_at'], 11, 5),
            'is_admin' => $row['admin_id'] !== null,
            'is_demo' => (int) $row['is_demo'] === 1,
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Rewrites the SQLite-flavoured SQL above for MySQL/PostgreSQL. */
    private function portable(string $sql): string
    {
        $sql = preg_replace("/printf\\('%\\.2f', ([^)]+)\\)/", 'ROUND($1, 2)', $sql) ?? $sql;
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            // Turn a || b || c into CONCAT(a, b, c) for the simple "extra" expressions.
            $sql = preg_replace_callback('/((?:[^,\n]+?\|\|[^,\n]+?)+) AS extra/', static function (array $m): string {
                return 'CONCAT(' . implode(', ', array_map('trim', explode('||', $m[1]))) . ') AS extra';
            }, $sql) ?? $sql;
        }

        return $sql;
    }
}
