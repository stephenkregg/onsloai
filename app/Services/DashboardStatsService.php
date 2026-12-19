<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOException;

/**
 * Real numbers for the ONSLO dashboard, scoped to one member. Nothing here is estimated or
 * made up: every figure comes from the member's own records, and a source that has no data
 * (or whose table has not been migrated yet) simply contributes nothing.
 *
 * Queries are small, indexed by user and bounded by LIMIT; time bucketing is done in PHP so
 * the same code runs on SQLite, MySQL and PostgreSQL.
 */
final class DashboardStatsService
{
    public const RANGES = [7, 14, 30];
    public const ACTIVE_PROJECT_DAYS = 30;
    public const UPCOMING_DAYS = 30;

    /** Analytics series: key => [label, token colour]. */
    public const SERIES = [
        'messages' => ['Messages', 'blue'],
        'projects' => ['Docs & sheets', 'purple'],
        'events' => ['Calendar events', 'orange'],
        'assistant' => ['Assistant chats', 'green'],
    ];

    private readonly int $now;

    public function __construct(private readonly PDO $pdo, ?int $now = null)
    {
        $this->now = $now ?? time();
    }

    /** @return array{value: int, seats: ?int, scope: string, caption: string, href: string} */
    public function members(array $user): array
    {
        if (!empty($user['is_admin'])) {
            $total = (int) $this->scalar('SELECT COUNT(*) FROM users WHERE is_demo = 0', []);
            $newThisWeek = (int) $this->scalar('SELECT COUNT(*) FROM users WHERE is_demo = 0 AND created_at >= :since', ['since' => $this->ago(7)]);

            return ['value' => $total, 'seats' => null, 'scope' => 'platform', 'caption' => $newThisWeek . ' joined in the last 7 days', 'href' => '/admin?section=members'];
        }

        $team = (new TeamService($this->pdo))->navigationSummary((int) $user['id']);
        $inTeam = $this->scalar('SELECT 1 FROM team_members WHERE user_id = :user_id', ['user_id' => $user['id']]) !== null;
        if (!$inTeam) {
            return ['value' => 1, 'seats' => null, 'scope' => 'solo', 'caption' => $team['showTeam'] ? 'Invite people to your team' : 'Just you for now', 'href' => '/team'];
        }

        // navigationSummary counts members without the host; the host is a member too.
        return [
            'value' => $team['memberCount'] + 1,
            'seats' => $team['seatLimit'],
            'scope' => 'team',
            'caption' => $team['memberCount'] . ' of ' . $team['seatLimit'] . ' team seats used',
            'href' => '/team',
        ];
    }

    /** @return array{used: int, quota: int, percent: float, drives: list<array{title: string, used: int, quota: int}>} */
    public function storage(int $userId): array
    {
        $account = $this->row('SELECT used_bytes, quota_bytes FROM storage_accounts WHERE user_id = :user_id', ['user_id' => $userId]) ?? ['used_bytes' => 0, 'quota_bytes' => 0];
        $used = max(0, (int) $account['used_bytes']);
        $quota = max(0, (int) $account['quota_bytes']);
        $drives = array_map(static fn (array $row): array => [
            'title' => (string) $row['title'],
            'used' => max(0, (int) $row['used_bytes']),
            'quota' => max(0, (int) $row['quota_bytes']),
        ], $this->rows(
            'SELECT title, used_bytes, quota_bytes FROM storage_drives WHERE owner_user_id = :user_id ORDER BY drive_number LIMIT 6',
            ['user_id' => $userId]
        ));

        return ['used' => $used, 'quota' => $quota, 'percent' => $quota > 0 ? min(100, $used / $quota * 100) : 0.0, 'drives' => $drives];
    }

