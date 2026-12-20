<?php

declare(strict_types=1);

// Add-on packs members subscribe to on top of their plan, managed in Admin → Settings → Plans:
//   seats       Team Member Seat Packs (more team seats for a Host)
//   ai_credits  AI Credit Packs (more Assistant tokens every month)
// Each purchase is a Stripe subscription, monthly or yearly. Rollback: see docs/identity-rollback.md.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $id = match ($driver) {
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
        default => throw new RuntimeException('The configured database driver does not support add-on packs.'),
    };
    $ref = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
    $time = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'DATETIME' : 'TIMESTAMP');
    $text = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(255)';
    $short = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(20)';
    $int = $driver === 'mysql' ? 'INT' : 'INTEGER';
    $big = 'BIGINT';
    $users = $driver === 'mysql' ? '' : ' REFERENCES users(id) ON DELETE CASCADE';
    $packs = $driver === 'mysql' ? '' : ' REFERENCES addon_packs(id) ON DELETE SET NULL';
    $fks = $driver === 'mysql'
        ? ', CONSTRAINT addon_subscriptions_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE'
          . ', CONSTRAINT addon_subscriptions_pack_fk FOREIGN KEY (pack_id) REFERENCES addon_packs(id) ON DELETE SET NULL'
        : '';

    $pdo->exec("CREATE TABLE addon_packs (
        id {$id},
        kind {$short} NOT NULL,
        quantity {$int} NOT NULL,
        price_cents {$int} NOT NULL,
        yearly_price_cents {$int} NULL,
        enabled {$int} NOT NULL DEFAULT 1,
        created_at {$time} NOT NULL,
        updated_at {$time} NOT NULL
    )");
    $pdo->exec('CREATE INDEX addon_packs_kind ON addon_packs (kind, quantity)');
    $pdo->exec("CREATE TABLE addon_subscriptions (
        purchase_id {$text} PRIMARY KEY,
        user_id {$ref} NOT NULL{$users},
        pack_id {$ref} NULL{$packs},
        kind {$short} NOT NULL,
        quantity {$int} NOT NULL,
        billing_period {$short} NOT NULL,
        amount_cents {$int} NOT NULL,
        status {$short} NOT NULL,
        stripe_checkout_session_id {$text} NULL,
        stripe_subscription_id {$text} NULL,
        checkout_url {$text} NULL,
        expires_at {$big} NULL,
        current_period_end {$time} NULL,
        stripe_event_created {$big} NULL,
        created_at {$time} NOT NULL,
        updated_at {$time} NOT NULL{$fks}
    )");
    $pdo->exec('CREATE INDEX addon_subscriptions_user ON addon_subscriptions (user_id, kind, status)');

    $now = gmdate('Y-m-d H:i:s');
    $insert = $pdo->prepare(
        'INSERT INTO addon_packs (kind, quantity, price_cents, yearly_price_cents, enabled, created_at, updated_at)
         VALUES (:kind, :quantity, :price, :yearly, 1, :now, :now)'
    );
    foreach ([[5, 4999, 49999], [10, 8999, 89999], [25, 19999, 184999], [50, 35999, 329999], [100, 54999, 522900]] as [$seats, $monthly, $yearly]) {
        $insert->execute(['kind' => 'seats', 'quantity' => $seats, 'price' => $monthly, 'yearly' => $yearly, 'now' => $now]);
    }
    // Starting AI Credit Packs: today's token pack sizes and prices, billed monthly; yearly is 10% off 12 months.
    foreach ([[10000, 1999], [20000, 3999], [50000, 3999], [100000, 6999]] as [$tokens, $monthly]) {
        $insert->execute(['kind' => 'ai_credits', 'quantity' => $tokens, 'price' => $monthly, 'yearly' => (int) round($monthly * 12 * 0.9), 'now' => $now]);
    }
};
