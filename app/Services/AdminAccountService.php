<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Gives admin accounts the same features as a paid Host account, on the hidden "admin" plan:
 * 100 GB of storage and up to 15 Team Members. The plan costs nothing, so it never counts as revenue,
 * but everywhere else (Team, shared drives, Calendar, Members) it counts as a paid account.
 */
final class AdminAccountService
{
    public const PLAN_KEY = 'admin';
    public const STORAGE_BYTES = 107374182400;
    public const TEAM_SEATS = 15;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Puts an admin account on the admin plan if it isn't already (for admins made before this existed). Returns true if it changed. */
    public function ensureAdminPlan(int $userId): bool
    {
        $current = $this->pdo->prepare('SELECT plan_key, status FROM memberships WHERE user_id = :user_id');
        $current->execute(['user_id' => $userId]);
        $row = $current->fetch(PDO::FETCH_ASSOC);
        if ($row !== false && $row['plan_key'] === self::PLAN_KEY && $row['status'] === 'active') {
            return false;
        }
        if ($row === false) {
            $now = gmdate('Y-m-d H:i:s');
            $this->pdo->prepare(
                'INSERT INTO memberships (user_id, plan_key, status, cancel_at_period_end, created_at, updated_at)
                 VALUES (:user_id, :plan_key, :status, 0, :now, :now)'
            )->execute(['user_id' => $userId, 'plan_key' => self::PLAN_KEY, 'status' => 'active', 'now' => $now]);
        }
        $this->applyAdminPlan($userId);

        return true;
    }

    /** Every admin account: makes sure it is on the admin plan. Returns how many changed. */
    public function ensureAllAdmins(): int
    {
        $changed = 0;
        foreach ($this->pdo->query('SELECT user_id FROM admin_users')->fetchAll(PDO::FETCH_COLUMN) as $userId) {
            $changed += $this->ensureAdminPlan((int) $userId) ? 1 : 0;
        }

        return $changed;
    }

    /** Moves the account onto the admin plan. The team is created when the admin first opens Team. */
    public function applyAdminPlan(int $userId): void
    {
        $plan = (new MembershipPlanService($this->pdo))->get(self::PLAN_KEY);
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare(
            'UPDATE memberships SET plan_key = :plan_key, status = :status, cancel_at_period_end = 0, updated_at = :updated_at
             WHERE user_id = :user_id'
        )->execute(['plan_key' => self::PLAN_KEY, 'status' => 'active', 'updated_at' => $now, 'user_id' => $userId]);
        (new MembershipPlanService($this->pdo))->synchronizeStorageQuota($userId, $plan['storage_quota_bytes']);
        $this->pdo->prepare('UPDATE ai_budgets SET budget_tokens = :tokens, updated_at = :updated_at WHERE user_id = :user_id')
            ->execute(['tokens' => $plan['ai_budget_tokens'], 'updated_at' => $now, 'user_id' => $userId]);
    }
}
