<?php

declare(strict_types=1);

namespace App\Services;

use App\Platform\AppRegistry;
use App\Support\Env;
use PDO;
use PDOException;

/**
 * Central search across everything a member may see: apps, files and folders, members,
 * conversations, projects (docs, sheets and pages) and calendar events.
 *
 * Each source is a provider that runs its own scoped query on the server, so a member only
 * ever finds their own records or ones shared with them. Results are paginated per source.
 * New apps (Tasks, CRM records...) add a provider with register().
 */
final class SearchService
{
    public const MIN_LENGTH = 2;
    public const MAX_LENGTH = 100;

    /** @var array<string, array{label: string, icon: string, search: callable}> */
    private array $providers = [];

    public function __construct(private readonly PDO $pdo, private readonly string $projectRoot)
    {
        $this->register('apps', 'Applications', 'apps', fn (array $u, string $q, int $l, int $o): array => $this->apps($u, $q, $l, $o));
        $this->register('files', 'Files and folders', 'folder', fn (array $u, string $q, int $l, int $o): array => $this->files($u, $q, $l, $o));
        $this->register('members', 'Members', 'users', fn (array $u, string $q, int $l, int $o): array => $this->members($u, $q, $l, $o));
        $this->register('conversations', 'Conversations', 'messenger', fn (array $u, string $q, int $l, int $o): array => $this->conversations($u, $q, $l, $o));
        $this->register('projects', 'Docs and projects', 'wordbase', fn (array $u, string $q, int $l, int $o): array => $this->projects($u, $q, $l, $o));
        $this->register('events', 'Calendar events', 'calendar', fn (array $u, string $q, int $l, int $o): array => $this->events($u, $q, $l, $o));
    }

    /** @param callable(array $user, string $query, int $limit, int $offset): list<array{title: string, detail: string, href: string, icon: string}> $search */
    public function register(string $type, string $label, string $icon, callable $search): void
    {
        $this->providers[$type] = ['label' => $label, 'icon' => $icon, 'search' => $search];
    }

    /** @return array<string, string> type => label */
    public function types(): array
    {
        return array_map(static fn (array $provider): string => $provider['label'], $this->providers);
    }

    /**
     * @return array{query: string, groups: list<array{type: string, label: string, items: list<array{title: string, detail: string, href: string, icon: string}>, has_more: bool, page: int}>}
     */
    public function search(array $user, string $query, ?string $type = null, int $page = 1, int $perGroup = 5): array
    {
        $query = trim(mb_substr($query, 0, self::MAX_LENGTH));
        if (mb_strlen($query) < self::MIN_LENGTH) {
            return ['query' => $query, 'groups' => []];
        }
        $perGroup = max(1, min(50, $perGroup));
        $page = max(1, $page);
        $groups = [];
        foreach ($this->providers as $key => $provider) {
            if ($type !== null && $type !== $key) {
                continue;
            }
            $rows = ($provider['search'])($user, $query, $perGroup + 1, ($page - 1) * $perGroup);
            if ($rows === []) {
                continue;
            }
            $groups[] = [
                'type' => $key,
                'label' => $provider['label'],
                'items' => array_slice($rows, 0, $perGroup),
                'has_more' => count($rows) > $perGroup,
                'page' => $page,
            ];
        }

        return ['query' => $query, 'groups' => $groups];
    }

    private function apps(array $user, string $query, int $limit, int $offset): array
    {
        $registry = new AppRegistry($this->pdo);
        $items = [];
        $seen = [];
        foreach ($registry->all() as $app) {
            if ($registry->canUse($user, $app) && $registry->isTurnedOn((int) $user['id'], $app) && $this->matches($query, $app['name'], $app['description'])) {
                $items[] = ['title' => $app['name'], 'detail' => $app['description'], 'href' => $app['route'], 'icon' => $app['icon']];
                $seen[$app['route']] = true;
            }
        }
        foreach ((new NavigationService($this->pdo))->myApps((int) $user['id']) as $app) {
            if ($app['active'] && !isset($seen[$app['href']]) && $this->matches($query, $app['label'], $app['description'])) {
                $items[] = ['title' => $app['label'], 'detail' => $app['description'], 'href' => $app['launchHref'] ?? $app['href'], 'icon' => $app['icon']];
            }
        }

        return array_slice($items, $offset, $limit);
    }

