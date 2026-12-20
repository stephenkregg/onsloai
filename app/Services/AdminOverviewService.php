<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/** The numbers behind the System Overview widgets: users, payments, support and messages. Demo data is left out. */
final class AdminOverviewService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{total: int, hosts: int, team: int, free: int, admins: int, new_week: int, demo: int} */
    public function users(): array
    {
        $count = fn (string $sql, array $params = []): int => $this->scalar($sql, $params);
        $total = $count('SELECT COUNT(*) FROM users WHERE is_demo = 0');
        $admins = $count('SELECT COUNT(*) FROM admin_users a JOIN users u ON u.id = a.user_id WHERE u.is_demo = 0');
        $hosts = $count(
            "SELECT COUNT(*) FROM users u JOIN memberships m ON m.user_id = u.id JOIN membership_plans p ON p.plan_key = m.plan_key
             WHERE u.is_demo = 0 AND m.status = 'active' AND m.plan_key NOT IN ('free', 'admin') AND p.price_cents > 0"
        );
        $team = $count("SELECT COUNT(*) FROM team_members t JOIN users u ON u.id = t.user_id WHERE u.is_demo = 0 AND t.role_key = 'member'");

        return [
            'total' => $total,
            'hosts' => $hosts,
            'team' => $team,
            'free' => max(0, $total - $hosts - $team - $admins),
            'admins' => $admins,
            'new_week' => $count('SELECT COUNT(*) FROM users WHERE is_demo = 0 AND created_at >= :since', ['since' => gmdate('Y-m-d H:i:s', time() - 7 * 86400)]),
            'demo' => $count('SELECT COUNT(*) FROM users WHERE is_demo = 1'),
        ];
    }

    /**
     * Payments received (gross), real only.
     *
     * @return array{ready: bool, today: int, week: int, month: int, ytd: int, year: int, all: int, demo: int}
     */
    public function payments(?int $now = null): array
    {
        $now ??= time();
        if (!(new FinancialLedgerService($this->pdo))->isReady()) {
            return ['ready' => false, 'today' => 0, 'week' => 0, 'month' => 0, 'ytd' => 0, 'year' => 0, 'all' => 0, 'demo' => 0];
        }
        $since = fn (int $from): int => $this->scalar(
            'SELECT COALESCE(SUM(gross_cents), 0) FROM revenue_events WHERE is_demo = 0 AND occurred_at >= :since',
            ['since' => gmdate('Y-m-d H:i:s', $from)]
        );

        return [
            'ready' => true,
            'today' => $since((int) strtotime(date('Y-m-d 00:00:00', $now))),
            'week' => $since($now - 7 * 86400),
            'month' => $since($now - 30 * 86400),
            'ytd' => $since((int) strtotime(date('Y-01-01 00:00:00', $now))),
            'year' => $since($now - 365 * 86400),
            'all' => $this->scalar('SELECT COALESCE(SUM(gross_cents), 0) FROM revenue_events WHERE is_demo = 0'),
            'demo' => $this->scalar('SELECT COUNT(*) FROM revenue_events WHERE is_demo = 1'),
        ];
    }

    /**
     * Support tickets waiting and this admin's unread messages, with the newest of each.
     *
     * @return array{tickets_new: int, tickets_waiting: int, tickets: list<array<string, mixed>>, messages_unread: int, messages: list<array<string, mixed>>}
     */
    public function inbox(int $adminId): array
    {
        $counts = ['new' => 0, 'waiting' => 0];
        $tickets = [];
        try {
            $ticketCounts = (new SupportTicketService($this->pdo))->counts();
            $counts = ['new' => $ticketCounts['new'], 'waiting' => $ticketCounts['waiting']];
            $statement = $this->pdo->query(
                "SELECT t.id, t.subject, t.status, t.updated_at, u.first_name, u.last_name
                 FROM support_tickets t JOIN users u ON u.id = t.user_id
                 WHERE t.status IN ('new', 'open') ORDER BY t.updated_at DESC LIMIT 3"
            );
            $tickets = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
        }

        $unreadWhere = 'm.recipient_user_id = :admin AND m.read_at IS NULL AND m.recipient_trashed_at IS NULL AND m.recipient_deleted_at IS NULL';
        $messages = $this->pdo->prepare(
            "SELECT m.id, m.subject, m.created_at, m.is_priority, u.first_name, u.last_name
             FROM messages m JOIN users u ON u.id = m.sender_user_id WHERE {$unreadWhere} ORDER BY m.created_at DESC LIMIT 3"
        );
        $messages->execute(['admin' => $adminId]);

        return [
            'tickets_new' => $counts['new'],
            'tickets_waiting' => $counts['waiting'],
            'tickets' => $tickets,
            'messages_unread' => $this->scalar("SELECT COUNT(*) FROM messages m WHERE {$unreadWhere}", ['admin' => $adminId]),
            'messages' => $messages->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    private function scalar(string $sql, array $params = []): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }
}
