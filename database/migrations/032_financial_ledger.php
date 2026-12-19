<?php

declare(strict_types=1);

// Financial ledger: one row per payment received, with the platform fee and the developer's share,
// plus developer payouts (paid by Cash App). Existing paid one-time purchases are copied in.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    $statements = match ($driver) {
        'sqlite' => [
            'CREATE TABLE developer_payouts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                developer_user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
                developer_name TEXT NOT NULL,
                developer_email TEXT NOT NULL,
                amount_cents INTEGER NOT NULL,
                gross_cents INTEGER NOT NULL,
                fee_cents INTEGER NOT NULL,
                item_count INTEGER NOT NULL,
                method TEXT NOT NULL,
                cashtag TEXT NOT NULL,
                paid_on TEXT NOT NULL,
                note TEXT NOT NULL,
                paid_by INTEGER NULL,
                email_status TEXT NOT NULL,
                created_at TEXT NOT NULL
            )',
            'CREATE TABLE revenue_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                source_ref TEXT NOT NULL UNIQUE,
                kind TEXT NOT NULL,
                description TEXT NOT NULL,
                user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
                app_id INTEGER NULL REFERENCES appzone_items(id) ON DELETE SET NULL,
                developer_user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
                gross_cents INTEGER NOT NULL,
                fee_cents INTEGER NOT NULL,
                developer_cents INTEGER NOT NULL,
                occurred_at TEXT NOT NULL,
                payout_id INTEGER NULL REFERENCES developer_payouts(id) ON DELETE SET NULL,
                is_demo INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX revenue_events_time ON revenue_events (occurred_at)',
            'CREATE INDEX revenue_events_developer ON revenue_events (developer_user_id, payout_id, occurred_at)',
        ],
        'mysql' => [
            'CREATE TABLE developer_payouts (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                developer_user_id BIGINT UNSIGNED NULL,
                developer_name VARCHAR(255) NOT NULL,
                developer_email VARCHAR(255) NOT NULL,
                amount_cents BIGINT NOT NULL,
                gross_cents BIGINT NOT NULL,
                fee_cents BIGINT NOT NULL,
                item_count INT NOT NULL,
                method VARCHAR(20) NOT NULL,
                cashtag VARCHAR(40) NOT NULL,
                paid_on DATE NOT NULL,
                note TEXT NOT NULL,
                paid_by BIGINT UNSIGNED NULL,
                email_status VARCHAR(60) NOT NULL,
                created_at DATETIME NOT NULL,
                CONSTRAINT developer_payouts_user_fk FOREIGN KEY (developer_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE revenue_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                source_ref VARCHAR(191) NOT NULL UNIQUE,
                kind VARCHAR(20) NOT NULL,
                description VARCHAR(255) NOT NULL,
                user_id BIGINT UNSIGNED NULL,
                app_id BIGINT UNSIGNED NULL,
                developer_user_id BIGINT UNSIGNED NULL,
                gross_cents BIGINT NOT NULL,
                fee_cents BIGINT NOT NULL,
                developer_cents BIGINT NOT NULL,
                occurred_at DATETIME NOT NULL,
                payout_id BIGINT UNSIGNED NULL,
                is_demo TINYINT(1) NOT NULL DEFAULT 0,
                INDEX revenue_events_time (occurred_at),
                INDEX revenue_events_developer (developer_user_id, payout_id, occurred_at),
                CONSTRAINT revenue_events_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT revenue_events_app_fk FOREIGN KEY (app_id) REFERENCES appzone_items(id) ON DELETE SET NULL,
                CONSTRAINT revenue_events_dev_fk FOREIGN KEY (developer_user_id) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT revenue_events_payout_fk FOREIGN KEY (payout_id) REFERENCES developer_payouts(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'pgsql' => [
            'CREATE TABLE developer_payouts (
                id BIGSERIAL PRIMARY KEY,
                developer_user_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
                developer_name VARCHAR(255) NOT NULL,
                developer_email VARCHAR(255) NOT NULL,
                amount_cents BIGINT NOT NULL,
                gross_cents BIGINT NOT NULL,
                fee_cents BIGINT NOT NULL,
                item_count INT NOT NULL,
                method VARCHAR(20) NOT NULL,
                cashtag VARCHAR(40) NOT NULL,
                paid_on DATE NOT NULL,
                note TEXT NOT NULL,
                paid_by BIGINT NULL,
                email_status VARCHAR(60) NOT NULL,
                created_at TIMESTAMP NOT NULL
            )',
            'CREATE TABLE revenue_events (
                id BIGSERIAL PRIMARY KEY,
                source_ref VARCHAR(191) NOT NULL UNIQUE,
                kind VARCHAR(20) NOT NULL,
                description VARCHAR(255) NOT NULL,
                user_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
                app_id BIGINT NULL REFERENCES appzone_items(id) ON DELETE SET NULL,
                developer_user_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
                gross_cents BIGINT NOT NULL,
                fee_cents BIGINT NOT NULL,
                developer_cents BIGINT NOT NULL,
                occurred_at TIMESTAMP NOT NULL,
                payout_id BIGINT NULL REFERENCES developer_payouts(id) ON DELETE SET NULL,
                is_demo SMALLINT NOT NULL DEFAULT 0
            )',
            'CREATE INDEX revenue_events_time ON revenue_events (occurred_at)',
            'CREATE INDEX revenue_events_developer ON revenue_events (developer_user_id, payout_id, occurred_at)',
        ],
        default => throw new RuntimeException('Unsupported database driver for the financial ledger.'),
    };

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    // Copy in one-time payments that were already received.
    $ledger = new App\Services\FinancialLedgerService($pdo);
    foreach ($pdo->query("SELECT purchase_id, user_id, package_key, tokens, amount_cents, paid_at FROM ai_token_purchases WHERE paid_at IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ledger->record('ai:' . $row['purchase_id'], 'ai_tokens', $row['tokens'] . ' AI tokens', (int) $row['user_id'], null, (int) $row['amount_cents'], (string) $row['paid_at']);
    }
    foreach ($pdo->query("SELECT purchase_id, user_id, app_id, amount_cents, paid_at FROM appzone_checkout_sessions WHERE paid_at IS NOT NULL AND amount_cents > 0")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ledger->recordAppSale('app:' . $row['purchase_id'], (int) $row['user_id'], (int) $row['app_id'], (int) $row['amount_cents'], (string) $row['paid_at']);
    }
};