    private function files(array $user, string $query, int $limit, int $offset): array
    {
        $userId = (int) $user['id'];
        try {
            $drives = (new StorageDriveService($this->pdo, new StorageProvisioner($this->projectRoot, $this->pdo)))->drivesForUser($userId);
        } catch (\Throwable) {
            return [];
        }
        if ($drives === []) {
            return [];
        }
        $access = new StorageFolderAccess($this->pdo);
        $items = [];
        $needle = mb_strtolower($query);
        // Listing folders is fast only on local or database storage; remote drives match folder names.
        $canList = in_array(strtolower(trim((string) Env::get('APP_STORAGE_DRIVER', 'local'))), ['local', 'database'], true);
        $storage = $canList ? new StorageProvisioner($this->projectRoot, $this->pdo) : null;
        $listed = 0;
        foreach ($drives as $drive) {
            $statement = $this->pdo->prepare('SELECT folder_name FROM storage_drive_folders WHERE drive_id = :drive_id ORDER BY folder_name');
            $statement->execute(['drive_id' => $drive['id']]);
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $folder) {
                $folder = (string) $folder;
                if (!$access->can($drive, $userId, $folder, 'read')) {
                    continue;
                }
                $folderUrl = '/storage?' . http_build_query(['drive_id' => (int) $drive['id'], 'folder' => $folder]);
                if (str_contains(mb_strtolower($folder), $needle)) {
                    $items[] = ['title' => $folder, 'detail' => 'Folder · ' . $drive['title'], 'href' => $folderUrl, 'icon' => 'folder'];
                }
                if ($storage !== null && $listed < 40) {
                    $listed++;
                    try {
                        foreach ($storage->listContents((string) $drive['storage_key'], $folder) as $entry) {
                            if ($entry['type'] === 'file' && str_contains(mb_strtolower((string) $entry['name']), $needle)) {
                                $items[] = [
                                    'title' => (string) $entry['name'],
                                    'detail' => 'File · ' . $folder . ' · ' . $drive['title'],
                                    'href' => '/storage?' . http_build_query(['drive_id' => (int) $drive['id'], 'folder' => $folder]),
                                    'icon' => 'file',
                                ];
                            }
                        }
                    } catch (\Throwable) {
                        // A folder that can't be read is skipped.
                    }
                }
                if (count($items) >= $offset + $limit) {
                    break 2;
                }
            }
        }

