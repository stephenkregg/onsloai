<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/** Admin tools for browsing, editing, messaging, and deleting members. */
final class MemberAdminService
{
    public const FILTERS = [
        'all' => 'All members',
        'free' => 'Free',
        'paid' => 'Paid',
        'hosts' => 'Host Members',
        'team' => 'Team Members',
        'suspended' => 'Suspended',
        'deleted' => 'Deleted',
    ];
    public const PER_PAGE = 50;
    private const ONLINE_SECONDS = 300;

    private const MEMBER_TYPE_SQL = "CASE
            WHEN a.user_id IS NOT NULL THEN 'Admin'
            WHEN tm.role_key = 'host' THEN 'Host Member'
            WHEN tm.role_key = 'member' THEN 'Team Member'
            WHEN m.plan_key = 'admin' OR p.price_cents > 0 THEN 'Paid Member'
            ELSE 'Free Member' END";

    private const FROM_SQL = ' FROM users u
            LEFT JOIN admin_users a ON a.user_id = u.id
            LEFT JOIN memberships m ON m.user_id = u.id
            LEFT JOIN membership_plans p ON p.plan_key = m.plan_key
            LEFT JOIN team_members tm ON tm.user_id = u.id';

    public function __construct(
        private readonly PDO $pdo,
        private readonly StorageProvisioner $storage
    ) {
    }

    /** @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int} */
    public function search(string $filter, string $query, int $page): array
    {
        [$where, $params] = $this->conditions($filter, $query);
        $count = $this->pdo->prepare('SELECT COUNT(*)' . self::FROM_SQL . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);

        $statement = $this->pdo->prepare(
            'SELECT u.id, u.user_id, u.first_name, u.last_name, u.email, u.account_status, u.last_seen_at, u.is_demo,
                    COALESCE(p.display_name, m.plan_key) AS plan_name, m.status AS membership_status, '
            . self::MEMBER_TYPE_SQL . ' AS member_type'
            . self::FROM_SQL . $where
            . ' ORDER BY u.created_at DESC, u.id DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE)
        );
        $statement->execute($params);
        $rows = array_map(fn (array $row): array => $row + ['online' => $this->isOnline($row['last_seen_at'])], $statement->fetchAll(PDO::FETCH_ASSOC));

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return array<string, int> */
    public function filterCounts(): array
    {
        $counts = [];
        foreach (array_keys(self::FILTERS) as $filter) {
            if ($filter === 'deleted') {
                $counts[$filter] = (int) $this->pdo->query('SELECT COUNT(*) FROM deleted_users')->fetchColumn();
                continue;
            }
            [$where, $params] = $this->conditions($filter, '');
            $statement = $this->pdo->prepare('SELECT COUNT(*)' . self::FROM_SQL . $where);
            $statement->execute($params);
            $counts[$filter] = (int) $statement->fetchColumn();
        }

        return $counts;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.user_id, u.first_name, u.last_name, u.email, u.account_status, u.last_seen_at, u.is_demo,
                    u.created_at, m.plan_key, COALESCE(p.display_name, m.plan_key) AS plan_name, m.status AS membership_status,
                    m.current_period_end, m.cancel_at_period_end, m.stripe_customer_id, tm.role_key AS team_role, tm.team_id,
                    s.quota_bytes, s.used_bytes, '
            . self::MEMBER_TYPE_SQL . ' AS member_type'
            . self::FROM_SQL . ' LEFT JOIN storage_accounts s ON s.user_id = u.id WHERE u.id = :id'
        );
        $statement->execute(['id' => $id]);
        $member = $statement->fetch(PDO::FETCH_ASSOC);
        if ($member === false) {
            return null;
        }
        $member['online'] = $this->isOnline($member['last_seen_at']);
        $member['team'] = [];
        if ($member['team_id'] !== null) {
            $team = $this->pdo->prepare(
                'SELECT u.id, u.user_id, u.first_name, u.last_name, tm.role_key
                 FROM team_members tm JOIN users u ON u.id = tm.user_id
                 WHERE tm.team_id = :team_id ORDER BY CASE WHEN tm.role_key = \'host\' THEN 0 ELSE 1 END, u.first_name'
            );
            $team->execute(['team_id' => $member['team_id']]);
            $member['team'] = $team->fetchAll(PDO::FETCH_ASSOC);
        }
        $drives = $this->pdo->prepare('SELECT drive_identifier, title, quota_bytes, used_bytes FROM storage_drives WHERE owner_user_id = :id ORDER BY drive_number');
        $drives->execute(['id' => $id]);
        $member['drives'] = $drives->fetchAll(PDO::FETCH_ASSOC);
        $member['last_login'] = $this->scalar(
            "SELECT MAX(created_at) FROM activity_events WHERE user_id = :id AND event_type = 'account.login'",
            ['id' => $id]
        );

        return $member;
    }

