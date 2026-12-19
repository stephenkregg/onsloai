<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/**
 * The money ledger behind Super Admin → Financial.
 *
 * Every payment received is one row in revenue_events. App sales are split: the platform keeps a 15% fee and
 * the app's developer earns the rest. A developer's earnings wait 30 days after the sale, then are paid on the
 * next 1st or 15th of the month (by Cash App), and the payout is recorded in developer_payouts.
 */
final class FinancialLedgerService
{
    public const FEE_PERCENT = 15;
    public const HOLD_DAYS = 30;
    public const KINDS = [
        'membership' => 'Host Member subscriptions',
        'app' => 'App sales',
        'storage' => 'Storage packages',
        'ai_tokens' => 'AI tokens',
        'premium' => 'Developer premium',
    ];

    private static ?bool $tableReady = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** True once the ledger's database update has been run. Safe to call inside a transaction. */
    public function isReady(): bool
    {
        if (self::$tableReady !== null) {
            return self::$tableReady;
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = match ($driver) {
            'sqlite' => "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'revenue_events'",
            'mysql' => "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'revenue_events'",
            'pgsql' => "SELECT 1 WHERE to_regclass('revenue_events') IS NOT NULL",
            default => null,
        };

        return self::$tableReady = $sql !== null && $this->pdo->query($sql)->fetchColumn() !== false;
    }

    /** Records one payment the platform keeps in full (membership, storage, AI tokens, premium). Duplicates are ignored. */
    public function record(string $ref, string $kind, string $description, ?int $userId, ?int $appId, int $grossCents, string $occurredAt, bool $isDemo = false): void
    {
        $this->insert($ref, $kind, $description, $userId, $appId, null, $grossCents, $grossCents, 0, $occurredAt, $isDemo);
    }

    /** Records an app sale: 15% fee to the platform, the rest to the app's developer (if the app has one). */
    public function recordAppSale(string $ref, ?int $buyerId, int $appId, int $grossCents, string $occurredAt, bool $isDemo = false): void
    {
        $app = $this->pdo->prepare(
            'SELECT i.name, i.owner_user_id, a.user_id AS owner_is_admin FROM appzone_items i
             LEFT JOIN admin_users a ON a.user_id = i.owner_user_id WHERE i.id = :id'
        );
        $app->execute(['id' => $appId]);
        $row = $app->fetch(PDO::FETCH_ASSOC);
        $name = $row !== false ? (string) $row['name'] : 'App';
        $developerId = $row !== false && $row['owner_user_id'] !== null && $row['owner_is_admin'] === null ? (int) $row['owner_user_id'] : null;
        $fee = $developerId === null ? $grossCents : (int) round($grossCents * self::FEE_PERCENT / 100);
        $this->insert($ref, 'app', $name, $buyerId, $appId, $developerId, $grossCents, $fee, $grossCents - $fee, $occurredAt, $isDemo);
    }

    /** Records a paid Stripe invoice (subscription payments, including monthly renewals). */
    public function recordInvoice(array $invoice): void
    {
        $invoiceId = $invoice['id'] ?? null;
        $amount = filter_var($invoice['amount_paid'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($invoiceId) || !str_starts_with($invoiceId, 'in_') || $amount === false || $amount <= 0) {
            return;
        }
        $paidAt = filter_var($invoice['status_transitions']['paid_at'] ?? ($invoice['created'] ?? null), FILTER_VALIDATE_INT);
        $occurredAt = gmdate('Y-m-d H:i:s', $paidAt !== false && $paidAt > 0 ? $paidAt : time());
        $metadata = $invoice['subscription_details']['metadata']
            ?? $invoice['parent']['subscription_details']['metadata']
            ?? ($invoice['lines']['data'][0]['metadata'] ?? []);
        $metadata = is_array($metadata) ? $metadata : [];
        $subscriptionId = $invoice['subscription'] ?? ($invoice['parent']['subscription_details']['subscription'] ?? null);
        $subscriptionId = is_string($subscriptionId) ? $subscriptionId : '';
        $ref = 'inv:' . $invoiceId;

        $find = function (string $sql, array $params): ?array {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);
            $row = $statement->fetch(PDO::FETCH_ASSOC);

            return $row === false ? null : $row;
        };

        $appPurchase = isset($metadata['appzone_purchase_id'])
            ? $find('SELECT user_id, app_id FROM appzone_checkout_sessions WHERE purchase_id = :id', ['id' => (string) $metadata['appzone_purchase_id']])
            : ($subscriptionId !== '' ? $find('SELECT user_id, app_id FROM appzone_checkout_sessions WHERE stripe_subscription_id = :id', ['id' => $subscriptionId]) : null);
        if ($appPurchase !== null) {
            $this->recordAppSale($ref, (int) $appPurchase['user_id'], (int) $appPurchase['app_id'], $amount, $occurredAt);

            return;
        }
        $premium = isset($metadata['appzone_premium_purchase_id'])
            ? $find('SELECT p.user_id, p.app_id, i.name FROM appzone_premium_subscriptions p LEFT JOIN appzone_items i ON i.id = p.app_id WHERE p.purchase_id = :id', ['id' => (string) $metadata['appzone_premium_purchase_id']])
            : ($subscriptionId !== '' ? $find('SELECT p.user_id, p.app_id, i.name FROM appzone_premium_subscriptions p LEFT JOIN appzone_items i ON i.id = p.app_id WHERE p.stripe_subscription_id = :id', ['id' => $subscriptionId]) : null);
        if ($premium !== null) {
            $this->record($ref, 'premium', 'Premium placement: ' . ($premium['name'] ?? 'app'), (int) $premium['user_id'], $premium['app_id'] !== null ? (int) $premium['app_id'] : null, $amount, $occurredAt);

            return;
        }
        $storage = isset($metadata['storage_addon_purchase_id'])
            ? $find('SELECT user_id, storage_gigabytes FROM storage_addon_subscriptions WHERE purchase_id = :id', ['id' => (string) $metadata['storage_addon_purchase_id']])
            : ($subscriptionId !== '' ? $find('SELECT user_id, storage_gigabytes FROM storage_addon_subscriptions WHERE stripe_subscription_id = :id', ['id' => $subscriptionId]) : null);
        if ($storage !== null) {
            $this->record($ref, 'storage', $storage['storage_gigabytes'] . ' GB storage package', (int) $storage['user_id'], null, $amount, $occurredAt);

            return;
        }
        $member = isset($metadata['garwin_user_id'])
            ? $find('SELECT m.user_id, COALESCE(p.display_name, m.plan_key) AS plan FROM memberships m LEFT JOIN membership_plans p ON p.plan_key = m.plan_key WHERE m.user_id = :id', ['id' => (int) $metadata['garwin_user_id']])
            : ($subscriptionId !== '' ? $find('SELECT m.user_id, COALESCE(p.display_name, m.plan_key) AS plan FROM memberships m LEFT JOIN membership_plans p ON p.plan_key = m.plan_key WHERE m.stripe_subscription_id = :id', ['id' => $subscriptionId]) : null);
        $interval = $invoice['lines']['data'][0]['price']['recurring']['interval']
            ?? ($invoice['lines']['data'][0]['pricing']['price_details']['price'] ?? null);
        $interval = is_string($interval) && in_array($interval, ['month', 'year'], true) ? ($interval === 'year' ? 'yearly' : 'monthly') : 'monthly';
        $this->record(
            $ref,
            'membership',
            'Host Member subscription' . ($member !== null ? ' (' . $member['plan'] . ', ' . $interval . ')' : ''),
            $member !== null ? (int) $member['user_id'] : null,
            null,
            $amount,
            $occurredAt
        );
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $since30 = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        $monthStart = gmdate('Y-m-01 00:00:00');
        $sum = function (string $where, array $params = [], string $column = 'gross_cents'): int {
            $statement = $this->pdo->prepare('SELECT COALESCE(SUM(' . $column . '), 0) FROM revenue_events WHERE ' . $where);
            $statement->execute($params);

            return (int) $statement->fetchColumn();
        };

        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $start = strtotime(gmdate('Y-m-01', strtotime("-{$i} months", strtotime(gmdate('Y-m-15')))) . ' UTC');
            $key = gmdate('Y-m', $start);
            $months[$key] = ['label' => gmdate('M', $start), 'year' => gmdate('Y', $start)] + array_fill_keys(array_keys(self::KINDS), 0);
        }
        $from = array_key_first($months) . '-01 00:00:00';
        $byMonth = $this->pdo->prepare(
            'SELECT substr(occurred_at, 1, 7) AS ym, kind, SUM(gross_cents) AS total FROM revenue_events WHERE occurred_at >= :from GROUP BY ym, kind'
        );
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $byMonth = $this->pdo->prepare(
                "SELECT to_char(occurred_at, 'YYYY-MM') AS ym, kind, SUM(gross_cents) AS total FROM revenue_events WHERE occurred_at >= :from GROUP BY ym, kind"
            );
        }
        $byMonth->execute(['from' => $from]);
        foreach ($byMonth->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($months[$row['ym']][$row['kind']])) {
                $months[$row['ym']][$row['kind']] = (int) $row['total'];
            }
        }

        $byKind = [];
        foreach (array_keys(self::KINDS) as $kind) {
            $byKind[$kind] = $sum('kind = :kind AND occurred_at >= :since', ['kind' => $kind, 'since' => $since30]);
        }

        return [
            'month_total' => $sum('occurred_at >= :since', ['since' => $monthStart]),
            'last30_total' => $sum('occurred_at >= :since', ['since' => $since30]),
            'last30_platform' => $sum('occurred_at >= :since', ['since' => $since30], 'fee_cents'),
            'all_time_total' => $sum('1 = 1'),
            'mrr' => $this->monthlyRecurring(),
            'owed_developers' => $sum('developer_cents > 0 AND payout_id IS NULL', [], 'developer_cents'),
            'paid_developers' => (int) $this->pdo->query('SELECT COALESCE(SUM(amount_cents), 0) FROM developer_payouts')->fetchColumn(),
            'by_kind_30' => $byKind,
            'months' => $months,
            'recent' => $this->transactions(25),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function transactions(int $limit = 50, ?string $kind = null): array
    {
        $statement = $this->pdo->prepare(
            'SELECT e.*, u.user_id AS buyer_public_id, u.first_name, u.last_name, d.first_name AS dev_first_name, d.last_name AS dev_last_name
             FROM revenue_events e LEFT JOIN users u ON u.id = e.user_id LEFT JOIN users d ON d.id = e.developer_user_id'
            . ($kind !== null ? ' WHERE e.kind = :kind' : '') . ' ORDER BY e.occurred_at DESC, e.id DESC LIMIT ' . max(1, $limit)
        );
        $statement->execute($kind !== null ? ['kind' => $kind] : []);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed> */
    public function receivables(): array
    {
        $subscriptions = $this->pdo->query(
            "SELECT u.id, u.user_id, u.first_name, u.last_name, u.is_demo, p.display_name AS plan, p.price_cents, p.billing_interval,
                    m.status, m.current_period_end, m.cancel_at_period_end
             FROM memberships m JOIN users u ON u.id = m.user_id JOIN membership_plans p ON p.plan_key = m.plan_key
             WHERE p.price_cents > 0 AND m.status IN ('active', 'trialing', 'past_due')
             ORDER BY u.first_name, u.last_name LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC);
        $appStats = $this->pdo->query(
            "SELECT i.id, i.name, i.price_cents, COUNT(e.id) AS sales, COALESCE(SUM(e.gross_cents), 0) AS gross,
                    COALESCE(SUM(e.fee_cents), 0) AS fees, COALESCE(SUM(e.developer_cents), 0) AS developer
             FROM appzone_items i LEFT JOIN revenue_events e ON e.app_id = i.id AND e.kind = 'app'
             WHERE i.price_cents > 0 GROUP BY i.id, i.name, i.price_cents HAVING COUNT(e.id) > 0 ORDER BY gross DESC LIMIT 100"
        )->fetchAll(PDO::FETCH_ASSOC);
        $freeInstalls = (int) $this->pdo->query(
            'SELECT COUNT(*) FROM appzone_installs x JOIN appzone_items i ON i.id = x.app_id WHERE i.price_cents = 0'
        )->fetchColumn();
        $storage = $this->pdo->query(
            "SELECT u.user_id, u.first_name, u.last_name, s.storage_gigabytes, s.amount_cents, s.status, s.current_period_end
             FROM storage_addon_subscriptions s JOIN users u ON u.id = s.user_id
             WHERE s.status IN ('active', 'trialing', 'past_due') ORDER BY s.created_at DESC LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC);
        $totals = [];
        foreach (array_keys(self::KINDS) as $kind) {
            $statement = $this->pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(gross_cents), 0) AS total FROM revenue_events WHERE kind = :kind');
            $statement->execute(['kind' => $kind]);
            $totals[$kind] = $statement->fetch(PDO::FETCH_ASSOC);
        }

        return [
            'subscriptions' => $subscriptions,
            'apps' => $appStats,
            'free_installs' => $freeInstalls,
            'storage' => $storage,
            'totals' => $totals,
            'transactions' => $this->transactions(100),
        ];
    }

    /** @return array<string, mixed> */
    public function payables(): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::HOLD_DAYS * 86400);
        $due = $this->pdo->prepare(
            'SELECT e.developer_user_id, u.user_id, u.first_name, u.last_name, u.email, u.is_demo,
                    COUNT(*) AS sales, SUM(e.gross_cents) AS gross, SUM(e.fee_cents) AS fees, SUM(e.developer_cents) AS amount,
                    MIN(e.occurred_at) AS oldest,
                    (SELECT p.cashtag FROM developer_payouts p WHERE p.developer_user_id = e.developer_user_id ORDER BY p.id DESC LIMIT 1) AS last_cashtag
             FROM revenue_events e JOIN users u ON u.id = e.developer_user_id
             WHERE e.developer_cents > 0 AND e.payout_id IS NULL AND e.occurred_at <= :cutoff
             GROUP BY e.developer_user_id, u.user_id, u.first_name, u.last_name, u.email, u.is_demo
             ORDER BY amount DESC'
        );
        $due->execute(['cutoff' => $cutoff]);
        $pending = $this->pdo->prepare(
            'SELECT e.developer_user_id, u.user_id, u.first_name, u.last_name, COUNT(*) AS sales, SUM(e.developer_cents) AS amount, MIN(e.occurred_at) AS oldest
             FROM revenue_events e JOIN users u ON u.id = e.developer_user_id
             WHERE e.developer_cents > 0 AND e.payout_id IS NULL AND e.occurred_at > :cutoff
             GROUP BY e.developer_user_id, u.user_id, u.first_name, u.last_name ORDER BY oldest'
        );
        $pending->execute(['cutoff' => $cutoff]);

        return [
            'due' => $due->fetchAll(PDO::FETCH_ASSOC),
            'pending' => $pending->fetchAll(PDO::FETCH_ASSOC),
            'paid' => $this->pdo->query('SELECT * FROM developer_payouts ORDER BY paid_on DESC, id DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC),
            'next_payout_date' => self::nextPayoutDate(),
        ];
    }

    /**
     * Marks everything due to a developer as paid via Cash App, then tells them (pop-up, and email if set up).
     *
     * @return array{payout_id: int, amount_cents: int, email: string}
     */
    public function payDeveloper(int $adminId, int $developerId, string $cashtag, string $paidOn, string $note): array
    {
        $cashtag = '$' . ltrim(trim($cashtag), '$');
        if (preg_match('/\A\$[A-Za-z][A-Za-z0-9_-]{0,19}\z/', $cashtag) !== 1) {
            throw new \InvalidArgumentException('Enter the developer\'s Cash App $cashtag, like $JaneDoe.');
        }
        $paidTime = strtotime($paidOn . ' 12:00:00 UTC');
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $paidOn) !== 1 || $paidTime === false || $paidTime > time() + 86400) {
            throw new \InvalidArgumentException('Enter the date you paid (not in the future).');
        }
        $note = trim(mb_substr($note, 0, 500));
        $developer = $this->pdo->prepare('SELECT id, first_name, last_name, email FROM users WHERE id = :id');
        $developer->execute(['id' => $developerId]);
        $dev = $developer->fetch(PDO::FETCH_ASSOC);
        if ($dev === false) {
            throw new \InvalidArgumentException('That developer no longer exists.');
        }

        $cutoff = gmdate('Y-m-d H:i:s', time() - self::HOLD_DAYS * 86400);
        $this->pdo->beginTransaction();
        try {
            $items = $this->pdo->prepare(
                'SELECT id, gross_cents, fee_cents, developer_cents FROM revenue_events
                 WHERE developer_user_id = :dev AND developer_cents > 0 AND payout_id IS NULL AND occurred_at <= :cutoff'
            );
            $items->execute(['dev' => $developerId, 'cutoff' => $cutoff]);
            $rows = $items->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                throw new \InvalidArgumentException('Nothing is due to this developer right now.');
            }
            $amount = array_sum(array_map('intval', array_column($rows, 'developer_cents')));
            $insert = $this->pdo->prepare(
                'INSERT INTO developer_payouts (developer_user_id, developer_name, developer_email, amount_cents, gross_cents, fee_cents,
                     item_count, method, cashtag, paid_on, note, paid_by, email_status, created_at)
                 VALUES (:dev, :name, :email, :amount, :gross, :fees, :items, :method, :cashtag, :paid_on, :note, :paid_by, :email_status, :now)'
                . ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ' RETURNING id' : '')
            );
            $insert->execute([
                'dev' => $developerId,
                'name' => trim($dev['first_name'] . ' ' . $dev['last_name']),
                'email' => (string) $dev['email'],
                'amount' => $amount,
                'gross' => array_sum(array_map('intval', array_column($rows, 'gross_cents'))),
                'fees' => array_sum(array_map('intval', array_column($rows, 'fee_cents'))),
                'items' => count($rows),
                'method' => 'cashapp',
                'cashtag' => $cashtag,
                'paid_on' => $paidOn,
                'note' => $note,
                'paid_by' => $adminId,
                'email_status' => 'pending',
                'now' => gmdate('Y-m-d H:i:s'),
            ]);
            $payoutId = (int) ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? $insert->fetchColumn() : $this->pdo->lastInsertId());
            $mark = $this->pdo->prepare('UPDATE revenue_events SET payout_id = :payout WHERE id = :id AND payout_id IS NULL');
            foreach ($rows as $row) {
                $mark->execute(['payout' => $payoutId, 'id' => $row['id']]);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $money = '$' . number_format($amount / 100, 2);
        $message = "We sent you {$money} for your AppZone app sales by Cash App to {$cashtag} on " . date('F j, Y', $paidTime)
            . '. This covers ' . count($rows) . ' sale(s), after the ' . self::FEE_PERCENT . '% ONSLO AI fee.' . ($note !== '' ? "\n\nNote: {$note}" : '');
        (new UserNotificationService($this->pdo))->send($developerId, $adminId, 'admin_message', 'Payment sent: ' . $money, $message);
        $emailStatus = (new MailService($this->pdo))->send(
            (string) $dev['email'],
            'ONSLO AI payment sent: ' . $money,
            'Hi ' . $dev['first_name'] . ",\n\n" . $message . "\n\nThank you for building on ONSLO AI.\n\n— ONSLO AI"
        );
        $this->pdo->prepare('UPDATE developer_payouts SET email_status = :status WHERE id = :id')
            ->execute(['status' => $emailStatus, 'id' => $payoutId]);

        return ['payout_id' => $payoutId, 'amount_cents' => $amount, 'email' => $emailStatus];
    }

    /** Payouts run on the 1st and 15th of each month. */
    public static function nextPayoutDate(?int $now = null): string
    {
        $now ??= time();
        $day = (int) gmdate('j', $now);
        if ($day === 1 || $day === 15) {
            return gmdate('Y-m-d', $now);
        }
        if ($day < 15) {
            return gmdate('Y-m-15', $now);
        }

        return gmdate('Y-m-01', strtotime('first day of next month', $now));
    }

    /** Monthly recurring revenue from active subscriptions (memberships, storage packages, app subscriptions). */
    private function monthlyRecurring(): int
    {
        $members = $this->pdo->query(
            "SELECT COALESCE(SUM(CASE WHEN p.billing_interval = 'year' THEN p.price_cents / 12 ELSE p.price_cents END), 0)
             FROM memberships m JOIN membership_plans p ON p.plan_key = m.plan_key
             WHERE p.price_cents > 0 AND m.status IN ('active', 'trialing')"
        )->fetchColumn();
        $storage = $this->pdo->query("SELECT COALESCE(SUM(amount_cents), 0) FROM storage_addon_subscriptions WHERE status IN ('active', 'trialing')")->fetchColumn();
        $apps = $this->pdo->query("SELECT COALESCE(SUM(amount_cents), 0) FROM appzone_checkout_sessions WHERE status IN ('active', 'trialing')")->fetchColumn();

        return (int) $members + (int) $storage + (int) $apps;
    }

    private function insert(string $ref, string $kind, string $description, ?int $userId, ?int $appId, ?int $developerId, int $gross, int $fee, int $developer, string $occurredAt, bool $isDemo): void
    {
        if (!$this->isReady() || $gross <= 0) {
            return;
        }
        $exists = $this->pdo->prepare('SELECT 1 FROM revenue_events WHERE source_ref = :ref');
        $exists->execute(['ref' => $ref]);
        if ($exists->fetchColumn() !== false) {
            return;
        }
        $this->pdo->prepare(
            'INSERT INTO revenue_events (source_ref, kind, description, user_id, app_id, developer_user_id, gross_cents, fee_cents, developer_cents, occurred_at, is_demo)
             VALUES (:ref, :kind, :description, :user, :app, :developer, :gross, :fee, :dev_cents, :occurred_at, :demo)'
        )->execute([
            'ref' => $ref,
            'kind' => $kind,
            'description' => mb_substr($description, 0, 255),
            'user' => $userId,
            'app' => $appId,
            'developer' => $developerId,
            'gross' => $gross,
            'fee' => $fee,
            'dev_cents' => $developer,
            'occurred_at' => substr($occurredAt, 0, 19),
            'demo' => $isDemo ? 1 : 0,
        ]);
    }

    /** Removes demo payments whose demo member or demo app was removed. */
    public function removeDemo(): void
    {
        if (!$this->isReady()) {
            return;
        }
        $this->pdo->exec("DELETE FROM revenue_events WHERE is_demo = 1 AND (user_id IS NULL OR (kind = 'app' AND app_id IS NULL))");
        $this->pdo->exec('DELETE FROM developer_payouts WHERE developer_user_id IS NULL
            AND id NOT IN (SELECT payout_id FROM revenue_events WHERE payout_id IS NOT NULL)');
    }
}
