<?php

declare(strict_types=1);

// Plan builder: plans become fully configurable in Admin → Settings → Payment & Plans.
// Adds a description, free flag, yearly price, feature switches and display order.
// Existing plans keep today's behaviour: every feature stays on, Free stays free.
// Rollback: see docs/identity-rollback.md (the columns can stay; older code ignores them).
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    $statements = match ($driver) {
        'sqlite' => [
            "ALTER TABLE membership_plans ADD COLUMN description TEXT NOT NULL DEFAULT ''",
            'ALTER TABLE membership_plans ADD COLUMN is_free INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE membership_plans ADD COLUMN yearly_price_cents INTEGER NULL',
            'ALTER TABLE membership_plans ADD COLUMN free_app_downloads INTEGER NOT NULL DEFAULT 1',
            'ALTER TABLE membership_plans ADD COLUMN paid_app_downloads INTEGER NOT NULL DEFAULT 1',
            "ALTER TABLE membership_plans ADD COLUMN support_level TEXT NOT NULL DEFAULT 'limited'",
            'ALTER TABLE membership_plans ADD COLUMN team_messaging INTEGER NOT NULL DEFAULT 1',
            'ALTER TABLE membership_plans ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0',
            "ALTER TABLE memberships ADD COLUMN billing_period TEXT NOT NULL DEFAULT 'month'",
        ],
        'mysql' => [
            "ALTER TABLE membership_plans ADD COLUMN description VARCHAR(1000) NOT NULL DEFAULT ''",
            'ALTER TABLE membership_plans ADD COLUMN is_free TINYINT(1) NOT NULL DEFAULT 0',
            'ALTER TABLE membership_plans ADD COLUMN yearly_price_cents INT NULL',
            'ALTER TABLE membership_plans ADD COLUMN free_app_downloads TINYINT(1) NOT NULL DEFAULT 1',
            'ALTER TABLE membership_plans ADD COLUMN paid_app_downloads TINYINT(1) NOT NULL DEFAULT 1',
            "ALTER TABLE membership_plans ADD COLUMN support_level VARCHAR(20) NOT NULL DEFAULT 'limited'",
            'ALTER TABLE membership_plans ADD COLUMN team_messaging TINYINT(1) NOT NULL DEFAULT 1',
            'ALTER TABLE membership_plans ADD COLUMN sort_order INT NOT NULL DEFAULT 0',
            "ALTER TABLE memberships ADD COLUMN billing_period VARCHAR(10) NOT NULL DEFAULT 'month'",
        ],
        'pgsql' => [
            "ALTER TABLE membership_plans ADD COLUMN description VARCHAR(1000) NOT NULL DEFAULT ''",
            'ALTER TABLE membership_plans ADD COLUMN is_free SMALLINT NOT NULL DEFAULT 0',
            'ALTER TABLE membership_plans ADD COLUMN yearly_price_cents INTEGER NULL',
            'ALTER TABLE membership_plans ADD COLUMN free_app_downloads SMALLINT NOT NULL DEFAULT 1',
            'ALTER TABLE membership_plans ADD COLUMN paid_app_downloads SMALLINT NOT NULL DEFAULT 1',
            "ALTER TABLE membership_plans ADD COLUMN support_level VARCHAR(20) NOT NULL DEFAULT 'limited'",
            'ALTER TABLE membership_plans ADD COLUMN team_messaging SMALLINT NOT NULL DEFAULT 1',
            'ALTER TABLE membership_plans ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0',
            "ALTER TABLE memberships ADD COLUMN billing_period VARCHAR(10) NOT NULL DEFAULT 'month'",
        ],
        default => throw new RuntimeException('The configured database driver does not support the plan builder.'),
    };

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    $update = $pdo->prepare(
        'UPDATE membership_plans SET is_free = :is_free, support_level = :support, sort_order = :sort, description = :description
         WHERE plan_key = :plan_key'
    );
    $update->execute(['is_free' => 1, 'support' => 'limited', 'sort' => 10, 'plan_key' => 'free',
        'description' => 'Get started with the essentials.']);
    $pdo->prepare("UPDATE membership_plans SET display_name = 'Starter Member' WHERE plan_key = 'free' AND display_name = 'Free'")->execute();
    $pdo->prepare("UPDATE membership_plans SET display_name = 'PRO Member' WHERE plan_key = 'pro' AND display_name = 'Pro'")->execute();
    $update->execute(['is_free' => 0, 'support' => '24_hour', 'sort' => 30, 'plan_key' => 'pro',
        'description' => 'More storage, AI tokens and a team.']);
    $update->execute(['is_free' => 1, 'support' => '24_hour', 'sort' => 99, 'plan_key' => 'admin',
        'description' => 'Platform administrators.']);
};
