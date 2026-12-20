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

    public const SUPPORT_LEVELS = [
        '24_hour' => '24 Hour Customer Support',
        'limited' => 'Limited Customer Support',
        'none' => 'No Customer Support',
    ];

    /**
     * Every plan, cheapest first. Plans are created and edited in Admin → Settings → Plans;
     * nothing about prices or limits is hardcoded.
     *
     * @return list<array<string, mixed>>
     */
    public function all(bool $includeAdminPlan = false): array
    {
        $where = $includeAdminPlan ? '' : " WHERE plan_key <> 'admin'";
        try {
            $rows = $this->pdo->query(
                'SELECT plan_key, display_name, description, is_free, price_cents, yearly_price_cents, billing_interval,
                        storage_quota_bytes, ai_budget_tokens, team_seats, free_app_downloads, paid_app_downloads,
                        support_level, team_messaging, sort_order, enabled
                 FROM membership_plans' . $where . ' ORDER BY sort_order, price_cents, plan_key'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            // The plan-builder migration has not run yet (Admin → System Overview → Fix). Keep working with defaults.
            $rows = $this->pdo->query(
                'SELECT plan_key, display_name, price_cents, billing_interval, storage_quota_bytes, ai_budget_tokens,
                        team_seats, enabled
                 FROM membership_plans' . $where . ' ORDER BY price_cents, plan_key'
            )->fetchAll(PDO::FETCH_ASSOC);
        }

        $bestValue = $this->bestValueKey();

        return array_map(fn (array $row): array => $this->normalize($row) + ['best_value' => (string) $row['plan_key'] === $bestValue], $rows);
    }

    /** The one plan marked "Best Value" (Admin → Settings → Plans), or null. Stored as a single setting, so there can only ever be one. */
    public function bestValueKey(): ?string
    {
        try {
            $statement = $this->pdo->prepare('SELECT value_text FROM platform_settings WHERE setting_key = :key');
            $statement->execute(['key' => 'best_value_plan']);
            $value = $statement->fetchColumn();

            return is_string($value) && $value !== '' ? $value : null;
        } catch (\PDOException) {
            return null;
        }
    }

    /** Marks $planKey as Best Value (moving it from any other plan), or clears it with null. */
    public function setBestValue(?string $planKey): void
    {
        if ($planKey !== null) {
            if ($planKey === 'admin') {
                throw new \InvalidArgumentException('The Admin plan can\'t be Best Value.');
            }
            $this->get($planKey);
        }
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare('UPDATE platform_settings SET value_text = :value, updated_at = :now WHERE setting_key = :key');
        $update->execute(['value' => $planKey ?? '', 'now' => $now, 'key' => 'best_value_plan']);
        if ($update->rowCount() === 0) {
            $this->pdo->prepare('INSERT INTO platform_settings (setting_key, value_text, updated_at) VALUES (:key, :value, :now)')
                ->execute(['key' => 'best_value_plan', 'value' => $planKey ?? '', 'now' => $now]);
        }
    }

    /** @return array<string, mixed> */
    public function get(string $planKey): array
    {
        foreach ($this->all(true) as $plan) {
            if ($plan['plan_key'] === $planKey) {
                return $plan;
            }
        }

        throw new RuntimeException('The membership plan is not configured.');
    }

    /** Plans members can choose on the Billing page. @return list<array<string, mixed>> */
    public function available(): array
    {
        return array_values(array_filter($this->all(), static fn (array $plan): bool => $plan['enabled']));
    }

    /** The plan whose features apply to this account (Admins always get the Admin plan). @return array<string, mixed> */
    public function planForUser(int $userId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT CASE WHEN a.user_id IS NOT NULL THEN 'admin' ELSE m.plan_key END
             FROM users u LEFT JOIN memberships m ON m.user_id = u.id LEFT JOIN admin_users a ON a.user_id = u.id
             WHERE u.id = :user_id"
        );
        $statement->execute(['user_id' => $userId]);
        $planKey = $statement->fetchColumn();
        try {
            return $this->get(is_string($planKey) && $planKey !== '' ? $planKey : 'free');
        } catch (RuntimeException) {
            return $this->get('free');
        }
    }

    /** True when the account's plan turns the feature on (see the feature names in normalize()). */
    public function allows(int $userId, string $feature): bool
    {
        $plan = $this->planForUser($userId);

        return match ($feature) {
            'free_app_downloads', 'paid_app_downloads', 'team_messaging' => (bool) $plan[$feature],
            'support' => $plan['support_level'] !== 'none',
            default => false,
        };
    }

    public static function isPaid(array $plan): bool
    {
        return !$plan['is_free'] && $plan['price_cents'] > 0 && $plan['plan_key'] !== 'admin';
    }

    /**
     * Creates a plan from the Admin form. The plan key is generated once and never changes.
     *
     * @param array<string, mixed> $input see validate()
     */
    public function create(array $input): string
    {
        $plan = $this->validate($input);
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($plan['display_name'])), '-');
        $base = substr($base !== '' ? $base : 'plan', 0, 40);
        $check = $this->pdo->prepare('SELECT 1 FROM membership_plans WHERE plan_key = :plan_key');
        $planKey = $base;
        for ($attempt = 0; ; $attempt++) {
            $check->execute(['plan_key' => $planKey]);
            if ($check->fetchColumn() === false && !in_array($planKey, ['admin', 'free', 'pro'], true)) {
                break;
            }
            if ($attempt > 20) {
                throw new RuntimeException('Could not create a unique plan key. Try another title.');
            }
            $planKey = $base . '-' . bin2hex(random_bytes(2));
        }
        $order = (int) $this->pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM membership_plans WHERE plan_key <> 'admin'")->fetchColumn();

        $this->pdo->prepare(
            'INSERT INTO membership_plans
                (plan_key, display_name, description, is_free, price_cents, yearly_price_cents, billing_interval,
                 storage_quota_bytes, ai_budget_cents, ai_budget_tokens, team_seats, free_app_downloads, paid_app_downloads,
                 support_level, team_messaging, sort_order, enabled, updated_at)
             VALUES (:plan_key, :display_name, :description, :is_free, :price_cents, :yearly_price_cents, :billing_interval,
                 :storage_quota_bytes, 0, :ai_budget_tokens, :team_seats, :free_app_downloads, :paid_app_downloads,
                 :support_level, :team_messaging, :sort_order, :enabled, :updated_at)'
        )->execute($this->row($plan) + ['plan_key' => $planKey, 'sort_order' => $order + 10]);

        return $planKey;
    }

    /** Saves an existing plan from the Admin form and updates current members' storage and tokens. */
    public function save(string $planKey, array $input): void
    {
        if ($planKey === 'admin') {
            throw new \InvalidArgumentException('The Admin plan is managed automatically.');
        }
        $this->get($planKey);
        $plan = $this->validate($input);
        if ($planKey === 'free' && (!$plan['is_free'] || !$plan['enabled'])) {
            throw new \InvalidArgumentException('The default free plan must stay free and available, because new members join it.');
        }

        $this->pdo->prepare(
            'UPDATE membership_plans
             SET display_name = :display_name, description = :description, is_free = :is_free, price_cents = :price_cents,
                 yearly_price_cents = :yearly_price_cents, billing_interval = :billing_interval,
                 storage_quota_bytes = :storage_quota_bytes, ai_budget_tokens = :ai_budget_tokens, team_seats = :team_seats,
                 free_app_downloads = :free_app_downloads, paid_app_downloads = :paid_app_downloads,
                 support_level = :support_level, team_messaging = :team_messaging, enabled = :enabled, updated_at = :updated_at
             WHERE plan_key = :plan_key'
        )->execute($this->row($plan) + ['plan_key' => $planKey]);
        $this->applyToMembers($planKey);
    }

    /** The Available checkbox in Admin → Settings → Plans. */
    public function setAvailable(string $planKey, bool $available): void
    {
        if ($planKey === 'admin' || ($planKey === 'free' && !$available)) {
            throw new \InvalidArgumentException('The default free plan must stay available, because new members join it.');
        }
        $this->get($planKey);
        $this->pdo->prepare('UPDATE membership_plans SET enabled = :enabled, updated_at = :now WHERE plan_key = :plan_key')
            ->execute(['enabled' => $available ? 1 : 0, 'now' => gmdate('Y-m-d H:i:s'), 'plan_key' => $planKey]);
    }

    /** Copies a plan as a hidden draft titled "… (copy)". Returns the new plan key. */
    public function duplicate(string $planKey): string
    {
        if ($planKey === 'admin') {
            throw new \InvalidArgumentException('The Admin plan can\'t be copied.');
        }
        $plan = $this->get($planKey);

        return $this->create([
            'display_name' => mb_substr($plan['display_name'] . ' (copy)', 0, 60),
            'description' => $plan['description'],
            'is_free' => !self::isPaid($plan),
            'monthly_price_cents' => $plan['price_cents'],
            'yearly_price_cents' => $plan['yearly_price_cents'],
            'storage_gb' => max(1, (int) round($plan['storage_quota_bytes'] / self::BYTES_PER_GIGABYTE)),
            'ai_tokens' => $plan['ai_budget_tokens'],
            'team_seats' => $plan['team_seats'],
            'free_app_downloads' => $plan['free_app_downloads'],
            'paid_app_downloads' => $plan['paid_app_downloads'],
            'support_level' => $plan['support_level'],
            'team_messaging' => $plan['team_messaging'],
            'enabled' => false,
        ]);
    }

    public function memberCount(string $planKey): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM memberships WHERE plan_key = :plan_key');
        $statement->execute(['plan_key' => $planKey]);

        return (int) $statement->fetchColumn();
    }

    /** Deletes a plan nobody is on. The built-in Starter (free), PRO (pro) and Admin plans can't be deleted. */
    public function delete(string $planKey): void
    {
        if (in_array($planKey, ['free', 'pro', 'admin'], true)) {
            throw new \InvalidArgumentException('This built-in plan can\'t be deleted. Untick Available to hide it instead.');
        }
        $plan = $this->get($planKey);
        $members = $this->memberCount($planKey);
        if ($members > 0) {
            throw new \InvalidArgumentException($plan['display_name'] . ' has ' . $members . ' member(s). Untick Available to stop new sign-ups; it can be deleted once nobody is on it.');
        }
        $this->pdo->prepare('DELETE FROM membership_plans WHERE plan_key = :plan_key')->execute(['plan_key' => $planKey]);
        if ($this->bestValueKey() === $planKey) {
            $this->setBestValue(null);
        }
    }

    /** Kept for older callers and tests: price, storage, tokens, seats and availability only. */
    public function update(
        string $planKey,
        int $priceCents,
        int $storageGigabytes,
        int $aiBudgetTokens,
        int $teamSeats,
        bool $enabled
    ): void {
        $current = $this->get($planKey);
        $isFree = $planKey === 'free' || $priceCents === 0;
        if ($planKey === 'admin' || ($planKey === 'free' && ($priceCents !== 0 || !$enabled))
            || (!$isFree && ($priceCents < 100 || $priceCents > 99999999))) {
            throw new \InvalidArgumentException('Enter valid plan pricing and limits.');
        }
        $this->save($planKey, [
            'display_name' => $current['display_name'],
            'description' => $current['description'],
            'is_free' => $isFree,
            'monthly_price_cents' => $priceCents,
            'yearly_price_cents' => $current['yearly_price_cents'],
            'storage_gb' => $storageGigabytes,
            'ai_tokens' => $aiBudgetTokens,
            'team_seats' => $teamSeats,
            'free_app_downloads' => $current['free_app_downloads'],
            'paid_app_downloads' => $current['paid_app_downloads'],
            'support_level' => $current['support_level'],
            'team_messaging' => $current['team_messaging'],
            'enabled' => $enabled,
        ]);
    }

    /** @return array<string, mixed> */
    private function validate(array $input): array
    {
        $name = trim((string) ($input['display_name'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $isFree = (bool) ($input['is_free'] ?? false);
        $monthly = (int) ($input['monthly_price_cents'] ?? 0);
        $yearlyInput = $input['yearly_price_cents'] ?? null;
        $yearly = $yearlyInput === null || $yearlyInput === '' ? null : (int) $yearlyInput;
        $storage = (int) ($input['storage_gb'] ?? 0);
        $tokens = (int) ($input['ai_tokens'] ?? 0);
        $seats = (int) ($input['team_seats'] ?? 0);
        $support = (string) ($input['support_level'] ?? 'limited');

        if ($name === '' || mb_strlen($name) > 60) {
            throw new \InvalidArgumentException('Give the plan a title of up to 60 characters.');
        }
        if (mb_strlen($description) > 1000) {
            throw new \InvalidArgumentException('Keep the description under 1,000 characters.');
        }
        if (!$isFree && ($monthly < 100 || $monthly > 99999999)) {
            throw new \InvalidArgumentException('A paid plan needs a monthly price of at least $1.00.');
        }
        if (!$isFree && $yearly !== null && ($yearly < 100 || $yearly > 999999999)) {
            throw new \InvalidArgumentException('Enter a yearly price of at least $1.00, or leave it empty for monthly only.');
        }
        if ($storage < 1 || $storage > 100000 || $tokens < 0 || $tokens > 100000000 || $seats < 0 || $seats > 10000) {
            throw new \InvalidArgumentException('Enter storage (1–100,000 GB), tokens (0–100,000,000) and team seats (0–10,000).');
        }
        if (!array_key_exists($support, self::SUPPORT_LEVELS)) {
            throw new \InvalidArgumentException('Choose a support level.');
        }

        return [
            'display_name' => $name,
            'description' => $description,
            'is_free' => $isFree,
            'price_cents' => $isFree ? 0 : $monthly,
            'yearly_price_cents' => $isFree ? null : $yearly,
            'billing_interval' => $isFree ? 'none' : 'month',
            'storage_quota_bytes' => $storage * self::BYTES_PER_GIGABYTE,
            'ai_budget_tokens' => $tokens,
            'team_seats' => $seats,
            'free_app_downloads' => (bool) ($input['free_app_downloads'] ?? false),
            'paid_app_downloads' => (bool) ($input['paid_app_downloads'] ?? false),
            'support_level' => $support,
            'team_messaging' => (bool) ($input['team_messaging'] ?? false),
            'enabled' => (bool) ($input['enabled'] ?? false),
        ];
    }

    /** @return array<string, int|string|null> */
    private function row(array $plan): array
    {
        return [
            'display_name' => $plan['display_name'],
            'description' => $plan['description'],
            'is_free' => $plan['is_free'] ? 1 : 0,
            'price_cents' => $plan['price_cents'],
            'yearly_price_cents' => $plan['yearly_price_cents'],
            'billing_interval' => $plan['billing_interval'],
            'storage_quota_bytes' => $plan['storage_quota_bytes'],
            'ai_budget_tokens' => $plan['ai_budget_tokens'],
            'team_seats' => $plan['team_seats'],
            'free_app_downloads' => $plan['free_app_downloads'] ? 1 : 0,
            'paid_app_downloads' => $plan['paid_app_downloads'] ? 1 : 0,
            'support_level' => $plan['support_level'],
            'team_messaging' => $plan['team_messaging'] ? 1 : 0,
            'enabled' => $plan['enabled'] ? 1 : 0,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /** @return array<string, mixed> */
    private function normalize(array $row): array
    {
        $key = (string) $row['plan_key'];

        return [
            'plan_key' => $key,
            'display_name' => (string) $row['display_name'],
            'description' => (string) ($row['description'] ?? ''),
            'is_free' => isset($row['is_free']) ? (bool) $row['is_free'] : (int) $row['price_cents'] === 0,
            'price_cents' => (int) $row['price_cents'],
            'yearly_price_cents' => isset($row['yearly_price_cents']) ? (int) $row['yearly_price_cents'] : null,
            'billing_interval' => (string) $row['billing_interval'],
            'storage_quota_bytes' => (int) $row['storage_quota_bytes'],
            'ai_budget_tokens' => (int) $row['ai_budget_tokens'],
            'team_seats' => (int) $row['team_seats'],
            'free_app_downloads' => (bool) ($row['free_app_downloads'] ?? true),
            'paid_app_downloads' => (bool) ($row['paid_app_downloads'] ?? true),
            'support_level' => (string) ($row['support_level'] ?? ($key === 'free' ? 'limited' : '24_hour')),
            'team_messaging' => (bool) ($row['team_messaging'] ?? true),
            'sort_order' => (int) ($row['sort_order'] ?? 0),
            'enabled' => (bool) $row['enabled'],
        ];
    }

    private function applyToMembers(string $planKey): void
    {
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
