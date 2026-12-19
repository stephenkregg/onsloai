<?php

declare(strict_types=1);

namespace App\Platform;

use App\Services\UserNotificationService;
use PDO;
use PDOException;

/**
 * Everything the top header needs, in one place and with as few queries as possible:
 * breadcrumbs, the member's plan, and the unread counts for notifications and messages.
 */
final class ShellContext
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array{label: string, href: ?string}> Home › App › Page (the last one is not a link) */
    public static function breadcrumbs(?array $app, ?string $title): array
    {
        $crumbs = [['label' => 'Home', 'href' => '/dashboard']];
        if ($app !== null) {
            $crumbs[] = ['label' => $app['name'], 'href' => $app['route']];
        }
        $title = trim((string) $title);
        if ($title !== '' && $title !== 'Workspace' && strcasecmp($title, end($crumbs)['label']) !== 0) {
            $crumbs[] = ['label' => $title, 'href' => null];
        }
        $crumbs[count($crumbs) - 1]['href'] = null;

        return $crumbs;
    }

    public function planName(int $userId): ?string
    {
        try {
            $statement = $this->pdo->prepare(
                'SELECT COALESCE(p.display_name, m.plan_key) FROM memberships m
                 LEFT JOIN membership_plans p ON p.plan_key = m.plan_key WHERE m.user_id = :user_id'
            );
            $statement->execute(['user_id' => $userId]);
            $plan = $statement->fetchColumn();

            return is_string($plan) && $plan !== '' ? $plan : null;
        } catch (PDOException) {
            return null;
        }
    }

    public function unreadNotifications(int $userId): int
    {
        return (new UserNotificationService($this->pdo))->unreadCount($userId);
    }
}
