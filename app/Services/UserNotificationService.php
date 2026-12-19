<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Central notifications for every ONSLO app: the bell in the top header, the Notifications page,
 * and the pop-up notices for urgent kinds (a message from ONSLO support, a Remote View request).
 *
 * Apps call notify() with a category; the member's preferences decide whether it is kept.
 * Older rows (before categories) are shown under the category their kind maps to.
 */
final class UserNotificationService
{
    /** category => [label, description, can the member turn it off?] */
    public const CATEGORIES = [
        'messages' => ['Messages', 'New messages in Messenger.', true],
        'calendar' => ['Calendar', 'Events and shared calendars.', true],
        'team' => ['Team', 'Invitations and team changes.', true],
        'storage' => ['Storage', 'Shared folders and storage space.', true],
        'apps' => ['Apps', 'App installs and updates.', true],
        'assistant' => ['Assistant', 'Assistant replies and usage.', true],
        'billing' => ['Billing', 'Payments, plans and receipts.', false],
        'support' => ['Support', 'Replies to your support tickets.', false],
        'security' => ['Security', 'Sign-ins and account access.', false],
        'system' => ['ONSLO', 'Messages from ONSLO about your account.', false],
    ];

    /** Kinds that still pop up as a notice card when the member next opens a page. */
    public const POPUP_KINDS = ['admin_message', 'ticket_reply', 'remote_request'];

