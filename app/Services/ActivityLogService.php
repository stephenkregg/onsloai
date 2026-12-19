<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOException;

/**
 * Shared activity log: any app records what a member did, in plain words, with where to open it.
 * Entries show in the dashboard's Recent Activity. Stored in activity_events (which also holds
 * sign-in events); app_id is the AppRegistry's permanent id, never a display name.
 */
final class ActivityLogService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** e.g. record($id, 'onslo.storage', 'storage.folder.created', 'Created folder Invoices', '/storage?folder=Invoices') */
    public function record(int $userId, string $appId, string $eventType, string $subject, ?string $link = null): void
    {
        if ($link !== null && (!str_starts_with($link, '/') || str_starts_with($link, '//'))) {
            $link = null;
        }
        try {
            $this->pdo->prepare(
                'INSERT INTO activity_events (user_id, event_type, created_at, app_id, subject, link_url)
                 VALUES (:user_id, :type, :now, :app_id, :subject, :link)'
            )->execute([
                'user_id' => $userId,
                'type' => mb_substr($eventType, 0, 80),
                'now' => gmdate('Y-m-d H:i:s'),
                'app_id' => $appId,
                'subject' => mb_substr($subject, 0, 255),
                'link' => $link,
            ]);
        } catch (PDOException) {
            // Before the platform database update: logging must never break the action itself.
        }
    }

    /** @return list<array{app_id: string, type: string, subject: string, link: ?string, created_at: string}> */
    public function recent(int $userId, int $limit = 20): array
    {
        try {
            $statement = $this->pdo->prepare(
                'SELECT app_id, event_type, subject, link_url, created_at FROM activity_events
                 WHERE user_id = :user_id AND subject IS NOT NULL ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(100, $limit))
            );
            $statement->execute(['user_id' => $userId]);
        } catch (PDOException) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'app_id' => (string) $row['app_id'],
            'type' => (string) $row['event_type'],
            'subject' => (string) $row['subject'],
            'link' => $row['link_url'] !== null ? (string) $row['link_url'] : null,
            'created_at' => (string) $row['created_at'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }
}
