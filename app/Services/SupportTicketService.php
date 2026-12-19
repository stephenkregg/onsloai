<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Support tickets. Members open and reply to tickets from Help; admins answer them in Super Admin.
 *
 * Statuses: new (waiting, not read by an admin yet), open (read, waiting for a reply),
 * replied (an admin answered), closed.
 */
final class SupportTicketService
{
    public const CATEGORIES = [
        'general' => 'General question',
        'billing' => 'Billing & payments',
        'account' => 'Account & login',
        'storage' => 'Storage & files',
        'apps' => 'Apps & AppZone',
        'problem' => 'Report a problem',
    ];
    public const STATUSES = [
        'new' => 'New (unread)',
        'open' => 'Open',
        'replied' => 'Replied',
        'closed' => 'Closed',
    ];
    public const FILTERS = ['waiting' => 'Waiting for reply'] + self::STATUSES + ['all' => 'All'];
    public const PER_PAGE = 50;
    private const AUTOPILOT_UNTIL = 'tickets_autopilot_until';
    private const AUTOPILOT_MESSAGE = 'tickets_autopilot_message';
    public const DEFAULT_AUTOPILOT_MESSAGE = "Thanks for contacting ONSLO AI support. We've received your ticket and will reply as soon as we're back. You don't need to send it again.";

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(int $userId, string $subject, string $category, string $body): int
    {
        $subject = trim($subject);
        $body = trim($body);
        if ($subject === '' || mb_strlen($subject) > 200) {
            throw new \InvalidArgumentException('Write a short subject (up to 200 characters).');
        }
        if ($body === '' || mb_strlen($body) > 10000) {
            throw new \InvalidArgumentException('Describe what you need help with (up to 10,000 characters).');
        }
        if (!array_key_exists($category, self::CATEGORIES)) {
            $category = 'general';
        }
        $recent = $this->pdo->prepare('SELECT COUNT(*) FROM support_tickets WHERE user_id = :user AND created_at >= :since');
        $recent->execute(['user' => $userId, 'since' => gmdate('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $recent->fetchColumn() >= 5) {
            throw new \InvalidArgumentException('You have opened several tickets in the last hour. Please wait for a reply.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $insert = $this->pdo->prepare(
            'INSERT INTO support_tickets (user_id, subject, category, status, created_at, updated_at, last_member_message_at, member_read_at)
             VALUES (:user, :subject, :category, :status, :now, :now2, :now3, :now4)'
            . ($this->driver() === 'pgsql' ? ' RETURNING id' : '')
        );
        $insert->execute(['user' => $userId, 'subject' => $subject, 'category' => $category, 'status' => 'new',
            'now' => $now, 'now2' => $now, 'now3' => $now, 'now4' => $now]);
        $ticketId = (int) ($this->driver() === 'pgsql' ? $insert->fetchColumn() : $this->pdo->lastInsertId());
        $this->addMessage($ticketId, $userId, false, false, $body);

        $autopilot = $this->autopilot();
        if ($autopilot['active']) {
            $this->addMessage($ticketId, null, true, true, $autopilot['message']);
            $this->pdo->prepare('UPDATE support_tickets SET auto_replied = 1 WHERE id = :id')->execute(['id' => $ticketId]);
        }

        return $ticketId;
    }

    /** @return list<array<string, mixed>> */
    public function forMember(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, subject, category, status, created_at, updated_at, member_read_at FROM support_tickets
             WHERE user_id = :user ORDER BY updated_at DESC, id DESC LIMIT 100'
        );
        $statement->execute(['user' => $userId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function memberTicket(int $userId, int $ticketId): ?array
    {
        $ticket = $this->ticket($ticketId);
        if ($ticket === null || (int) $ticket['user_id'] !== $userId) {
            return null;
        }
        $this->pdo->prepare('UPDATE support_tickets SET member_read_at = :now WHERE id = :id')
            ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $ticketId]);

        return $ticket;
    }

    public function memberReply(int $userId, int $ticketId, string $body): void
    {
        $ticket = $this->ticket($ticketId);
        if ($ticket === null || (int) $ticket['user_id'] !== $userId) {
            throw new \InvalidArgumentException('That ticket was not found.');
        }
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 10000) {
            throw new \InvalidArgumentException('Write a reply (up to 10,000 characters).');
        }
        $this->addMessage($ticketId, $userId, false, false, $body);
        $now = gmdate('Y-m-d H:i:s');
        // A member reply puts the ticket back in the admin's "New" list, and reopens it if it was closed.
        $this->pdo->prepare(
            "UPDATE support_tickets SET status = 'new', admin_read_at = NULL, closed_at = NULL,
                    last_member_message_at = :now, updated_at = :now2, member_read_at = :now3 WHERE id = :id"
        )->execute(['now' => $now, 'now2' => $now, 'now3' => $now, 'id' => $ticketId]);
    }

    /** @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int} */
    public function adminList(string $filter, string $query, int $page): array
    {
        [$where, $params] = $this->conditions($filter, $query);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM support_tickets t JOIN users u ON u.id = t.user_id' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $statement = $this->pdo->prepare(
            'SELECT t.id, t.subject, t.category, t.status, t.auto_replied, t.created_at, t.updated_at, t.last_member_message_at,
                    u.id AS member_id, u.user_id, u.first_name, u.last_name, u.email,
                    (SELECT COUNT(*) FROM support_ticket_messages m WHERE m.ticket_id = t.id) AS message_count
             FROM support_tickets t JOIN users u ON u.id = t.user_id' . $where . '
             ORDER BY CASE t.status WHEN \'new\' THEN 0 WHEN \'open\' THEN 1 WHEN \'replied\' THEN 2 ELSE 3 END,
                      t.last_member_message_at ASC, t.id DESC
             LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE)
        );
        $statement->execute($params);

        return ['rows' => $statement->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $counts = array_fill_keys(array_keys(self::FILTERS), 0);
        foreach ($this->pdo->query('SELECT status, COUNT(*) FROM support_tickets GROUP BY status')->fetchAll(PDO::FETCH_NUM) as [$status, $count]) {
            if (isset($counts[$status])) {
                $counts[$status] = (int) $count;
            }
            $counts['all'] += (int) $count;
        }
        $counts['waiting'] = $counts['new'] + $counts['open'];

        return $counts;
    }

    /** Opens a ticket for an admin and marks it as read. @return array<string, mixed>|null */
    public function adminTicket(int $ticketId): ?array
    {
        $ticket = $this->ticket($ticketId);
        if ($ticket === null) {
            return null;
        }
        if ($ticket['status'] === 'new') {
            $this->pdo->prepare("UPDATE support_tickets SET status = 'open', admin_read_at = :now WHERE id = :id")
                ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $ticketId]);
            $ticket['status'] = 'open';
        }

