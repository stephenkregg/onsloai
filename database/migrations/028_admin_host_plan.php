<?php

declare(strict_types=1);

// Adds the hidden "admin" plan (100 GB storage, up to 15 Team Members) and moves every admin onto it,
// so admin accounts work like any other paid Host account.
return static function (PDO $pdo): void {
    $pro = $pdo->query("SELECT ai_budget_cents, ai_budget_tokens FROM membership_plans WHERE plan_key = 'pro'")
        ->fetch(PDO::FETCH_ASSOC) ?: ['ai_budget_cents' => 0, 'ai_budget_tokens' => 0];
    $exists = $pdo->query("SELECT 1 FROM membership_plans WHERE plan_key = 'admin'")->fetchColumn();
    if ($exists === false) {
        $pdo->prepare(
            'INSERT INTO membership_plans
                (plan_key, display_name, price_cents, billing_interval, storage_quota_bytes, ai_budget_cents, ai_budget_tokens, team_seats, enabled, updated_at)
             VALUES (:plan_key, :display_name, 0, :interval, :storage, :ai_cents, :ai_tokens, :seats, 0, :updated_at)'
        )->execute([
            'plan_key' => 'admin',
            'display_name' => 'Admin',
            'interval' => 'none',
            'storage' => App\Services\AdminAccountService::STORAGE_BYTES,
            'ai_cents' => (int) $pro['ai_budget_cents'],
            'ai_tokens' => (int) $pro['ai_budget_tokens'],
            'seats' => App\Services\AdminAccountService::TEAM_SEATS,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    $admins = $pdo->query('SELECT a.user_id FROM admin_users a JOIN memberships m ON m.user_id = a.user_id')
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($admins as $adminId) {
        (new App\Services\AdminAccountService($pdo))->applyAdminPlan((int) $adminId);
    }
};
