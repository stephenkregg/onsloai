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

<?php $r2 = $usd['r2'] ?? null; ?>
<?php if (is_array($r2)): ?>
<section class="admin-panel members-panel r2-panel" id="r2">
    <p class="eyebrow">CLOUDFLARE R2</p>
    <h2>Storage and Apps buckets</h2>
    <div class="r2-facts">
        <div><span class="detail-label">This site</span><strong><?= e($r2['env'] !== '' ? ucfirst($r2['env']) : 'Not set') ?></strong></div>
        <div><span class="detail-label">Member files</span><strong><?= e($r2['storage_bucket'] !== '' ? $r2['storage_bucket'] : 'Not set') ?></strong><small><?= e($r2['env'] !== '' ? $r2['env'] . '/drives/' : '') ?></small></div>
        <div><span class="detail-label">Apps</span><strong><?= e($r2['apps_bucket'] !== '' ? $r2['apps_bucket'] : 'Not set') ?></strong><small><?= e($r2['env'] !== '' ? $r2['env'] . '/applications/' : '') ?></small></div>
        <div><span class="detail-label">Files on drives</span><strong><?= e($r2['files'] !== null && $r2['files']['files'] !== null ? number_format((int) $r2['files']['files']) : '—') ?></strong><small><?= e($r2['files'] !== null && $r2['files']['counted'] !== null ? 'counted ' . $r2['files']['counted'] . ' UTC' : 'press Count files') ?></small></div>
        <div><span class="detail-label">Apps bucket</span><strong><?= e($gb($r2['apps']['bytes'])) ?></strong><small><?= e(number_format($r2['apps']['applications'])) ?> apps · <?= e(number_format($r2['apps']['versions'])) ?> published packages</small></div>
    </div>
    <?php if ($r2['env'] === ''): ?>
        <p class="field-hint">Add <code>R2_ENV=staging</code> (or <code>production</code> on the live site) to .env so each site keeps to its own area of the buckets.</p>
    <?php endif; ?>
    <div class="r2-actions">
        <form method="post" action="/admin/r2/check">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button" type="submit">Test R2 now</button>
        </form>
        <form method="post" action="/admin/r2/fresh" data-pin data-confirm="Start fresh? Every member gets empty drives in <?= e($r2['storage_bucket']) ?> and their space used goes back to the starting amount. Old files are not copied.">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button button-secondary" type="submit">Start fresh (empty drives)</button>
        </form>
        <?php if ($r2['old_bucket'] !== ''): ?>
            <form method="post" action="/admin/r2/move" data-pin data-confirm="Copy every file from the old bucket into <?= e($r2['storage_bucket']) ?>? Each copy is checked against the original. Nothing is deleted.">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button-secondary" type="submit">Move files from <?= e($r2['old_bucket']) ?></button>
            </form>
        <?php endif; ?>
        <form method="post" action="/admin/r2/recount">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button button-secondary" type="submit">Count files</button>
        </form>
    </div>
    <?php if (($r2['fresh'] ?? null) !== null): ?>
        <p class="field-hint">Fresh start done <?= e((string) $r2['fresh']) ?> UTC: every drive has its empty folders in R2.</p>
    <?php endif; ?>
    <?php if ($r2['move']['started'] || $r2['move']['verified'] > 0 || $r2['move']['failed'] > 0): ?>
        <p class="field-hint">Moved and checked: <strong><?= e(number_format($r2['move']['verified'])) ?></strong> objects (<?= e($gb($r2['move']['bytes'])) ?>)<?= $r2['move']['failed'] > 0 ? ' · <strong class="text-danger">' . e((string) $r2['move']['failed']) . ' failed</strong> (press Move files again to retry)' : '' ?>. The old bucket is never changed.</p>
    <?php endif; ?>
    <?php if ($r2['check'] !== null): ?>
        <h3>Last test <small><?= e((string) $r2['check']['at']) ?> UTC · <?= $r2['check']['passed'] ? 'all steps passed' : 'problem found' ?></small></h3>
        <div class="table-wrap">
            <table class="admin-table">
                <thead><tr><th>Bucket</th><th>Step</th><th>Result</th></tr></thead>
                <tbody>
                <?php foreach ($r2['check']['steps'] as $step): ?>
                    <tr><td><?= e((string) $step['bucket']) ?></td><td><?= e((string) $step['step']) ?></td><td><span class="health-dot <?= $step['ok'] ? 'health-dark-green' : 'health-red' ?>"></span> <?= e((string) $step['detail']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="admin-panel members-panel">
    <p class="eyebrow">STORAGE ACTIVITY</p>
    <h2>Recent activity</h2>
    <div class="table-wrap">
        <table class="admin-table">
            <thead><tr><th>When (UTC)</th><th>Who</th><th>What</th><th>Item</th><th>Size</th></tr></thead>
            <tbody>
            <?php foreach ($r2['activity'] as $row): ?>
                <tr><td><?= e((string) $row['created_at']) ?></td><td><?= e((string) ($row['email'] ?? '—')) ?></td><td><?= e(ucfirst((string) $row['action'])) ?></td><td><?= e((string) $row['item']) ?></td><td><?= e(number_format((int) $row['bytes'] / 1048576, 2)) ?> MB</td></tr>
            <?php endforeach; ?>
            <?php if ($r2['activity'] === []): ?><tr><td colspan="5">No storage activity yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <h2>Failed operations <span class="tab-count"><?= e((string) count($r2['failures'])) ?></span></h2>
    <?php if ($r2['failures'] === []): ?>
        <p class="field-hint">Nothing has failed.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead><tr><th>When (UTC)</th><th>Who</th><th>What</th><th>Item</th><th>Error</th></tr></thead>
                <tbody>
                <?php foreach ($r2['failures'] as $row): ?>
                    <tr><td><?= e((string) $row['created_at']) ?></td><td><?= e((string) ($row['email'] ?? 'System')) ?></td><td><?= e((string) $row['operation']) ?></td><td><?= e((string) $row['item']) ?></td><td><?= e((string) $row['error']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <form method="post" action="/admin/r2/failures/clear">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button button-secondary" type="submit">Mark all as handled</button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>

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
