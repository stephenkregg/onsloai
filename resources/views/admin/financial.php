<?php
/** @var array<string, mixed> $financial */
$money = static fn (mixed $cents): string => '$' . number_format(((int) $cents) / 100, 2);
$kinds = App\Services\FinancialLedgerService::KINDS;
$kindColors = ['membership' => '#2563eb', 'app' => '#16a34a', 'storage' => '#9333ea', 'ai_tokens' => '#f59e0b', 'premium' => '#ec4899'];
$tabLink = static fn (array $query): string => '/admin?' . http_build_query(['section' => 'financial'] + $query);
$person = static fn (array $row, string $prefix = ''): string => trim(($row[$prefix . 'first_name'] ?? '') . ' ' . ($row[$prefix . 'last_name'] ?? '')) ?: '—';
?>
<nav class="members-filters financial-tabs" aria-label="Financial">
    <?php foreach (['overview' => 'Overview', 'receivable' => 'Accounts Receivable', 'payable' => 'Accounts Payable'] as $key => $label): ?>
        <a href="<?= e($tabLink(['tab' => $key])) ?>" class="<?= $financial['tab'] === $key ? 'active' : '' ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php if (!$financial['ready']): ?>
    <section class="admin-panel">
        <div>
            <p class="eyebrow">FINANCIAL</p>
            <h2>One database update needed</h2>
            <p>Open <a href="/admin?section=terminal">Terminal</a>, type <code>migrate</code> and click Run. Then come back here.</p>
        </div>
    </section>
<?php elseif ($financial['tab'] === 'overview'): ?>
    <?php $data = $financial['data']; ?>
    <section class="admin-summary-grid fin-cards">
        <article class="admin-summary-card"><span class="detail-label">This month</span><strong><?= e($money($data['month_total'])) ?></strong><span>Money received since the 1st</span></article>
        <article class="admin-summary-card"><span class="detail-label">Last 30 days</span><strong><?= e($money($data['last30_total'])) ?></strong><span>ONSLO AI kept <?= e($money($data['last30_platform'])) ?></span></article>
        <article class="admin-summary-card"><span class="detail-label">Monthly recurring</span><strong><?= e($money($data['mrr'])) ?></strong><span>From active subscriptions</span></article>
        <article class="admin-summary-card"><span class="detail-label">Owed to developers</span><strong><?= e($money($data['owed_developers'])) ?></strong><a href="<?= e($tabLink(['tab' => 'payable'])) ?>">Accounts Payable</a></article>
        <article class="admin-summary-card"><span class="detail-label">Paid to developers</span><strong><?= e($money($data['paid_developers'])) ?></strong><span>All time</span></article>
        <article class="admin-summary-card"><span class="detail-label">All-time revenue</span><strong><?= e($money($data['all_time_total'])) ?></strong><span>Every payment recorded</span></article>
    </section>

    <section class="admin-panel fin-chart-panel">
        <p class="eyebrow">LAST 12 MONTHS</p>
        <h2>Money received each month</h2>
        <?php
        $maxMonth = 1;
        foreach ($data['months'] as $month) {
            $maxMonth = max($maxMonth, array_sum(array_intersect_key($month, $kinds)));
        }
        $chartW = 760;
        $chartH = 240;
        $barGap = 10;
        $barW = ($chartW - 50 - 11 * $barGap) / 12;
        ?>
        <svg class="fin-chart" viewBox="0 0 <?= $chartW ?> <?= $chartH + 40 ?>" role="img" aria-label="Revenue by month, stacked by type">
            <?php for ($g = 0; $g <= 4; $g++): ?>
                <?php $gy = 10 + $chartH - $chartH * $g / 4; ?>
                <line x1="50" x2="<?= $chartW ?>" y1="<?= $gy ?>" y2="<?= $gy ?>" class="fin-grid"/>
                <text x="44" y="<?= $gy + 4 ?>" text-anchor="end" class="fin-axis"><?= e('$' . number_format($maxMonth * $g / 4 / 100)) ?></text>
            <?php endfor; ?>
            <?php $i = 0; foreach ($data['months'] as $ym => $month): ?>
                <?php $x = 50 + $i * ($barW + $barGap); $y = 10 + $chartH; ?>
                <?php foreach ($kinds as $kind => $label): ?>
                    <?php $h = $chartH * $month[$kind] / $maxMonth; if ($h <= 0) { continue; } $y -= $h; ?>
                    <rect x="<?= round($x, 1) ?>" y="<?= round($y, 1) ?>" width="<?= round($barW, 1) ?>" height="<?= round($h, 1) ?>" fill="<?= $kindColors[$kind] ?>"><title><?= e($month['label'] . ' ' . $month['year'] . ' · ' . $label . ': ' . $money($month[$kind])) ?></title></rect>
                <?php endforeach; ?>
                <text x="<?= round($x + $barW / 2, 1) ?>" y="<?= $chartH + 28 ?>" text-anchor="middle" class="fin-axis"><?= e($month['label']) ?></text>
            <?php $i++; endforeach; ?>
        </svg>
        <ul class="fin-legend">
            <?php foreach ($kinds as $kind => $label): ?>
                <li><span class="fin-dot-<?= e($kind) ?>"></span><?= e($label) ?> <small><?= e($money($data['by_kind_30'][$kind])) ?> in 30 days</small></li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="admin-panel members-panel">
        <p class="eyebrow">RECENT</p>
        <h2>Latest transactions</h2>
        <?php require __DIR__ . '/financial-transactions.php'; ?>
    </section>
