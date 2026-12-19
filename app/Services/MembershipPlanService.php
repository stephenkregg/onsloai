<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

final class MembershipPlanService
{
    private const BYTES_PER_GIGABYTE = 1073741824;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array{plan_key: string, display_name: string, price_cents: int, billing_interval: string, storage_quota_bytes: int, ai_budget_tokens: int, team_seats: int, enabled: bool}> */
    public function all(bool $includeAdminPlan = false): array
    {
        $rows = $this->pdo->query(
            'SELECT plan_key, display_name, price_cents, billing_interval, storage_quota_bytes,
                    ai_budget_tokens, team_seats, enabled
             FROM membership_plans' . ($includeAdminPlan ? '' : " WHERE plan_key <> 'admin'") . '
             ORDER BY price_cents, plan_key'
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $row): array => [
            'plan_key' => (string) $row['plan_key'],
            'display_name' => (string) $row['display_name'],
            'price_cents' => (int) $row['price_cents'],
            'billing_interval' => (string) $row['billing_interval'],
            'storage_quota_bytes' => (int) $row['storage_quota_bytes'],
            'ai_budget_tokens' => (int) $row['ai_budget_tokens'],
            'team_seats' => (int) $row['team_seats'],
            'enabled' => (bool) $row['enabled'],
        ], $rows);
    }

    /** @return array{plan_key: string, display_name: string, price_cents: int, billing_interval: string, storage_quota_bytes: int, ai_budget_tokens: int, team_seats: int, enabled: bool} */
    public function get(string $planKey): array
    {
        foreach ($this->all(true) as $plan) {
            if ($plan['plan_key'] === $planKey) {
                return $plan;
            }
        }

        throw new RuntimeException('The membership plan is not configured.');
    }

    public function update(
        string $planKey,
        int $priceCents,
        int $storageGigabytes,
        int $aiBudgetTokens,
        int $teamSeats,
        bool $enabled
    ): void {
        if (!in_array($planKey, ['free', 'pro'], true)
            || ($planKey === 'free' && ($priceCents !== 0 || !$enabled))
            || ($planKey === 'pro' && ($priceCents < 100 || $priceCents > 99999999))
            || $storageGigabytes < 1 || $storageGigabytes > 100000
            || $aiBudgetTokens < 0 || $aiBudgetTokens > 100000000
            || $teamSeats < 0 || $teamSeats > 10000) {
            throw new \InvalidArgumentException('Enter valid plan pricing and limits.');
        }

        $statement = $this->pdo->prepare(
            'UPDATE membership_plans
             SET price_cents = :price_cents,
                 storage_quota_bytes = :storage_quota_bytes,
                 ai_budget_tokens = :ai_budget_tokens,
                 team_seats = :team_seats,
                 enabled = :enabled,
                 updated_at = :updated_at
             WHERE plan_key = :plan_key'
        );
        $statement->execute([
            'price_cents' => $priceCents,
            'storage_quota_bytes' => $storageGigabytes * 1073741824,
            'ai_budget_tokens' => $aiBudgetTokens,
            'team_seats' => $teamSeats,
            'enabled' => $enabled ? 1 : 0,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'plan_key' => $planKey,
        ]);
        if ($statement->rowCount() === 0) {
            $check = $this->pdo->prepare('SELECT 1 FROM membership_plans WHERE plan_key = :plan_key');
            $check->execute(['plan_key' => $planKey]);
            if ($check->fetchColumn() === false) {
                throw new RuntimeException('The membership plan is not configured.');
            }
        }

        $plan = $this->get($planKey);
        $users = $this->pdo->prepare('SELECT user_id FROM memberships WHERE plan_key = :plan_key');
        $users->execute(['plan_key' => $planKey]);
        foreach ($users->fetchAll(PDO::FETCH_COLUMN) as $userId) {
            $this->synchronizeStorageQuota((int) $userId, $plan['storage_quota_bytes']);
        }
        $this->pdo->prepare(
            'UPDATE ai_budgets SET budget_tokens = :budget_tokens, updated_at = :updated_at
             WHERE user_id IN (SELECT user_id FROM memberships WHERE plan_key = :plan_key)'
        )->execute([
            'budget_tokens' => $plan['ai_budget_tokens'],
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'plan_key' => $planKey,
        ]);
    }

    public function synchronizeStorageQuota(int $userId, int $quotaBytes): void
    {
        if ($userId < 1 || $quotaBytes < 0) {
            throw new \InvalidArgumentException('A valid user and storage quota are required.');
        }

        $addOn = $this->pdo->prepare(
            'SELECT COALESCE(SUM(storage_gigabytes), 0)
             FROM storage_addon_subscriptions
             WHERE user_id = :user_id
               AND (status IN (:active, :trialing)
                    OR (status = :past_due AND current_period_end > :now))'
        );
        $addOn->execute([
            'user_id' => $userId,
            'active' => 'active',
            'trialing' => 'trialing',
            'past_due' => 'past_due',
            'now' => gmdate('Y-m-d H:i:s'),
        ]);
        $quotaBytes += (int) $addOn->fetchColumn() * self::BYTES_PER_GIGABYTE;

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->prepare(
                'UPDATE storage_accounts SET quota_bytes = :quota_bytes, updated_at = :updated_at
                 WHERE user_id = :user_id'
            )->execute([
                'quota_bytes' => $quotaBytes,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'user_id' => $userId,
            ]);

            $primary = $this->pdo->prepare(
                'SELECT id, used_bytes FROM storage_drives
                 WHERE owner_user_id = :user_id AND drive_number = 1'
            );
            $primary->execute(['user_id' => $userId]);
            $drive = $primary->fetch(PDO::FETCH_ASSOC);
            if ($drive === false) {
                throw new RuntimeException('The primary storage drive is not configured.');
            }
            $secondary = $this->pdo->prepare(
                'SELECT COALESCE(SUM(quota_bytes), 0) FROM storage_drives
                 WHERE owner_user_id = :user_id AND drive_number <> 1'
            );
            $secondary->execute(['user_id' => $userId]);
            $primaryQuota = max((int) $drive['used_bytes'], $quotaBytes - (int) $secondary->fetchColumn());
            $this->pdo->prepare(
                'UPDATE storage_drives SET quota_bytes = :quota_bytes, updated_at = :updated_at WHERE id = :id'
            )->execute([
                'quota_bytes' => $primaryQuota,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'id' => $drive['id'],
            ]);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