    /**
     * Apps the member has turned on, newest activity first.
     *
     * @return array{installed: int, recent: list<array{key: string, label: string, icon: string, href: string, last_used: string}>}
     */
    public function apps(int $userId): array
    {
        $apps = array_values(array_filter(
            (new NavigationService($this->pdo))->myApps($userId),
            static fn (array $app): bool => $app['active']
        ));

        $lastUsed = [
            'assistant' => $this->scalar('SELECT MAX(updated_at) FROM ai_conversations WHERE user_id = :user_id', ['user_id' => $userId]),
            'messenger' => $this->scalar('SELECT MAX(created_at) FROM messages WHERE sender_user_id = :user_id OR recipient_user_id = :user_id2', ['user_id' => $userId, 'user_id2' => $userId]),
            'calendar' => $this->scalar('SELECT MAX(updated_at) FROM calendar_events WHERE user_id = :user_id', ['user_id' => $userId]),
            'wordbase' => $this->latest([
                $this->scalar("SELECT MAX(updated_at) FROM workspace_pages WHERE user_id = :user_id AND page_type = 'doc'", ['user_id' => $userId]),
                $this->scalar('SELECT MAX(updated_at) FROM wordbase_documents WHERE user_id = :user_id', ['user_id' => $userId]),
            ]),
            'spreadsheets' => $this->scalar("SELECT MAX(updated_at) FROM workspace_pages WHERE user_id = :user_id AND page_type = 'sheet'", ['user_id' => $userId]),
            'storage' => $this->scalar('SELECT updated_at FROM storage_accounts WHERE user_id = :user_id AND updated_at > created_at', ['user_id' => $userId]),
        ];
        foreach ($this->rows('SELECT app_id, installed_at FROM appzone_installs WHERE user_id = :user_id', ['user_id' => $userId]) as $row) {
            $lastUsed['appzone-' . $row['app_id']] = $row['installed_at'];
        }

        $recent = [];
        foreach ($apps as $app) {
            $time = $lastUsed[$app['key']] ?? null;
            if (is_string($time) && $time !== '') {
                $recent[] = [
                    'key' => $app['key'],
                    'label' => $app['label'],
                    'icon' => $app['icon'],
                    'href' => $app['launchHref'] ?? $app['href'],
                    'last_used' => $time,
                ];
            }
        }
        usort($recent, static fn (array $a, array $b): int => strcmp($b['last_used'], $a['last_used']));

        return ['installed' => count($apps), 'recent' => array_slice($recent, 0, 6)];
    }

    /** Docs, sheets and planning pages; "active" means edited in the last 30 days. @return array{active: int, total: int} */
    public function projects(int $userId): array
    {
        $since = $this->ago(self::ACTIVE_PROJECT_DAYS);
        $total = (int) $this->scalar('SELECT COUNT(*) FROM workspace_pages WHERE user_id = :user_id', ['user_id' => $userId])
            + (int) $this->scalar('SELECT COUNT(*) FROM wordbase_documents WHERE user_id = :user_id', ['user_id' => $userId]);
        $active = (int) $this->scalar('SELECT COUNT(*) FROM workspace_pages WHERE user_id = :user_id AND updated_at >= :since', ['user_id' => $userId, 'since' => $since])
            + (int) $this->scalar('SELECT COUNT(*) FROM wordbase_documents WHERE user_id = :user_id AND updated_at >= :since', ['user_id' => $userId, 'since' => $since]);

        return ['active' => $active, 'total' => $total];
    }

