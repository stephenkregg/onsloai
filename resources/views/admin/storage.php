<?php
/** @var array<string, mixed> $usd */
$gb = static fn (mixed $bytes): string => number_format(((int) $bytes) / 1073741824, ((int) $bytes) >= 10737418240 ? 0 : 2) . ' GB';
$percent = static fn (mixed $used, mixed $quota): int => (int) $quota > 0 ? (int) min(100, round(((int) $used) * 100 / (int) $quota)) : 0;
$usdLink = static fn (array $query): string => '/admin?' . http_build_query(['section' => 'storage'] + $query);
$summary = $usd['summary'];
$list = $usd['list'];
$driverNames = ['r2' => 'Cloudflare R2', 'local' => 'Server folders', 'database' => 'Database', 'webdav' => 'WebDAV'];
?>
<section class="admin-summary-grid fin-cards">
    <article class="admin-summary-card"><span class="detail-label">Storage used</span><strong><?= e($gb($summary['used'])) ?></strong><span>of <?= e($gb($summary['quota'])) ?> allocated (<?= e((string) $percent($summary['used'], $summary['quota'])) ?>%)</span></article>
    <article class="admin-summary-card"><span class="detail-label">Members with storage</span><strong><?= e(number_format($summary['members'])) ?></strong><span><?= e(number_format($summary['drives'])) ?> drives</span></article>
    <article class="admin-summary-card"><span class="detail-label">Average per member</span><strong><?= e($gb($summary['members'] > 0 ? intdiv($summary['used'], $summary['members']) : 0)) ?></strong><span>used</span></article>
    <article class="admin-summary-card"><span class="detail-label">Nearly full</span><strong><?= e((string) $summary['near_full']) ?></strong><span>members at 80% or more</span></article>
    <article class="admin-summary-card"><span class="detail-label">Files are kept in</span><strong class="usd-driver"><?= e($driverNames[$summary['driver']] ?? $summary['driver']) ?></strong><a href="/admin/settings?tab=storage">Storage settings</a></article>
</section>

<section class="admin-panel members-panel">
    <p class="eyebrow">PLANS VS ACTUAL USE</p>
    <h2>Storage by plan</h2>
    <div class="table-wrap">
        <table class="admin-table members-table">
            <thead><tr><th>Plan</th><th>Members</th><th>Storage per member</th><th>Actually used per member</th><th>Allocated</th><th>Actually used</th><th>Used of allocated</th></tr></thead>
            <tbody>
            <?php foreach ($summary['by_plan'] as $row): ?>
                <?php $pct = $percent($row['used'], $row['allocated']); ?>
                <tr>
                    <td><strong><?= e((string) $row['plan']) ?></strong></td>
                    <td><?= e(number_format((int) $row['members'])) ?></td>
                    <td><?= e($gb($row['plan_quota'])) ?></td>
                    <td><?= e($gb((int) $row['members'] > 0 ? intdiv((int) $row['used'], (int) $row['members']) : 0)) ?></td>
                    <td><?= e($gb($row['allocated'])) ?></td>
                    <td><?= e($gb($row['used'])) ?></td>
                    <td><div class="usd-bar"><span class="usd-fill<?= $pct >= 80 ? ' is-high' : '' ?>" data-width="<?= $pct ?>"></span></div><small><?= $pct ?>%</small></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="field-hint">
        Storage packages in use:
        <?php if ($summary['addons'] === []): ?>none yet.<?php else: ?>
            <?= e(implode(', ', array_map(static fn (array $a): string => $a['members'] . ' × ' . $a['storage_gigabytes'] . ' GB', $summary['addons']))) ?>.
        <?php endif; ?>
        Every member's storage includes 0.6 GB for System Files.
    </p>
</section>

<section class="admin-panel members-panel">
    <p class="eyebrow">BY MEMBER</p>
    <h2>Storage by member</h2>
    <form class="members-search" method="get" action="/admin">
        <input type="hidden" name="section" value="storage">
        <input type="hidden" name="sort" value="<?= e($usd['sort']) ?>">
        <?= icon_svg('search', 'nav-icon') ?>
        <input type="search" name="q" value="<?= e($usd['query']) ?>" placeholder="Search by name, email, or User ID" aria-label="Search members">
        <button class="button" type="submit">Search</button>
    </form>
    <nav class="members-filters" aria-label="Sort">
        <?php foreach (['used' => 'Most used', 'percent' => 'Fullest', 'name' => 'Name'] as $sortKey => $sortLabel): ?>
            <a href="<?= e($usdLink(['sort' => $sortKey, 'q' => $usd['query']])) ?>" class="<?= $usd['sort'] === $sortKey ? 'active' : '' ?>"><?= e($sortLabel) ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="table-wrap">
        <table class="admin-table members-table">
            <thead><tr><th>Member</th><th>Plan</th><th>Drives</th><th>Used</th><th>Allowed</th><th>Full</th></tr></thead>
            <tbody>
            <?php foreach ($list['rows'] as $row): ?>
                <?php $pct = $percent($row['used_bytes'], $row['quota_bytes']); ?>
                <tr>
                    <td><a href="/admin?section=members&amp;id=<?= e((string) $row['id']) ?>"><?= e($row['first_name'] . ' ' . $row['last_name']) ?></a> <code><?= e((string) $row['user_id']) ?></code><?= (int) $row['is_demo'] === 1 ? ' <span class="demo-tag">demo</span>' : '' ?></td>
                    <td><?= e((string) $row['plan']) ?><?= (int) $row['quota_bytes'] > (int) $row['plan_quota'] && (int) $row['plan_quota'] > 0 ? ' <span class="demo-tag">+ package</span>' : '' ?></td>
                    <td><?= e((string) $row['drives']) ?></td>
                    <td><?= e($gb($row['used_bytes'])) ?></td>
                    <td><?= e($gb($row['quota_bytes'])) ?></td>
                    <td><div class="usd-bar"><span class="usd-fill<?= $pct >= 80 ? ' is-high' : '' ?>" data-width="<?= $pct ?>"></span></div><small><?= $pct ?>%</small></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($list['rows'] === []): ?><tr><td colspan="6">No members found.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($list['pages'] > 1): ?>
        <nav class="members-pages" aria-label="Pages">
            <?php if ($list['page'] > 1): ?><a href="<?= e($usdLink(['sort' => $usd['sort'], 'q' => $usd['query'], 'page' => $list['page'] - 1])) ?>">← Previous</a><?php endif; ?>
            <span>Page <?= e((string) $list['page']) ?> of <?= e((string) $list['pages']) ?></span>
            <?php if ($list['page'] < $list['pages']): ?><a href="<?= e($usdLink(['sort' => $usd['sort'], 'q' => $usd['query'], 'page' => $list['page'] + 1])) ?>">Next →</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
