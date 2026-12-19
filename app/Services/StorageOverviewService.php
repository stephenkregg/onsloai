<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use PDO;

/** Super Admin → USD (User Storage Drives): storage used by GB, by member, and plans vs actual use. */
final class StorageOverviewService
{
    public const PER_PAGE = 50;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $totals = $this->pdo->query(
            'SELECT COUNT(*) AS members, COALESCE(SUM(used_bytes), 0) AS used, COALESCE(SUM(quota_bytes), 0) AS quota,
                    SUM(CASE WHEN quota_bytes > 0 AND used_bytes * 100 >= quota_bytes * 80 THEN 1 ELSE 0 END) AS near_full
             FROM storage_accounts'
        )->fetch(PDO::FETCH_ASSOC);
        $drives = (int) $this->pdo->query('SELECT COUNT(*) FROM storage_drives')->fetchColumn();
        $byPlan = $this->pdo->query(
            "SELECT COALESCE(p.display_name, m.plan_key, 'Free') AS plan, COALESCE(p.storage_quota_bytes, 0) AS plan_quota,
                    COUNT(*) AS members, COALESCE(SUM(s.quota_bytes), 0) AS allocated, COALESCE(SUM(s.used_bytes), 0) AS used
             FROM storage_accounts s LEFT JOIN memberships m ON m.user_id = s.user_id LEFT JOIN membership_plans p ON p.plan_key = m.plan_key
             GROUP BY COALESCE(p.display_name, m.plan_key, 'Free'), COALESCE(p.storage_quota_bytes, 0)
             ORDER BY plan_quota"
        )->fetchAll(PDO::FETCH_ASSOC);
        $addons = $this->pdo->query(
            "SELECT storage_gigabytes, COUNT(*) AS members FROM storage_addon_subscriptions
             WHERE status IN ('active', 'trialing', 'past_due') GROUP BY storage_gigabytes ORDER BY storage_gigabytes"
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'members' => (int) $totals['members'],
            'used' => (int) $totals['used'],
            'quota' => (int) $totals['quota'],
            'near_full' => (int) $totals['near_full'],
            'drives' => $drives,
            'by_plan' => $byPlan,
            'addons' => $addons,
            'driver' => strtolower(trim((string) Env::get('APP_STORAGE_DRIVER', 'local'))) ?: 'local',
        ];
    }

    /** @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int} */
    public function members(string $query, string $sort, int $page): array
    {
        $where = '';
        $params = [];
        if ($query !== '') {
            $name = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? "CONCAT(u.first_name, ' ', u.last_name)" : "u.first_name || ' ' || u.last_name";
            $where = " WHERE (LOWER(u.user_id) LIKE :q OR LOWER(u.email) LIKE :q2 OR LOWER({$name}) LIKE :q3)";
            $like = '%' . strtolower($query) . '%';
            $params = ['q' => $like, 'q2' => $like, 'q3' => $like];
        }
        $order = match ($sort) {
            'percent' => 'CASE WHEN s.quota_bytes > 0 THEN s.used_bytes * 1.0 / s.quota_bytes ELSE 0 END DESC',
            'name' => 'u.first_name, u.last_name',
            default => 's.used_bytes DESC',
        };
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM storage_accounts s JOIN users u ON u.id = s.user_id' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $statement = $this->pdo->prepare(
            "SELECT u.id, u.user_id, u.first_name, u.last_name, u.is_demo, s.used_bytes, s.quota_bytes,
                    COALESCE(p.display_name, m.plan_key, 'Free') AS plan, COALESCE(p.storage_quota_bytes, 0) AS plan_quota,
                    (SELECT COUNT(*) FROM storage_drives d WHERE d.owner_user_id = u.id) AS drives
             FROM storage_accounts s JOIN users u ON u.id = s.user_id
             LEFT JOIN memberships m ON m.user_id = u.id LEFT JOIN membership_plans p ON p.plan_key = m.plan_key"
            . $where . ' ORDER BY ' . $order . ' LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE)
        );
        $statement->execute($params);

        return ['rows' => $statement->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }
}