<?php elseif ($financial['tab'] === 'receivable'): ?>
    <?php $data = $financial['data']; ?>
    <section class="admin-summary-grid fin-cards">
        <?php foreach ($kinds as $kind => $label): ?>
            <article class="admin-summary-card"><span class="detail-label"><?= e($label) ?></span><strong><?= e($money($data['totals'][$kind]['total'])) ?></strong><span><?= e((string) $data['totals'][$kind]['n']) ?> payments</span></article>
        <?php endforeach; ?>
    </section>

    <section class="admin-panel members-panel">
        <p class="eyebrow">HOST MEMBER SUBSCRIPTIONS</p>
        <h2>Active paid subscriptions <span class="tab-count"><?= e((string) count($data['subscriptions'])) ?></span></h2>
        <div class="table-wrap">
            <table class="admin-table members-table">
                <thead><tr><th>Member</th><th>Plan</th><th>Billed</th><th>Amount</th><th>Status</th><th>Renews</th></tr></thead>
                <tbody>
                <?php foreach ($data['subscriptions'] as $row): ?>
                    <tr>
                        <td><a href="/admin?section=members&amp;id=<?= e((string) $row['id']) ?>"><?= e($person($row)) ?></a> <code><?= e((string) $row['user_id']) ?></code><?= (int) $row['is_demo'] === 1 ? ' <span class="demo-tag">demo</span>' : '' ?></td>
                        <td><?= e((string) $row['plan']) ?></td>
                        <td><?= $row['billing_interval'] === 'year' ? 'Yearly' : 'Monthly' ?></td>
                        <td><?= e($money($row['price_cents'])) ?></td>
                        <td><?= e((string) $row['status']) ?><?= (int) $row['cancel_at_period_end'] === 1 ? ' <span class="demo-tag">cancelling</span>' : '' ?></td>
                        <td><?= $row['current_period_end'] ? e(substr((string) $row['current_period_end'], 0, 10)) : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($data['subscriptions'] === []): ?><tr><td colspan="6">No paid subscriptions yet.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="admin-panel members-panel">
        <p class="eyebrow">APP PURCHASES</p>
        <h2>App sales</h2>
        <p class="field-hint">Free app installs: <strong><?= e((string) $data['free_installs']) ?></strong>. Paid apps below: ONSLO AI keeps <?= App\Services\FinancialLedgerService::FEE_PERCENT ?>%, the developer earns the rest.</p>
        <div class="table-wrap">
            <table class="admin-table members-table">
                <thead><tr><th>App</th><th>Price</th><th>Sales</th><th>Total</th><th>ONSLO AI fee</th><th>Developer share</th></tr></thead>
                <tbody>
                <?php foreach ($data['apps'] as $row): ?>
                    <tr><td><?= e((string) $row['name']) ?></td><td><?= e($money($row['price_cents'])) ?></td><td><?= e((string) $row['sales']) ?></td><td><?= e($money($row['gross'])) ?></td><td><?= e($money($row['fees'])) ?></td><td><?= e($money($row['developer'])) ?></td></tr>
                <?php endforeach; ?>
                <?php if ($data['apps'] === []): ?><tr><td colspan="6">No paid app sales yet.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="admin-panel members-panel">
        <p class="eyebrow">ADDITIONAL STORAGE</p>
        <h2>Storage packages <span class="tab-count"><?= e((string) count($data['storage'])) ?></span></h2>
        <div class="table-wrap">
            <table class="admin-table members-table">
                <thead><tr><th>Member</th><th>Package</th><th>Amount / month</th><th>Status</th><th>Renews</th></tr></thead>
                <tbody>
                <?php foreach ($data['storage'] as $row): ?>
                    <tr><td><?= e($person($row)) ?> <code><?= e((string) $row['user_id']) ?></code></td><td><?= e((string) $row['storage_gigabytes']) ?> GB</td><td><?= e($money($row['amount_cents'])) ?></td><td><?= e((string) $row['status']) ?></td><td><?= $row['current_period_end'] ? e(substr((string) $row['current_period_end'], 0, 10)) : '—' ?></td></tr>
                <?php endforeach; ?>
                <?php if ($data['storage'] === []): ?><tr><td colspan="5">No storage packages yet.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="admin-panel members-panel">
        <p class="eyebrow">ALL PAYMENTS</p>
        <h2>Every payment received</h2>
        <?php $data['recent'] = $data['transactions']; require __DIR__ . '/financial-transactions.php'; ?>
    </section>