        return array_slice($items, $offset, $limit);
    }

    private function members(array $user, string $query, int $limit, int $offset): array
    {
        $userId = (int) $user['id'];
        if (!empty($user['is_admin'])) {
            return $this->rows(
                "SELECT id, first_name, last_name, email, user_id FROM users
                 WHERE (first_name LIKE :q ESCAPE '!' OR last_name LIKE :q2 ESCAPE '!' OR email LIKE :q3 ESCAPE '!' OR user_id LIKE :q4 ESCAPE '!')
                 ORDER BY first_name, last_name LIMIT {$limit} OFFSET {$offset}",
                $this->likeParams($query, 4),
                static fn (array $r): array => [
                    'title' => trim($r['first_name'] . ' ' . $r['last_name']),
                    'detail' => $r['email'] . ' · ' . $r['user_id'],
                    'href' => '/admin?section=members&q=' . rawurlencode((string) $r['email']),
                    'icon' => 'users',
                ]
            );
        }
        try {
            $members = (new TeamService($this->pdo))->membersForUser($userId);
        } catch (\Throwable) {
            return [];
        }
        $items = [];
        foreach ($members as $member) {
            $name = trim($member['first_name'] . ' ' . $member['last_name']);
            if ($this->matches($query, $name, (string) $member['email'])) {
                $items[] = ['title' => $name, 'detail' => 'Team · ' . $member['email'], 'href' => '/messenger/compose?to=' . rawurlencode((string) $member['email']), 'icon' => 'users'];
            }
        }

        return array_slice($items, $offset, $limit);
    }

    private function conversations(array $user, string $query, int $limit, int $offset): array
    {
        $userId = (int) $user['id'];
        $assistant = $this->rows(
            "SELECT id, title, updated_at FROM ai_conversations WHERE user_id = :user_id AND title LIKE :q ESCAPE '!' ORDER BY updated_at DESC LIMIT " . ($offset + $limit),
            ['user_id' => $userId] + $this->likeParams($query, 1),
            static fn (array $r): array => ['title' => (string) $r['title'], 'detail' => 'Assistant chat', 'href' => '/assistant?conversation=' . (int) $r['id'], 'icon' => 'assistant', 'sort' => (string) $r['updated_at']]
        );
        $messages = [];
        if ((new TeamService($this->pdo))->activeTeamHostIdForUser($userId) !== null) {
            // Same rule as Messenger: only messages between members of the same team.
            $messages = $this->rows(
                "SELECT m.id, m.subject, m.created_at, m.sender_user_id FROM messages m
                 JOIN team_members st ON st.user_id = m.sender_user_id
                 JOIN team_members rt ON rt.user_id = m.recipient_user_id
                 WHERE st.team_id = rt.team_id
                   AND ((m.recipient_user_id = :user_id AND m.recipient_deleted_at IS NULL) OR (m.sender_user_id = :user_id2 AND m.sender_deleted_at IS NULL))
                   AND (m.subject LIKE :q ESCAPE '!' OR m.body LIKE :q2 ESCAPE '!')
                 ORDER BY m.created_at DESC LIMIT " . ($offset + $limit),
                ['user_id' => $userId, 'user_id2' => $userId] + $this->likeParams($query, 2),
                static fn (array $r): array => [
                    'title' => (string) $r['subject'],
                    'detail' => (int) $r['sender_user_id'] === $userId ? 'Message you sent' : 'Message',
                    'href' => '/messenger/message?id=' . (int) $r['id'],
                    'icon' => 'messenger',
                    'sort' => (string) $r['created_at'],
                ]
            );
        }
        $all = array_merge($assistant, $messages);
        usort($all, static fn (array $a, array $b): int => strcmp($b['sort'], $a['sort']));

        return array_map(static function (array $item): array {
            unset($item['sort']);

            return $item;
        }, array_slice($all, $offset, $limit));
    }

    private function projects(array $user, string $query, int $limit, int $offset): array
    {
        $userId = (int) $user['id'];
        $types = ['doc' => ['Wordbase doc', 'wordbase'], 'sheet' => ['Spreadsheet', 'spreadsheets'], 'calendar' => ['Planning page', 'calendar']];
        $pages = $this->rows(
            "SELECT id, title, page_type, updated_at FROM workspace_pages WHERE user_id = :user_id AND (title LIKE :q ESCAPE '!' OR content LIKE :q2 ESCAPE '!')
             ORDER BY updated_at DESC LIMIT " . ($offset + $limit),
            ['user_id' => $userId] + $this->likeParams($query, 2),
            static fn (array $r): array => [
                'title' => (string) $r['title'],
                'detail' => $types[$r['page_type']][0] ?? 'Page',
                'href' => '/pages/view?id=' . (int) $r['id'],
                'icon' => $types[$r['page_type']][1] ?? 'pages',
                'sort' => (string) $r['updated_at'],
            ]
        );
        $documents = $this->rows(
            "SELECT id, title, updated_at FROM wordbase_documents WHERE user_id = :user_id AND (title LIKE :q ESCAPE '!' OR content LIKE :q2 ESCAPE '!')
             ORDER BY updated_at DESC LIMIT " . ($offset + $limit),
            ['user_id' => $userId] + $this->likeParams($query, 2),
            static fn (array $r): array => ['title' => (string) $r['title'], 'detail' => 'Wordbase', 'href' => '/wordbase?document=' . (int) $r['id'], 'icon' => 'wordbase', 'sort' => (string) $r['updated_at']]
        );
        $all = array_merge($pages, $documents);
        usort($all, static fn (array $a, array $b): int => strcmp($b['sort'], $a['sort']));

        return array_map(static function (array $item): array {
            unset($item['sort']);

            return $item;
        }, array_slice($all, $offset, $limit));
    }

    private function events(array $user, string $query, int $limit, int $offset): array
    {
        $userId = (int) $user['id'];
        $calendarIds = [];
        try {
            foreach ((new CalendarService($this->pdo))->calendarsForUser($userId) as $calendar) {
                $calendarIds[] = (int) $calendar['id'];
            }
        } catch (\Throwable) {
            $calendarIds = [];
        }
        $params = ['user_id' => $userId] + $this->likeParams($query, 2);
        $scope = 'calendar_id IS NULL AND user_id = :user_id';
        if ($calendarIds !== []) {
            $placeholders = [];
            foreach ($calendarIds as $i => $id) {
                $placeholders[] = ':cal' . $i;
                $params['cal' . $i] = $id;
            }
            $scope = '(' . $scope . ' OR calendar_id IN (' . implode(', ', $placeholders) . '))';
        }

        return $this->rows(
            "SELECT id, title, starts_at, calendar_id FROM calendar_events WHERE {$scope} AND (title LIKE :q ESCAPE '!' OR description LIKE :q2 ESCAPE '!')
             ORDER BY starts_at DESC LIMIT {$limit} OFFSET {$offset}",
            $params,
            static fn (array $r): array => [
                'title' => (string) $r['title'],
                'detail' => gmdate('D, M j, Y · g:i A', (int) strtotime($r['starts_at'] . ' UTC')) . ' UTC',
                'href' => '/calendar?month=' . substr((string) $r['starts_at'], 0, 7) . ($r['calendar_id'] !== null ? '&calendar=' . (int) $r['calendar_id'] : ''),
                'icon' => 'calendar',
            ]
        );
    }

    private function matches(string $query, string ...$fields): bool
    {
        $needle = mb_strtolower($query);
        foreach ($fields as $field) {
            if (str_contains(mb_strtolower($field), $needle)) {
                return true;
            }
        }

        return false;
    }

    /** LIKE patterns with %, _ and ! escaped (ESCAPE '!' works on SQLite, MySQL and PostgreSQL). @return array<string, string> */
    private function likeParams(string $query, int $count): array
    {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query) . '%';
        $params = ['q' => $like];
        for ($i = 2; $i <= $count; $i++) {
            $params['q' . $i] = $like;
        }

        return $params;
    }

    private function rows(string $sql, array $params, callable $map): array
    {
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);

            return array_map($map, $statement->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return []; // A table not set up yet simply has no results.
        }
    }
}