    /**
     * Events on every calendar the member can see (own, team and shared), soonest first.
     *
     * @return array{count: int, items: list<array{id: int, title: string, starts_at: string, ends_at: string, calendar: string, calendar_id: ?int}>}
     */
    public function upcomingEvents(int $userId, int $limit = 5): array
    {
        $calendars = [];
        try {
            foreach ((new CalendarService($this->pdo))->calendarsForUser($userId) as $calendar) {
                $calendars[(int) $calendar['id']] = (string) $calendar['name'];
            }
        } catch (\Throwable) {
            $calendars = [];
        }

        $params = ['user_id' => $userId, 'now' => gmdate('Y-m-d H:i:s', $this->now), 'until' => gmdate('Y-m-d H:i:s', $this->now + self::UPCOMING_DAYS * 86400)];
        $scope = 'calendar_id IS NULL AND user_id = :user_id';
        if ($calendars !== []) {
            $placeholders = [];
            foreach (array_keys($calendars) as $index => $calendarId) {
                $placeholders[] = ':calendar_' . $index;
                $params['calendar_' . $index] = $calendarId;
            }
            $scope = '(' . $scope . ' OR calendar_id IN (' . implode(', ', $placeholders) . '))';
        }

        $count = (int) $this->scalar("SELECT COUNT(*) FROM calendar_events WHERE {$scope} AND ends_at >= :now AND starts_at <= :until", $params);
        unset($params['until']);
        $items = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'starts_at' => (string) $row['starts_at'],
            'ends_at' => (string) $row['ends_at'],
            'calendar_id' => $row['calendar_id'] === null ? null : (int) $row['calendar_id'],
            'calendar' => $row['calendar_id'] !== null ? ($calendars[(int) $row['calendar_id']] ?? 'Calendar') : 'Calendar',
        ], $this->rows(
            "SELECT id, title, starts_at, ends_at, calendar_id FROM calendar_events WHERE {$scope} AND ends_at >= :now ORDER BY starts_at ASC, id ASC LIMIT " . max(1, min(20, $limit)),
            $params
        ));

        return ['count' => $count, 'items' => $items];
    }

    /**
     * The member's newest actions across the workspace.
     *
     * @return list<array{time: string, text: string, meta: string, icon: string, accent: string, href: string}>
     */
    public function recentActivity(int $userId, int $limit = 8): array
    {
        $limit = max(1, min(30, $limit));
        $items = [];
        $add = static function (array $rows, callable $map) use (&$items): void {
            foreach ($rows as $row) {
                $items[] = $map($row);
            }
        };
        $p = ['user_id' => $userId];

        $add($this->rows("SELECT id, title, page_type, created_at, updated_at FROM workspace_pages WHERE user_id = :user_id ORDER BY updated_at DESC LIMIT {$limit}", $p),
            static fn (array $r): array => [
                'time' => (string) $r['updated_at'],
                'text' => ($r['updated_at'] === $r['created_at'] ? 'Created ' : 'Edited ') . $r['title'],
                'meta' => WorkspacePageService::TYPES[$r['page_type']]['label'] ?? 'Page',
                'icon' => WorkspacePageService::TYPES[$r['page_type']]['icon'] ?? 'pages',
                'accent' => 'purple',
                'href' => '/pages/view?id=' . (int) $r['id'],
            ]);
        $add($this->rows("SELECT id, title, created_at, updated_at FROM wordbase_documents WHERE user_id = :user_id ORDER BY updated_at DESC LIMIT {$limit}", $p),
            static fn (array $r): array => [
                'time' => (string) $r['updated_at'],
                'text' => ($r['updated_at'] === $r['created_at'] ? 'Created ' : 'Edited ') . $r['title'],
                'meta' => 'Wordbase',
                'icon' => 'wordbase',
                'accent' => 'purple',
                'href' => '/wordbase?document=' . (int) $r['id'],
            ]);
        $add($this->rows("SELECT id, title, starts_at, created_at FROM calendar_events WHERE user_id = :user_id ORDER BY created_at DESC LIMIT {$limit}", $p),
            static fn (array $r): array => [
                'time' => (string) $r['created_at'],
                'text' => 'Scheduled ' . $r['title'],
                'meta' => 'Calendar · ' . gmdate('M j, g:i A', (int) strtotime($r['starts_at'] . ' UTC')) . ' UTC',
                'icon' => 'calendar',
                'accent' => 'orange',
                'href' => '/calendar?month=' . substr((string) $r['starts_at'], 0, 7),
            ]);
        $add($this->rows("SELECT m.id, m.subject, m.created_at, u.first_name, u.last_name FROM messages m JOIN users u ON u.id = m.recipient_user_id
                          WHERE m.sender_user_id = :user_id AND m.sender_deleted_at IS NULL ORDER BY m.created_at DESC LIMIT {$limit}", $p),
            static fn (array $r): array => [
                'time' => (string) $r['created_at'],
                'text' => 'Sent “' . $r['subject'] . '”',
                'meta' => 'Messenger · to ' . trim($r['first_name'] . ' ' . $r['last_name']),
                'icon' => 'mail-new',
                'accent' => 'blue',
                'href' => '/messenger?view=sent',
            ]);
        $add($this->rows("SELECT m.id, m.subject, m.created_at, u.first_name, u.last_name FROM messages m JOIN users u ON u.id = m.sender_user_id
                          WHERE m.recipient_user_id = :user_id AND m.recipient_deleted_at IS NULL AND m.recipient_trashed_at IS NULL ORDER BY m.created_at DESC LIMIT {$limit}", $p),
            static fn (array $r): array => [
                'time' => (string) $r['created_at'],
                'text' => 'Received “' . $r['subject'] . '”',
                'meta' => 'Messenger · from ' . trim($r['first_name'] . ' ' . $r['last_name']),
                'icon' => 'mail-read',
                'accent' => 'blue',
                'href' => '/messenger/message?id=' . (int) $r['id'],
            ]);
        $add($this->rows("SELECT id, title, created_at FROM ai_conversations WHERE user_id = :user_id ORDER BY created_at DESC LIMIT {$limit}", $p),
            static fn (array $r): array => [
                'time' => (string) $r['created_at'],
                'text' => 'Asked Assistant: ' . $r['title'],
                'meta' => 'Assistant',
                'icon' => 'robot',
                'accent' => 'green',
                'href' => '/assistant?conversation=' . (int) $r['id'],
            ]);
        $add($this->rows("SELECT x.installed_at, i.name FROM appzone_installs x JOIN appzone_items i ON i.id = x.app_id WHERE x.user_id = :user_id ORDER BY x.installed_at DESC LIMIT {$limit}", $p),
            static fn (array $r): array => [
                'time' => (string) $r['installed_at'],
                'text' => 'Installed ' . $r['name'],
                'meta' => 'AppZone',
                'icon' => 'appzone',
                'accent' => 'orange',
                'href' => '/apps',
            ]);
        $add($this->rows("SELECT joined_at, role_key FROM team_members WHERE user_id = :user_id", $p),
            static fn (array $r): array => [
                'time' => (string) $r['joined_at'],
                'text' => $r['role_key'] === 'host' ? 'Started hosting your team' : 'Joined a team',
                'meta' => 'Team',
                'icon' => 'team',
                'accent' => 'purple',
                'href' => '/team',
            ]);

        // Anything an app logged through the shared ActivityLogService.
        $registry = new \App\Platform\AppRegistry();
        foreach ((new ActivityLogService($this->pdo))->recent($userId, $limit) as $event) {
            $app = $registry->get($event['app_id']);
            $items[] = [
                'time' => $event['created_at'],
                'text' => $event['subject'],
                'meta' => $app['name'] ?? 'ONSLO',
                'icon' => $app['icon'] ?? 'activity',
                'accent' => 'green',
                'href' => $event['link'] ?? ($app['route'] ?? '/dashboard'),
            ];
        }

        usort($items, static fn (array $a, array $b): int => strcmp($b['time'], $a['time']));

        return array_slice($items, 0, $limit);
    }

    /**
     * Daily counts of the member's activity for the chart.
     *
     * @return array{labels: list<string>, series: array<string, list<int>>, total: int, previous: int, days: int}
     */
    public function analytics(int $userId, int $days = 14): array
    {
        $days = in_array($days, self::RANGES, true) ? $days : 14;
        $start = strtotime(gmdate('Y-m-d', $this->now) . ' 00:00:00 UTC') - ($days - 1) * 86400;
        $previousStart = $start - $days * 86400;
        $since = gmdate('Y-m-d H:i:s', $previousStart);
        $p = ['user_id' => $userId, 'since' => $since];

        $sources = [
            'messages' => $this->column('SELECT created_at FROM messages WHERE sender_user_id = :user_id AND created_at >= :since LIMIT 5000', $p),
            'projects' => array_merge(
                $this->column('SELECT updated_at FROM workspace_pages WHERE user_id = :user_id AND updated_at >= :since LIMIT 5000', $p),
                $this->column('SELECT updated_at FROM wordbase_documents WHERE user_id = :user_id AND updated_at >= :since LIMIT 5000', $p)
            ),
            'events' => $this->column('SELECT created_at FROM calendar_events WHERE user_id = :user_id AND created_at >= :since LIMIT 5000', $p),
            'assistant' => $this->column('SELECT created_at FROM ai_conversations WHERE user_id = :user_id AND created_at >= :since LIMIT 5000', $p),
        ];

        $labels = [];
        for ($i = 0; $i < $days; $i++) {
            $labels[] = gmdate($days > 14 ? 'M j' : 'D j', $start + $i * 86400);
        }
        $series = [];
        $total = 0;
        $previous = 0;
        foreach ($sources as $key => $times) {
            $series[$key] = array_fill(0, $days, 0);
            foreach ($times as $time) {
                $timestamp = strtotime($time . ' UTC');
                if ($timestamp === false) {
                    continue;
                }
                if ($timestamp < $start) {
                    $previous++;
                    continue;
                }
                $index = intdiv($timestamp - $start, 86400);
                if ($index >= 0 && $index < $days) {
                    $series[$key][$index]++;
                    $total++;
                }
            }
        }

        return ['labels' => $labels, 'series' => $series, 'total' => $total, 'previous' => $previous, 'days' => $days];
    }

    private function ago(int $days): string
    {
        return gmdate('Y-m-d H:i:s', $this->now - $days * 86400);
    }

    /** @param list<mixed> $times */
    private function latest(array $times): ?string
    {
        $times = array_filter($times, static fn (mixed $time): bool => is_string($time) && $time !== '');
        rsort($times);

        return $times[0] ?? null;
    }

    private function scalar(string $sql, array $params): mixed
    {
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);
            $value = $statement->fetchColumn();

            return $value === false ? null : $value;
        } catch (PDOException) {
            return null; // Table not migrated on this install yet.
        }
    }

    private function row(string $sql, array $params): ?array
    {
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);
            $row = $statement->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException) {
            return null;
        }
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params): array
    {
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return [];
        }
    }

    /** @return list<string> */
    private function column(string $sql, array $params): array
    {
        return array_map(static fn (array $row): string => (string) reset($row), $this->rows($sql, $params));
    }
}