<?php else: ?>
    <?php $data = $financial['data']; ?>
    <section class="admin-panel">
        <div>
            <p class="eyebrow">ACCOUNTS PAYABLE</p>
            <h2>Developer payouts</h2>
            <p>Developers earn <?= 100 - App\Services\FinancialLedgerService::FEE_PERCENT ?>% of each app sale (ONSLO AI keeps <?= App\Services\FinancialLedgerService::FEE_PERCENT ?>%). Each sale waits <?= App\Services\FinancialLedgerService::HOLD_DAYS ?> days, then is paid on the next 1st or 15th of the month. <strong>Next payout day: <?= e(date('l, F j', (int) strtotime($data['next_payout_date']))) ?></strong>.</p>
        </div>
    </section>
    <nav class="members-filters" aria-label="Payouts">
        <a href="<?= e($tabLink(['tab' => 'payable', 'pay' => 'due'])) ?>" class="<?= $financial['pay'] === 'due' ? 'active' : '' ?>">To Be Paid <span class="tab-count"><?= e((string) count($data['due'])) ?></span></a>
        <a href="<?= e($tabLink(['tab' => 'payable', 'pay' => 'pending'])) ?>" class="<?= $financial['pay'] === 'pending' ? 'active' : '' ?>">Waiting 30 days <span class="tab-count"><?= e((string) count($data['pending'])) ?></span></a>
        <a href="<?= e($tabLink(['tab' => 'payable', 'pay' => 'paid'])) ?>" class="<?= $financial['pay'] === 'paid' ? 'active' : '' ?>">Paid <span class="tab-count"><?= e((string) count($data['paid'])) ?></span></a>
    </nav>

    <?php if ($financial['pay'] === 'due'): ?>
        <?php if ($data['due'] === []): ?>
            <section class="admin-panel"><div><h2>Nothing to pay right now</h2><p>Sales become payable <?= App\Services\FinancialLedgerService::HOLD_DAYS ?> days after they happen.</p></div></section>
        <?php endif; ?>
        <?php foreach ($data['due'] as $row): ?>
            <section class="admin-panel payout-card">
                <div class="payout-head">
                    <div>
                        <h2><?= e($person($row)) ?> <code><?= e((string) $row['user_id']) ?></code><?= (int) $row['is_demo'] === 1 ? ' <span class="demo-tag">demo</span>' : '' ?></h2>
                        <p><?= e((string) $row['email']) ?> · <?= e((string) $row['sales']) ?> sale(s) since <?= e(substr((string) $row['oldest'], 0, 10)) ?></p>
                    </div>
                    <div class="payout-amount"><strong><?= e($money($row['amount'])) ?></strong><small><?= e($money($row['gross'])) ?> sales − <?= e($money($row['fees'])) ?> fee</small></div>
                </div>
                <form class="member-form payout-form" method="post" action="/admin/financial/pay" data-confirm="Record that you paid <?= e($money($row['amount'])) ?> to <?= e($person($row)) ?> by Cash App?">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="developer_id" value="<?= e((string) $row['developer_user_id']) ?>">
                    <label>Cash App $cashtag <input name="cashtag" maxlength="21" required placeholder="$JaneDoe" value="<?= e((string) ($row['last_cashtag'] ?? '')) ?>"></label>
                    <label>Date paid <input type="date" name="paid_on" required value="<?= e(gmdate('Y-m-d')) ?>" max="<?= e(gmdate('Y-m-d', time() + 86400)) ?>"></label>
                    <label>Note <small>(optional, sent to the developer)</small> <input name="note" maxlength="500"></label>
                    <label class="confirm-label member-form-wide"><input type="checkbox" name="confirm_paid" value="yes" required> I already sent <?= e($money($row['amount'])) ?> to this $cashtag in Cash App</label>
                    <div><button class="button" type="submit">Mark as paid &amp; notify</button></div>
                </form>
            </section>
        <?php endforeach; ?>
    <?php elseif ($financial['pay'] === 'pending'): ?>
        <section class="admin-panel members-panel">
            <h2>Waiting out the 30 days</h2>
            <div class="table-wrap">
                <table class="admin-table members-table">
                    <thead><tr><th>Developer</th><th>Sales</th><th>Amount</th><th>Oldest sale</th><th>Payable from</th></tr></thead>
                    <tbody>
                    <?php foreach ($data['pending'] as $row): ?>
                        <tr><td><?= e($person($row)) ?> <code><?= e((string) $row['user_id']) ?></code></td><td><?= e((string) $row['sales']) ?></td><td><?= e($money($row['amount'])) ?></td><td><?= e(substr((string) $row['oldest'], 0, 10)) ?></td><td><?= e(gmdate('Y-m-d', (int) strtotime($row['oldest'] . ' UTC') + App\Services\FinancialLedgerService::HOLD_DAYS * 86400)) ?></td></tr>
                    <?php endforeach; ?>
                    <?php if ($data['pending'] === []): ?><tr><td colspan="5">Nothing waiting.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php else: ?>
        <section class="admin-panel members-panel">
            <h2>Paid</h2>
            <div class="table-wrap">
                <table class="admin-table members-table">
                    <thead><tr><th>Date paid</th><th>Developer</th><th>Amount</th><th>Sales</th><th>Method</th><th>Email</th><th>Note</th></tr></thead>
                    <tbody>
                    <?php foreach ($data['paid'] as $row): ?>
                        <tr><td><?= e((string) $row['paid_on']) ?></td><td><?= e((string) $row['developer_name']) ?><br><small><?= e((string) $row['developer_email']) ?></small></td><td><?= e($money($row['amount_cents'])) ?><br><small><?= e($money($row['gross_cents'])) ?> − <?= e($money($row['fee_cents'])) ?></small></td><td><?= e((string) $row['item_count']) ?></td><td>Cash App <code><?= e((string) $row['cashtag']) ?></code></td><td><?= e((string) $row['email_status']) ?></td><td><?= e((string) $row['note']) ?></td></tr>
                    <?php endforeach; ?>
                    <?php if ($data['paid'] === []): ?><tr><td colspan="7">No payouts yet.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>
