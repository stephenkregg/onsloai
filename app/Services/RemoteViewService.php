<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Remote View: an admin asks a member for permission to view their account (the member gets a pop-up
 * with Allow / Deny), or overrides with a PIN and a written reason. Every step is recorded.
 * Viewing itself is read-only and ends after an hour.
 */
final class RemoteViewService
{
    public const APPROVAL_MINUTES = 30;
    public const SESSION_MINUTES = 60;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array<string, mixed>> */
    public function search(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        $name = $this->driver() === 'mysql' ? "CONCAT(u.first_name, ' ', u.last_name)" : "u.first_name || ' ' || u.last_name";
        $statement = $this->pdo->prepare(
            "SELECT u.id, u.user_id, u.first_name, u.last_name, u.email, u.last_seen_at
             FROM users u LEFT JOIN admin_users a ON a.user_id = u.id
             WHERE a.user_id IS NULL
               AND (LOWER(u.user_id) LIKE :q OR LOWER(u.email) LIKE :q2 OR LOWER({$name}) LIKE :q3)
             ORDER BY u.first_name, u.last_name LIMIT 20"
        );
        $like = '%' . strtolower($query) . '%';
        $statement->execute(['q' => $like, 'q2' => $like, 'q3' => $like]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Recent requests by any admin. @return list<array<string, mixed>> */
    public function recent(): array
    {
        $this->expireOld();

        return $this->pdo->query(
            'SELECT r.*, u.user_id, u.first_name, u.last_name, u.email, a.first_name AS admin_first_name
             FROM remote_view_requests r JOIN users u ON u.id = r.target_user_id LEFT JOIN users a ON a.id = r.admin_user_id
             ORDER BY r.created_at DESC, r.id DESC LIMIT 30'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function requestPermission(int $adminId, int $targetId, string $reason): int
    {
        $target = $this->member($targetId);
        $reason = trim($reason);
        if (mb_strlen($reason) > 300) {
            throw new \InvalidArgumentException('Keep the reason under 300 characters.');
        }
        $this->expireOld();
        $pending = $this->pdo->prepare("SELECT 1 FROM remote_view_requests WHERE target_user_id = :id AND status = 'pending'");
        $pending->execute(['id' => $targetId]);
        if ($pending->fetchColumn() !== false) {
            throw new \InvalidArgumentException('There is already a request waiting for this member to answer.');
        }
        $requestId = $this->insertRequest($adminId, $targetId, 'pending', false, $reason, self::APPROVAL_MINUTES);
        (new UserNotificationService($this->pdo))->send(
            $targetId,
            $adminId,
            'remote_request',
            'ONSLO AI Support would like to view your account',
            'To help you, our support team would like to see your account as you see it (read-only: they can look but not change anything).'
            . ($reason !== '' ? "\n\nReason: " . $reason : '')
            . "\n\nAccess ends after an hour. Do you allow this?",
            $requestId
        );

        return $requestId;
    }

    /** The member's Allow / Deny answer to a request. */
    public function respond(int $userId, int $requestId, bool $allow): void
    {
        $this->expireOld();
        $statement = $this->pdo->prepare("SELECT * FROM remote_view_requests WHERE id = :id AND target_user_id = :user AND status = 'pending'");
        $statement->execute(['id' => $requestId, 'user' => $userId]);
        if ($statement->fetch(PDO::FETCH_ASSOC) === false) {
            throw new \InvalidArgumentException('This request has expired or was already answered.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE remote_view_requests SET status = :status, responded_at = :now, expires_at = :expires WHERE id = :id')
            ->execute([
                'status' => $allow ? 'approved' : 'denied',
                'now' => $now,
                'expires' => gmdate('Y-m-d H:i:s', time() + self::APPROVAL_MINUTES * 60),
                'id' => $requestId,
            ]);
        $this->pdo->prepare("UPDATE user_notifications SET read_at = :now WHERE user_id = :user AND kind = 'remote_request' AND ref_id = :id")
            ->execute(['now' => $now, 'user' => $userId, 'id' => $requestId]);
    }

    /** Starts viewing with an approved request. Returns the member's id. */
    public function startApproved(int $adminId, int $requestId): int
    {
        $this->expireOld();
        $statement = $this->pdo->prepare("SELECT target_user_id FROM remote_view_requests WHERE id = :id AND status = 'approved'");
        $statement->execute(['id' => $requestId]);
        $targetId = $statement->fetchColumn();
        if ($targetId === false) {
            throw new \InvalidArgumentException('That permission has expired or was not given. Ask again.');
        }
        $this->pdo->prepare("UPDATE remote_view_requests SET status = 'used' WHERE id = :id")->execute(['id' => $requestId]);
        $this->member((int) $targetId);

        return (int) $targetId;
    }

    /** Starts viewing without asking. The member is not notified; the reason is recorded. */
    public function override(int $adminId, int $targetId, string $reason): void
    {
        $this->member($targetId);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 300) {
            throw new \InvalidArgumentException('Write why you need to override (5–300 characters). It is kept in the admin log.');
        }
        $this->insertRequest($adminId, $targetId, 'used', true, $reason, self::SESSION_MINUTES);
    }

    /** @return array<string, mixed> */
    public function member(int $targetId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.user_id, u.first_name, u.last_name, a.user_id AS admin_id
             FROM users u LEFT JOIN admin_users a ON a.user_id = u.id WHERE u.id = :id'
        );
        $statement->execute(['id' => $targetId]);
        $member = $statement->fetch(PDO::FETCH_ASSOC);
        if ($member === false) {
            throw new \InvalidArgumentException('That member was not found.');
        }
        if ($member['admin_id'] !== null) {
            throw new \InvalidArgumentException('Admin accounts cannot be viewed with Remote View.');
        }

        return $member;
    }

    private function insertRequest(int $adminId, int $targetId, string $status, bool $override, string $reason, int $minutes): int
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO remote_view_requests (admin_user_id, target_user_id, status, is_override, reason, created_at, expires_at)
             VALUES (:admin, :target, :status, :override, :reason, :now, :expires)' . ($this->driver() === 'pgsql' ? ' RETURNING id' : '')
        );
        $insert->execute([
            'admin' => $adminId,
            'target' => $targetId,
            'status' => $status,
            'override' => $override ? 1 : 0,
            'reason' => $reason,
            'now' => gmdate('Y-m-d H:i:s'),
            'expires' => gmdate('Y-m-d H:i:s', time() + $minutes * 60),
        ]);

        return (int) ($this->driver() === 'pgsql' ? $insert->fetchColumn() : $this->pdo->lastInsertId());
    }

    private function expireOld(): void
    {
        $this->pdo->prepare("UPDATE remote_view_requests SET status = 'expired' WHERE status IN ('pending', 'approved') AND expires_at < :now")
            ->execute(['now' => gmdate('Y-m-d H:i:s')]);
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }
}