    private const LEGACY_CATEGORY = ['admin_message' => 'system', 'ticket_reply' => 'support', 'remote_request' => 'security'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Sends a notification if the member wants this category. Returns the new id, or null when
     * the member turned the category off.
     */
    public function notify(int $userId, string $category, string $title, string $body = '', ?string $link = null, ?int $senderUserId = null, string $kind = 'notification', ?int $refId = null): ?int
    {
        if (!isset(self::CATEGORIES[$category])) {
            throw new \InvalidArgumentException('Unknown notification category: ' . $category);
        }
        if (!$this->wants($userId, $category)) {
            return null;
        }
        if ($link !== null && (!str_starts_with($link, '/') || str_starts_with($link, '//'))) {
            $link = null; // Only links inside ONSLO.
        }
        $this->pdo->prepare(
            'INSERT INTO user_notifications (user_id, sender_user_id, kind, title, body, created_at, ref_id, category, link_url)
             VALUES (:user_id, :sender, :kind, :title, :body, :created_at, :ref_id, :category, :link)'
        )->execute([
            'user_id' => $userId,
            'sender' => $senderUserId,
            'kind' => $kind,
            'title' => mb_substr($title, 0, 200),
            'body' => mb_substr($body, 0, 2000),
            'created_at' => gmdate('Y-m-d H:i:s'),
            'ref_id' => $refId,
            'category' => $category,
            'link' => $link,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function wants(int $userId, string $category): bool
    {
        if (!(self::CATEGORIES[$category][2] ?? true)) {
            return true; // Required categories can't be turned off.
        }

        return (new PreferenceService($this->pdo))->get($userId, 'notifications.' . $category, true) !== false;
    }

    /** @return array<string, bool> category => on */
    public function preferences(int $userId): array
    {
        $result = [];
        foreach (array_keys(self::CATEGORIES) as $category) {
            $result[$category] = $this->wants($userId, $category);
        }

        return $result;
    }

    /** @param array<string, bool> $choices category => on; required categories are ignored */
    public function savePreferences(int $userId, array $choices): void
    {
        $values = [];
        foreach (self::CATEGORIES as $category => [, , $optional]) {
            if ($optional) {
                $values['notifications.' . $category] = (bool) ($choices[$category] ?? false);
            }
        }
        (new PreferenceService($this->pdo))->set($userId, $values);
    }

    public function unreadCount(int $userId): int
    {
        try {
            $statement = $this->pdo->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = :user_id AND read_at IS NULL');
            $statement->execute(['user_id' => $userId]);

            return (int) $statement->fetchColumn();
        } catch (\PDOException) {
            return 0;
        }
    }

    /**
     * The member's notifications, newest first.
     *
     * @return array{items: list<array{id: int, category: string, category_label: string, kind: string, title: string, body: string, link: ?string, created_at: string, read: bool}>, has_more: bool}
     */
    public function page(int $userId, int $page = 1, int $perPage = 20, ?string $category = null, bool $unreadOnly = false): array
    {
        $perPage = max(1, min(50, $perPage));
        $offset = (max(1, $page) - 1) * $perPage;
        $where = 'user_id = :user_id' . ($unreadOnly ? ' AND read_at IS NULL' : '');
        $params = ['user_id' => $userId];
        if ($category !== null && isset(self::CATEGORIES[$category])) {
            $legacyKinds = array_keys(self::LEGACY_CATEGORY, $category, true);
            $where .= ' AND (category = :category' . ($legacyKinds !== [] ? ' OR (category IS NULL AND kind IN (' . implode(', ', array_map(static fn (int $i): string => ':kind' . $i, array_keys($legacyKinds))) . '))' : '') . ')';
            $params['category'] = $category;
            foreach ($legacyKinds as $i => $kind) {
                $params['kind' . $i] = $kind;
            }
        }
        try {
            $statement = $this->pdo->prepare(
                "SELECT id, kind, title, body, created_at, read_at, category, link_url FROM user_notifications
                 WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT " . ($perPage + 1) . ' OFFSET ' . $offset
            );
            $statement->execute($params);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return ['items' => [], 'has_more' => false];
        }
        $items = [];
        foreach (array_slice($rows, 0, $perPage) as $row) {
            $rowCategory = (string) ($row['category'] ?? '') !== '' ? (string) $row['category'] : (self::LEGACY_CATEGORY[$row['kind']] ?? 'system');
            $items[] = [
                'id' => (int) $row['id'],
                'category' => $rowCategory,
                'category_label' => self::CATEGORIES[$rowCategory][0] ?? 'ONSLO',
                'kind' => (string) $row['kind'],
                'title' => (string) $row['title'],
                'body' => (string) $row['body'],
                'link' => $row['link_url'] !== null ? (string) $row['link_url'] : null,
                'created_at' => (string) $row['created_at'],
                'read' => $row['read_at'] !== null,
            ];
        }

        return ['items' => $items, 'has_more' => count($rows) > $perPage];
    }

    /** Marks every unread notification read (optionally one category). Returns how many. */
    public function markAllRead(int $userId, ?string $category = null): int
    {
        $sql = 'UPDATE user_notifications SET read_at = :now WHERE user_id = :user_id AND read_at IS NULL';
        $params = ['now' => gmdate('Y-m-d H:i:s'), 'user_id' => $userId];
        if ($category !== null && isset(self::CATEGORIES[$category])) {
            $sql .= ' AND category = :category';
            $params['category'] = $category;
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->rowCount();
    }

    /** Unread notices that pop up as cards (urgent kinds only; the rest live under the bell). */
    public function popups(int $userId, int $limit = 3): array
    {
        return array_slice(array_values(array_filter(
            $this->unread($userId, 20),
            static fn (array $notice): bool => in_array($notice['kind'], self::POPUP_KINDS, true)
        )), 0, max(1, $limit));
    }

    public function send(int $userId, ?int $senderUserId, string $kind, string $title, string $body, ?int $refId = null): void
    {
        if ($refId !== null) {
            $this->pdo->prepare(
                'INSERT INTO user_notifications (user_id, sender_user_id, kind, title, body, created_at, ref_id)
                 VALUES (:user_id, :sender, :kind, :title, :body, :created_at, :ref_id)'
            )->execute([
                'user_id' => $userId,
                'sender' => $senderUserId,
                'kind' => $kind,
                'title' => $title,
                'body' => $body,
                'created_at' => gmdate('Y-m-d H:i:s'),
                'ref_id' => $refId,
            ]);

            return;
        }
        $this->pdo->prepare(
            'INSERT INTO user_notifications (user_id, sender_user_id, kind, title, body, created_at)
             VALUES (:user_id, :sender, :kind, :title, :body, :created_at)'
        )->execute([
            'user_id' => $userId,
            'sender' => $senderUserId,
            'kind' => $kind,
            'title' => $title,
            'body' => $body,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** @return list<array{id: int, kind: string, title: string, body: string, created_at: string}> */
    public function unread(int $userId, int $limit = 3): array
    {
        foreach (['id, kind, title, body, created_at, ref_id', 'id, kind, title, body, created_at, NULL AS ref_id'] as $columns) {
            try {
                $statement = $this->pdo->prepare(
                    'SELECT ' . $columns . ' FROM user_notifications
                     WHERE user_id = :user_id AND read_at IS NULL ORDER BY created_at, id LIMIT ' . max(1, $limit)
                );
                $statement->execute(['user_id' => $userId]);

                return $statement->fetchAll(PDO::FETCH_ASSOC);
            } catch (\PDOException) {
                // Older database (no ref_id yet, or no notices table): try the simpler query, then give up quietly.
            }
        }

        return [];
    }

    public function markRead(int $userId, int $notificationId): void
    {
        $this->pdo->prepare('UPDATE user_notifications SET read_at = :now WHERE id = :id AND user_id = :user_id AND read_at IS NULL')
            ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $notificationId, 'user_id' => $userId]);
    }
}