        return $ticket;
    }

    public function adminReply(int $adminId, int $ticketId, string $body, bool $close): void
    {
        $ticket = $this->ticket($ticketId);
        if ($ticket === null) {
            throw new \InvalidArgumentException('That ticket was not found.');
        }
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 10000) {
            throw new \InvalidArgumentException('Write a reply (up to 10,000 characters).');
        }
        $this->addMessage($ticketId, $adminId, true, false, $body);
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare(
            'UPDATE support_tickets SET status = :status, updated_at = :now, admin_read_at = :now2, member_read_at = NULL,
                    closed_at = :closed WHERE id = :id'
        )->execute(['status' => $close ? 'closed' : 'replied', 'now' => $now, 'now2' => $now, 'closed' => $close ? $now : null, 'id' => $ticketId]);
        (new UserNotificationService($this->pdo))->send(
            (int) $ticket['user_id'],
            $adminId,
            'ticket_reply',
            'Support replied: ' . mb_strimwidth((string) $ticket['subject'], 0, 150, '…'),
            mb_strimwidth($body, 0, 600, '…') . "\n\nSee the full conversation in Help → My tickets."
        );
    }

    public function setStatus(int $ticketId, string $status): void
    {
        if (!in_array($status, ['closed', 'open'], true) || $this->ticket($ticketId) === null) {
            throw new \InvalidArgumentException('That ticket was not found.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE support_tickets SET status = :status, updated_at = :now, closed_at = :closed WHERE id = :id')
            ->execute(['status' => $status, 'now' => $now, 'closed' => $status === 'closed' ? $now : null, 'id' => $ticketId]);
    }

    /** @return array{active: bool, until: ?string, message: string} */
    public function autopilot(): array
    {
        $until = $this->setting(self::AUTOPILOT_UNTIL);
        $message = $this->setting(self::AUTOPILOT_MESSAGE);
        $untilTime = is_string($until) && $until !== '' ? strtotime($until . ' UTC') : false;

        return [
            'active' => $untilTime !== false && $untilTime > time(),
            'until' => $untilTime !== false ? $until : null,
            'message' => is_string($message) && trim($message) !== '' ? $message : self::DEFAULT_AUTOPILOT_MESSAGE,
        ];
    }

    /** Turns Auto Pilot on until $untilUtc (Y-m-d H:i:s), or off when $untilUtc is null. */
    public function setAutopilot(?string $untilUtc, string $message): void
    {
        if ($untilUtc !== null) {
            $time = strtotime($untilUtc . ' UTC');
            if ($time === false || $time <= time()) {
                throw new \InvalidArgumentException('Choose a date and time in the future.');
            }
            if ($time > time() + 90 * 86400) {
                throw new \InvalidArgumentException('Auto Pilot can run for up to 90 days at a time.');
            }
        }
        $message = trim($message);
        if (mb_strlen($message) > 2000) {
            throw new \InvalidArgumentException('Keep the automatic reply under 2,000 characters.');
        }
        $this->saveSetting(self::AUTOPILOT_UNTIL, $untilUtc ?? '');
        $this->saveSetting(self::AUTOPILOT_MESSAGE, $message);
    }

    /** For the health light. @return array{oldest_waiting_hours: ?float, today: int, daily_average: float} */
    public function healthStats(): array
    {
        $oldest = $this->pdo->query("SELECT MIN(last_member_message_at) FROM support_tickets WHERE status IN ('new', 'open')")->fetchColumn();
        $oldestTime = is_string($oldest) ? strtotime($oldest . ' UTC') : false;
        $today = $this->pdo->prepare('SELECT COUNT(*) FROM support_tickets WHERE created_at >= :since');
        $today->execute(['since' => gmdate('Y-m-d H:i:s', time() - 86400)]);
        $month = $this->pdo->prepare('SELECT COUNT(*) FROM support_tickets WHERE created_at >= :from AND created_at < :to');
        $month->execute(['from' => gmdate('Y-m-d H:i:s', time() - 31 * 86400), 'to' => gmdate('Y-m-d H:i:s', time() - 86400)]);

        return [
            'oldest_waiting_hours' => $oldestTime !== false ? (time() - $oldestTime) / 3600 : null,
            'today' => (int) $today->fetchColumn(),
            'daily_average' => (int) $month->fetchColumn() / 30,
        ];
    }

    /** @return array<string, mixed>|null */
    private function ticket(int $ticketId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT t.*, u.user_id AS member_user_id, u.first_name, u.last_name, u.email
             FROM support_tickets t JOIN users u ON u.id = t.user_id WHERE t.id = :id'
        );
        $statement->execute(['id' => $ticketId]);
        $ticket = $statement->fetch(PDO::FETCH_ASSOC);
        if ($ticket === false) {
            return null;
        }
        $messages = $this->pdo->prepare(
            'SELECT m.id, m.is_admin, m.is_auto, m.body, m.created_at, u.first_name, u.last_name
             FROM support_ticket_messages m LEFT JOIN users u ON u.id = m.sender_user_id
             WHERE m.ticket_id = :id ORDER BY m.created_at, m.id'
        );
        $messages->execute(['id' => $ticketId]);
        $ticket['messages'] = $messages->fetchAll(PDO::FETCH_ASSOC);

        return $ticket;
    }

    private function addMessage(int $ticketId, ?int $senderId, bool $isAdmin, bool $isAuto, string $body): void
    {
        $this->pdo->prepare(
            'INSERT INTO support_ticket_messages (ticket_id, sender_user_id, is_admin, is_auto, body, created_at)
             VALUES (:ticket, :sender, :admin, :auto, :body, :now)'
        )->execute(['ticket' => $ticketId, 'sender' => $senderId, 'admin' => $isAdmin ? 1 : 0, 'auto' => $isAuto ? 1 : 0,
            'body' => $body, 'now' => gmdate('Y-m-d H:i:s')]);
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function conditions(string $filter, string $query): array
    {
        $where = [match ($filter) {
            'waiting' => "t.status IN ('new', 'open')",
            'new', 'open', 'replied', 'closed' => 't.status = :status',
            default => '1 = 1',
        }];
        $params = in_array($filter, ['new', 'open', 'replied', 'closed'], true) ? ['status' => $filter] : [];
        if ($query !== '') {
            $name = $this->driver() === 'mysql' ? "CONCAT(u.first_name, ' ', u.last_name)" : "u.first_name || ' ' || u.last_name";
            $where[] = "(LOWER(t.subject) LIKE :q OR LOWER(u.email) LIKE :q2 OR LOWER(u.user_id) LIKE :q3 OR LOWER({$name}) LIKE :q4)";
            $like = '%' . strtolower($query) . '%';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like];
        }

        return [' WHERE ' . implode(' AND ', $where), $params];
    }

    private function setting(string $key): ?string
    {
        $statement = $this->pdo->prepare('SELECT value_text FROM platform_settings WHERE setting_key = :key');
        $statement->execute(['key' => $key]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    private function saveSetting(string $key, string $value): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare('UPDATE platform_settings SET value_text = :value, updated_at = :now WHERE setting_key = :key');
        $update->execute(['value' => $value, 'now' => $now, 'key' => $key]);
        if ($update->rowCount() === 0) {
            $this->pdo->prepare('INSERT INTO platform_settings (setting_key, value_text, updated_at) VALUES (:key, :value, :now)')
                ->execute(['key' => $key, 'value' => $value, 'now' => $now]);
        }
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }
}