    public function update(int $adminId, int $id, string $firstName, string $lastName, string $email, string $status): void
    {
        $member = $this->find($id);
        if ($member === null) {
            throw new \InvalidArgumentException('That member no longer exists.');
        }
        $firstName = trim($firstName);
        $lastName = trim($lastName);
        $email = strtolower(trim($email));
        if ($firstName === '' || $lastName === '' || mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
            throw new \InvalidArgumentException('Enter a first and last name (up to 100 characters each).');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            throw new \InvalidArgumentException('Enter a valid email address.');
        }
        if (!in_array($status, ['active', 'suspended'], true)) {
            throw new \InvalidArgumentException('Choose Active or Suspended.');
        }
        if ($status === 'suspended' && ($member['member_type'] === 'Admin' || $id === $adminId)) {
            throw new \InvalidArgumentException('Admin accounts cannot be suspended.');
        }
        $taken = $this->pdo->prepare('SELECT 1 FROM users WHERE LOWER(email) = :email AND id <> :id');
        $taken->execute(['email' => $email, 'id' => $id]);
        if ($taken->fetchColumn() !== false) {
            throw new \InvalidArgumentException('Another account already uses that email address.');
        }

        $this->pdo->prepare(
            'UPDATE users SET first_name = :first, last_name = :last, email = :email, account_status = :status, updated_at = :now WHERE id = :id'
        )->execute(['first' => $firstName, 'last' => $lastName, 'email' => $email, 'status' => $status, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $id]);

        $changes = [];
        foreach (['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email, 'account_status' => $status] as $field => $value) {
            if ((string) $member[$field] !== $value) {
                $changes[] = $field . ': ' . $member[$field] . ' → ' . $value;
            }
        }
        if ($changes !== []) {
            $this->audit($adminId, 'member.update', (string) $member['user_id'], implode('; ', $changes));
        }
    }

    /** Archives the member's details under Deleted, removes their storage, then deletes the account. */
    public function delete(int $adminId, int $id, string $reason): void
    {
        $member = $this->find($id);
        if ($member === null) {
            throw new \InvalidArgumentException('That member no longer exists.');
        }
        if ($member['member_type'] === 'Admin' || $id === $adminId) {
            throw new \InvalidArgumentException('Admin accounts cannot be deleted here.');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new \InvalidArgumentException('Give a short reason for deleting this member (up to 500 characters).');
        }

        $snapshot = $member;
        unset($snapshot['online']);
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO deleted_users (original_id, user_id, email, first_name, last_name, member_type, snapshot_json, reason, deleted_by, deleted_at)
             VALUES (:original_id, :user_id, :email, :first, :last, :type, :snapshot, :reason, :deleted_by, :deleted_at)'
        )->execute([
            'original_id' => $id,
            'user_id' => $member['user_id'],
            'email' => $member['email'],
            'first' => $member['first_name'],
            'last' => $member['last_name'],
            'type' => $member['member_type'],
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'reason' => $reason,
            'deleted_by' => $adminId,
            'deleted_at' => $now,
        ]);

        $keys = $this->pdo->prepare(
            'SELECT storage_key FROM storage_drives WHERE owner_user_id = :id
             UNION SELECT storage_key FROM storage_accounts WHERE user_id = :id_again'
        );
        $keys->execute(['id' => $id, 'id_again' => $id]);
        foreach (array_unique($keys->fetchAll(PDO::FETCH_COLUMN)) as $storageKey) {
            try {
                $this->storage->removeForUser((string) $storageKey);
            } catch (RuntimeException) {
                // The storage area may already be gone; the account is still removed.
            }
        }
        $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $id]);
        $this->audit($adminId, 'member.delete', (string) $member['user_id'], $member['first_name'] . ' ' . $member['last_name'] . ' (' . $member['email'] . '): ' . $reason);
    }

    public function message(int $adminId, int $id, string $title, string $body): void
    {
        $member = $this->find($id);
        if ($member === null) {
            throw new \InvalidArgumentException('That member no longer exists.');
        }
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || mb_strlen($title) > 200 || $body === '' || mb_strlen($body) > 5000) {
            throw new \InvalidArgumentException('Write a subject (up to 200 characters) and a message (up to 5,000 characters).');
        }
        (new UserNotificationService($this->pdo))->send($id, $adminId, 'admin_message', $title, $body);
        $this->audit($adminId, 'member.message', (string) $member['user_id'], $title);
    }

    /** @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int} */
    public function deleted(string $query, int $page): array
    {
        $where = '';
        $params = [];
        if ($query !== '') {
            $where = ' WHERE LOWER(user_id) LIKE :q OR LOWER(email) LIKE :q2 OR LOWER(first_name || \' \' || last_name) LIKE :q3';
            $like = '%' . strtolower($query) . '%';
            $params = ['q' => $like, 'q2' => $like, 'q3' => $like];
            if ($this->driver() === 'mysql') {
                $where = str_replace("first_name || ' ' || last_name", "CONCAT(first_name, ' ', last_name)", $where);
            }
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM deleted_users' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $statement = $this->pdo->prepare(
            'SELECT id, user_id, first_name, last_name, email, member_type, reason, deleted_at FROM deleted_users' . $where
            . ' ORDER BY deleted_at DESC, id DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE)
        );
        $statement->execute($params);

        return ['rows' => $statement->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return array<string, mixed>|null */
    public function findDeleted(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM deleted_users WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['snapshot'] = json_decode((string) $row['snapshot_json'], true) ?: [];

        return $row;
    }

    public function audit(int $adminId, string $action, ?string $targetUserId, string $detail): void
    {
        $this->pdo->prepare(
            'INSERT INTO admin_audit_log (admin_user_id, action, target_user_id, detail, created_at) VALUES (:admin, :action, :target, :detail, :now)'
        )->execute(['admin' => $adminId, 'action' => $action, 'target' => $targetUserId, 'detail' => mb_substr($detail, 0, 2000), 'now' => gmdate('Y-m-d H:i:s')]);
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function conditions(string $filter, string $query): array
    {
        $where = [];
        $params = [];
        $where[] = match ($filter) {
            'free' => "a.user_id IS NULL AND (m.plan_key IS NULL OR (m.plan_key <> 'admin' AND COALESCE(p.price_cents, 0) = 0))",
            'paid' => "(m.plan_key = 'admin' OR p.price_cents > 0)",
            'hosts' => "tm.role_key = 'host'",
            'team' => "tm.role_key = 'member'",
            'suspended' => "u.account_status = 'suspended'",
            default => '1 = 1',
        };
        if ($query !== '') {
            $name = $this->driver() === 'mysql' ? "CONCAT(u.first_name, ' ', u.last_name)" : "u.first_name || ' ' || u.last_name";
            $where[] = "(LOWER(u.user_id) LIKE :q OR LOWER(u.email) LIKE :q2 OR LOWER({$name}) LIKE :q3)";
            $like = '%' . strtolower($query) . '%';
            $params = ['q' => $like, 'q2' => $like, 'q3' => $like];
        }

        return [' WHERE ' . implode(' AND ', $where), $params];
    }

    private function isOnline(mixed $lastSeen): bool
    {
        $time = is_string($lastSeen) ? strtotime($lastSeen . ' UTC') : false;

        return $time !== false && $time >= time() - self::ONLINE_SECONDS;
    }

    private function scalar(string $sql, array $params): ?string
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $value = $statement->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }
}
