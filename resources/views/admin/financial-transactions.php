<?php /** @var array<string, mixed> $data */ ?>
<div class="table-wrap">
    <table class="admin-table members-table">
        <thead><tr><th>Date</th><th>Type</th><th>What</th><th>From</th><th>Amount</th><th>ONSLO AI</th><th>Developer</th></tr></thead>
        <tbody>
        <?php foreach ($data['recent'] as $row): ?>
            <tr>
                <td><?= e(substr((string) $row['occurred_at'], 0, 10)) ?></td>
                <td><span class="fin-kind fin-kind-<?= e((string) $row['kind']) ?>"><?= e($kinds[$row['kind']] ?? (string) $row['kind']) ?></span></td>
                <td><?= e((string) $row['description']) ?><?= (int) $row['is_demo'] === 1 ? ' <span class="demo-tag">demo</span>' : '' ?></td>
                <td><?= e($person($row)) ?></td>
                <td><?= e($money($row['gross_cents'])) ?></td>
                <td><?= e($money($row['fee_cents'])) ?></td>
                <td><?= (int) $row['developer_cents'] > 0 ? e($money($row['developer_cents'])) . '<br><small>' . e($person($row, 'dev_')) . ($row['payout_id'] !== null ? ' · paid' : '') . '</small>' : '—' ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($data['recent'] === []): ?><tr><td colspan="7">No payments recorded yet. Payments appear here as they come in through Stripe.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
