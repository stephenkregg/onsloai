<?php
/** @var array<string, mixed> $remote */
$statusLabels = [
    'pending' => 'Waiting for member',
    'approved' => 'Allowed — ready to start',
    'denied' => 'Denied',
    'used' => 'Viewed',
    'expired' => 'Expired',
];
?>
<?php if (!$remote['ready']): ?>
    <section class="admin-panel">
        <div>
            <p class="eyebrow">REMOTE VIEW</p>
            <h2>One database update needed</h2>
            <p>Open <a href="/admin?section=terminal">Terminal</a>, type <code>migrate</code> and click Run. Then come back here.</p>
        </div>
    </section>
<?php else: ?>
    <section class="admin-panel members-panel">
        <p class="eyebrow">REMOTE VIEW</p>
        <h2>See a member's account as they see it</h2>
        <p class="field-hint">Read-only: you can look at their Storage, Messenger, Calendar, Apps and more, but not change anything. Viewing ends after 1 hour. Ask permission first; use Override only when you must. Overrides are recorded with your reason in the admin log and Console.</p>
        <form class="members-search remote-search" method="get" action="/admin">
            <input type="hidden" name="section" value="remote">
            <?= icon_svg('search', 'nav-icon') ?>
            <input type="search" name="q" value="<?= e($remote['query']) ?>" placeholder="Find a member by name, User ID, or email" aria-label="Find a member" autofocus>
            <button class="button" type="submit">Find</button>
        </form>

        <?php if ($remote['query'] !== '' && $remote['results'] === []): ?>
            <div class="empty-state"><strong>No members found</strong><span>Admin accounts can't be viewed.</span></div>
        <?php endif; ?>
        <?php foreach ($remote['results'] as $result): ?>
            <article class="remote-result">
                <div class="remote-result-who">
                    <strong><?= e($result['first_name'] . ' ' . $result['last_name']) ?></strong>
                    <code><?= e((string) $result['user_id']) ?></code>
                    <span><?= e((string) $result['email']) ?></span>
                </div>
                <form class="remote-ask" method="post" action="/admin/remote/request">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="id" value="<?= e((string) $result['id']) ?>">
                    <input name="reason" maxlength="300" placeholder="Reason shown to the member (optional)">
                    <button class="button" type="submit">Ask permission</button>
                </form>
                <details class="remote-override">
                    <summary>Override without asking</summary>
                    <form method="post" action="/admin/remote/start" data-confirm="View this account WITHOUT telling the member? This is recorded in the admin log.">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="mode" value="override">
                        <input type="hidden" name="id" value="<?= e((string) $result['id']) ?>">
                        <input name="reason" maxlength="300" required minlength="5" placeholder="Why? (kept in the admin log)">
                        <button class="button button-danger" type="submit">Override &amp; view</button>
                    </form>
                    <small>The member is not notified.</small>
                </details>
            </article>
        <?php endforeach; ?>
    </section>

    <section class="admin-panel members-panel">
        <p class="eyebrow">REQUESTS</p>
        <h2>Recent Remote View requests</h2>
        <?php if ($remote['recent'] === []): ?>
            <p class="field-hint">No requests yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table members-table">
                    <thead><tr><th>Member</th><th>When</th><th>Type</th><th>Status</th><th>Reason</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($remote['recent'] as $request): ?>
                        <tr>
                            <td><?= e($request['first_name'] . ' ' . $request['last_name']) ?> <code><?= e((string) $request['user_id']) ?></code></td>
                            <td><?= e(substr((string) $request['created_at'], 0, 16)) ?> UTC</td>
                            <td><?= (int) $request['is_override'] === 1 ? '<span class="demo-tag">override</span>' : 'Asked' ?></td>
                            <td><span class="remote-status remote-status-<?= e((string) $request['status']) ?>"><?= e($statusLabels[$request['status']] ?? (string) $request['status']) ?></span></td>
                            <td><?= e(mb_strimwidth((string) $request['reason'], 0, 50, '…')) ?></td>
                            <td>
                                <?php if ($request['status'] === 'approved'): ?>
                                    <form class="remote-start" method="post" action="/admin/remote/start">
                                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="request_id" value="<?= e((string) $request['id']) ?>">
                                        <button class="button" type="submit"><?= icon_svg('eye', 'nav-icon') ?> Start viewing</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="field-hint">Refresh this page to see a member's answer. Permission lasts 30 minutes after they allow it.</p>
        <?php endif; ?>
    </section>
<?php endif; ?>
