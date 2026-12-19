<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    if ($driver === 'sqlite') {
        $statements = [
            'ALTER TABLE membership_plans ADD COLUMN ai_budget_tokens INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE ai_budgets ADD COLUMN budget_tokens INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE ai_budgets ADD COLUMN spent_tokens INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE ai_budgets ADD COLUMN purchased_tokens INTEGER NOT NULL DEFAULT 0',
            'CREATE TABLE ai_token_purchases (
                purchase_id TEXT PRIMARY KEY,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                package_key TEXT NOT NULL,
                tokens INTEGER NOT NULL,
                amount_cents INTEGER NOT NULL,
                status TEXT NOT NULL,
                stripe_checkout_session_id TEXT UNIQUE,
                checkout_url TEXT,
                expires_at INTEGER,
                created_at TEXT NOT NULL,
                paid_at TEXT
            )',
            'CREATE INDEX ai_token_purchases_user_status ON ai_token_purchases (user_id, status)',
            'CREATE TABLE ai_token_reservations (
                reservation_id TEXT PRIMARY KEY,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                monthly_tokens INTEGER NOT NULL,
                purchased_tokens INTEGER NOT NULL,
                period_starts_at TEXT NOT NULL,
                status TEXT NOT NULL,
                created_at TEXT NOT NULL,
                completed_at TEXT
            )',
            'CREATE INDEX ai_token_reservations_user_status ON ai_token_reservations (user_id, status)',
        ];
    } elseif ($driver === 'mysql') {
        $statements = [
            'ALTER TABLE membership_plans ADD COLUMN ai_budget_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'ALTER TABLE ai_budgets ADD COLUMN budget_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'ALTER TABLE ai_budgets ADD COLUMN spent_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'ALTER TABLE ai_budgets ADD COLUMN purchased_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'CREATE TABLE ai_token_purchases (
                purchase_id VARCHAR(32) PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                package_key VARCHAR(32) NOT NULL,
                tokens BIGINT UNSIGNED NOT NULL,
                amount_cents BIGINT UNSIGNED NOT NULL,
                status VARCHAR(16) NOT NULL,
                stripe_checkout_session_id VARCHAR(255) UNIQUE,
                checkout_url TEXT,
                expires_at BIGINT NULL,
                created_at DATETIME NOT NULL,
                paid_at DATETIME NULL,
                CONSTRAINT ai_token_purchases_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                INDEX ai_token_purchases_user_status (user_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE ai_token_reservations (
                reservation_id VARCHAR(32) PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL,
                monthly_tokens BIGINT UNSIGNED NOT NULL,
                purchased_tokens BIGINT UNSIGNED NOT NULL,
                period_starts_at DATETIME NOT NULL,
                status VARCHAR(16) NOT NULL,
                created_at DATETIME NOT NULL,
                completed_at DATETIME NULL,
                CONSTRAINT ai_token_reservations_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                INDEX ai_token_reservations_user_status (user_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    } elseif ($driver === 'pgsql') {
        $statements = [
            'ALTER TABLE membership_plans ADD COLUMN ai_budget_tokens BIGINT NOT NULL DEFAULT 0',
            'ALTER TABLE ai_budgets ADD COLUMN budget_tokens BIGINT NOT NULL DEFAULT 0',
            'ALTER TABLE ai_budgets ADD COLUMN spent_tokens BIGINT NOT NULL DEFAULT 0',
            'ALTER TABLE ai_budgets ADD COLUMN purchased_tokens BIGINT NOT NULL DEFAULT 0',
            'CREATE TABLE ai_token_purchases (
                purchase_id VARCHAR(32) PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                package_key VARCHAR(32) NOT NULL,
                tokens BIGINT NOT NULL,
                amount_cents BIGINT NOT NULL,
                status VARCHAR(16) NOT NULL,
                stripe_checkout_session_id VARCHAR(255) UNIQUE,
                checkout_url TEXT,
                expires_at BIGINT,
                created_at TIMESTAMP NOT NULL,
                paid_at TIMESTAMP
            )',
            'CREATE INDEX ai_token_purchases_user_status ON ai_token_purchases (user_id, status)',
            'CREATE TABLE ai_token_reservations (
                reservation_id VARCHAR(32) PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                monthly_tokens BIGINT NOT NULL,
                purchased_tokens BIGINT NOT NULL,
                period_starts_at TIMESTAMP NOT NULL,
                status VARCHAR(16) NOT NULL,
                created_at TIMESTAMP NOT NULL,
                completed_at TIMESTAMP
            )',
            'CREATE INDEX ai_token_reservations_user_status ON ai_token_reservations (user_id, status)',
        ];
    } else {
        throw new RuntimeException('The configured database driver does not support AI token credits.');
    }

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    $pdo->exec('UPDATE membership_plans SET ai_budget_tokens = ai_budget_cents * 10');
    $periodStart = gmdate('Y-m-01 00:00:00');
    $updateBudgets = $pdo->prepare(
        'UPDATE ai_budgets
         SET budget_tokens = COALESCE((
                 SELECT membership_plans.ai_budget_tokens
                 FROM memberships
                 INNER JOIN membership_plans ON membership_plans.plan_key = memberships.plan_key
                 WHERE memberships.user_id = ai_budgets.user_id
             ), 0),
             spent_tokens = 0,
             purchased_tokens = 0,
             period_starts_at = :period_start'
    );
    $updateBudgets->execute(['period_start' => $periodStart]);
};
