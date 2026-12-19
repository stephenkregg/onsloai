<?php
/** @var array<string, mixed> $members */
$filters = App\Services\MemberAdminService::FILTERS;
$formatBytes = static function (mixed $bytes): string {
    $bytes = (int) $bytes;
    return $bytes >= 1073741824 ? round($bytes / 1073741824, 1) . ' GB' : round($bytes / 1048576, 1) . ' MB';
};
$typeClass = static fn (string $type): string => 'member-type-' . strtolower(str_replace(' ', '-', $type));
$memberLink = static fn (array $query): string => '/admin?' . http_build_query(['section' => 'members'] + $query);
?>
<?php if (!$members['ready']): ?>
    <section class="admin-panel">
        <div>
            <p class="eyebrow">MEMBERS</p>
            <h2>One database update needed</h2>
            <p>Open <a href="/admin?section=terminal">Terminal</a>, type <code>migrate</code>, enter your PIN, and click Run. Then come back here.</p>
        </div>
    </section>
<?php elseif (isset($members['member'])): ?>
    <?php $member = $members['member']; ?>
    <?php if ($member === null): ?>
        <section class="admin-panel"><div><h2>Member not found</h2><p><a href="<?= e($memberLink([])) ?>">Back to Members</a></p></div></section>
    <?php else: ?>
        <a class="text-link member-back" href="<?= e($memberLink([])) ?>">← All members</a>
        <section class="admin-panel member-head">
            <span class="member-avatar"><?= e(mb_strtoupper(mb_substr((string) $member['first_name'], 0, 1) . mb_substr((string) $member['last_name'], 0, 1))) ?></span>
            <div>
                <h2><?= e($member['first_name'] . ' ' . $member['last_name']) ?>
                    <?php if ($member['online']): ?><span class="online-pill"><span class="health-dot health-dark-green"></span> Online</span><?php endif; ?>
                </h2>
                <p><code><?= e((string) $member['user_id']) ?></code> · <?= e((string) $member['email']) ?></p>
                <p>
                    <span class="member-type <?= e($typeClass((string) $member['member_type'])) ?>"><?= e((string) $member['member_type']) ?></span>
                    <span class="member-status member-status-<?= e((string) $member['account_status']) ?>"><?= e(ucfirst((string) $member['account_status'])) ?></span>
                    <?php if ((int) $member['is_demo'] === 1): ?><span class="demo-tag">demo</span><?php endif; ?>
                </p>
            </div>
        </section>

        <section class="member-detail-grid">
            <article class="admin-panel member-facts">
                <p class="eyebrow">ACCOUNT</p>
                <dl>
                    <dt>Joined</dt><dd><?= e(substr((string) $member['created_at'], 0, 16)) ?> UTC</dd>
                    <dt>Last active</dt><dd><?= $member['last_seen_at'] ? e(substr((string) $member['last_seen_at'], 0, 16)) . ' UTC' : '—' ?></dd>
                    <dt>Last login</dt><dd><?= $member['last_login'] ? e(substr((string) $member['last_login'], 0, 16)) . ' UTC' : '—' ?></dd>
                    <dt>Plan</dt><dd><?= e((string) ($member['plan_name'] ?? 'Free')) ?> (<?= e((string) ($member['membership_status'] ?? 'active')) ?>)<?= (int) ($member['cancel_at_period_end'] ?? 0) === 1 ? ' · cancels at period end' : '' ?></dd>
                    <dt>Renews</dt><dd><?= $member['current_period_end'] ? e(substr((string) $member['current_period_end'], 0, 10)) : '—' ?></dd>
                    <dt>Storage</dt><dd><?= e($formatBytes($member['used_bytes'])) ?> of <?= e($formatBytes($member['quota_bytes'])) ?></dd>
                    <dt>Drives</dt><dd><?= e(implode(', ', array_map(static fn (array $drive): string => (string) $drive['drive_identifier'], $member['drives'])) ?: '—') ?></dd>
                </dl>
            </article>
            <article class="admin-panel member-facts">
                <p class="eyebrow">TEAM</p>
                <?php if ($member['team'] === []): ?>
                    <p>Not in a team.</p>
                <?php else: ?>
                    <ul class="member-team">
                        <?php foreach ($member['team'] as $mate): ?>
                            <li><a href="<?= e($memberLink(['id' => $mate['id']])) ?>"><?= e($mate['first_name'] . ' ' . $mate['last_name']) ?></a> <small><?= $mate['role_key'] === 'host' ? 'Host' : 'Team Member' ?></small></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </article>
        </section>

        <?php if ($member['member_type'] !== 'Admin'): ?>
            <p class="member-quick-links"><a class="button button-secondary" href="/admin?section=remote&amp;q=<?= e(rawurlencode((string) $member['user_id'])) ?>"><?= icon_svg('eye', 'nav-icon') ?> Remote View this member</a></p>
        <?php endif; ?>
        <section class="admin-panel member-form-panel" id="edit">
            <p class="eyebrow">EDIT</p>
            <h2>Edit member</h2>
            <form class="member-form" method="post" action="/admin/members/update" data-pin>
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="id" value="<?= e((string) $member['id']) ?>">
                <label>First name <input name="first_name" value="<?= e((string) $member['first_name']) ?>" maxlength="100" required></label>
                <label>Last name <input name="last_name" value="<?= e((string) $member['last_name']) ?>" maxlength="100" required></label>
                <label>Email <input type="email" name="email" value="<?= e((string) $member['email']) ?>" maxlength="255" required></label>
                <label>Status
                    <select name="account_status" <?= $member['member_type'] === 'Admin' ? 'disabled' : '' ?>>
                        <option value="active" <?= $member['account_status'] === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="suspended" <?= $member['account_status'] === 'suspended' ? 'selected' : '' ?>>Suspended (can't sign in)</option>
                    </select>
                    <?php if ($member['member_type'] === 'Admin'): ?><input type="hidden" name="account_status" value="active"><?php endif; ?>
                </label>
                <div><button class="button" type="submit">Save changes</button></div>
            </form>
        </section>

        <section class="admin-panel member-form-panel" id="message">
            <p class="eyebrow">MESSAGE</p>
            <h2>Send a message</h2>
            <p>They'll see it as a pop-up the next time they open ONSLO AI.</p>
            <form class="member-form" method="post" action="/admin/members/message">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="id" value="<?= e((string) $member['id']) ?>">
                <label class="member-form-wide">Subject <input name="subject" maxlength="200" required></label>
                <label class="member-form-wide">Message <textarea name="body" rows="4" maxlength="5000" required></textarea></label>
                <div><button class="button" type="submit"><?= icon_svg('mail-new', 'nav-icon') ?> Send message</button></div>
            </form>
        </section>

        <?php if ($member['member_type'] !== 'Admin'): ?>
            <section class="admin-panel member-form-panel member-danger" id="delete">
                <p class="eyebrow">DELETE</p>
                <h2>Delete this member</h2>
                <p>Their account, files, and storage are removed. Their details are saved under <strong>Deleted</strong>.<?= $member['team_role'] === 'host' ? ' They host a team, so their Team Members lose access to the team.' : '' ?></p>
                <form class="member-form" method="post" action="/admin/members/delete" data-pin data-confirm="Permanently delete <?= e($member['first_name'] . ' ' . $member['last_name']) ?> and their files?">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="id" value="<?= e((string) $member['id']) ?>">
                    <label class="member-form-wide">Reason <input name="reason" maxlength="500" required placeholder="e.g. Asked to close their account"></label>
                    <label class="confirm-label"><input type="checkbox" name="confirm_delete" value="yes" required> I understand this can't be undone</label>
                    <div><button class="button button-danger" type="submit">Delete member</button></div>
                </form>
            </section>
        <?php endif; ?>
    <?php endif; ?>
<?php elseif (isset($members['deleted'])): ?>
    <?php $deleted = $members['deleted']; ?>
    <a class="text-link member-back" href="<?= e($memberLink(['filter' => 'deleted'])) ?>">← Deleted members</a>
    <?php if ($deleted === null): ?>
        <section class="admin-panel"><div><h2>Not found</h2></div></section>
    <?php else: ?>
        <section class="admin-panel member-facts">
            <p class="eyebrow">DELETED MEMBER</p>
            <h2><?= e($deleted['first_name'] . ' ' . $deleted['last_name']) ?></h2>
            <dl>
                <dt>User ID</dt><dd><code><?= e((string) $deleted['user_id']) ?></code></dd>
                <dt>Email</dt><dd><?= e((string) $deleted['email']) ?></dd>
                <dt>Member type</dt><dd><?= e((string) $deleted['member_type']) ?></dd>
                <dt>Deleted</dt><dd><?= e((string) $deleted['deleted_at']) ?> UTC</dd>
                <dt>Reason</dt><dd><?= e((string) $deleted['reason']) ?></dd>
                <dt>Joined</dt><dd><?= e((string) ($deleted['snapshot']['created_at'] ?? '—')) ?></dd>
                <dt>Plan</dt><dd><?= e((string) ($deleted['snapshot']['plan_name'] ?? '—')) ?> (<?= e((string) ($deleted['snapshot']['membership_status'] ?? '—')) ?>)</dd>
                <dt>Storage used</dt><dd><?= e($formatBytes($deleted['snapshot']['used_bytes'] ?? 0)) ?></dd>
            </dl>
        </section>
    <?php endif; ?>
<?php else: ?>
    <?php $list = $members['list']; ?>
    <section class="admin-panel members-panel">
        <form class="members-search" method="get" action="/admin">
            <input type="hidden" name="section" value="members">
            <input type="hidden" name="filter" value="<?= e($members['filter']) ?>">
            <?= icon_svg('search', 'nav-icon') ?>
            <input type="search" name="q" value="<?= e($members['query']) ?>" placeholder="Search by name, email, or User ID" aria-label="Search members">
            <button class="button" type="submit">Search</button>
        </form>
        <nav class="members-filters" aria-label="Member types">
            <?php foreach ($filters as $filterKey => $filterLabel): ?>
                <a href="<?= e($memberLink(['filter' => $filterKey, 'q' => $members['query']])) ?>" class="<?= $members['filter'] === $filterKey ? 'active' : '' ?>">
                    <?= e($filterLabel) ?> <span class="tab-count"><?= e((string) ($members['counts'][$filterKey] ?? 0)) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <?php if ($list['rows'] === []): ?>
            <div class="empty-state"><strong>No members found</strong><span>Try a different search or filter.</span></div>
        <?php elseif ($members['filter'] === 'deleted'): ?>
            <div class="table-wrap">
                <table class="admin-table members-table">
                    <thead><tr><th>User ID</th><th>First name</th><th>Last name</th><th>Email</th><th>Member Type</th><th>Deleted</th><th>Reason</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($list['rows'] as $row): ?>
                        <tr>
                            <td><code><?= e((string) $row['user_id']) ?></code></td>
                            <td><?= e((string) $row['first_name']) ?></td>
                            <td><?= e((string) $row['last_name']) ?></td>
                            <td><?= e((string) $row['email']) ?></td>
                            <td><?= e((string) $row['member_type']) ?></td>
                            <td><?= e(substr((string) $row['deleted_at'], 0, 10)) ?></td>
                            <td><?= e(mb_strimwidth((string) $row['reason'], 0, 40, '…')) ?></td>
                            <td class="member-actions"><a href="<?= e($memberLink(['deleted_id' => $row['id']])) ?>" title="View" aria-label="View"><?= icon_svg('eye', 'nav-icon') ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table members-table">
                    <thead><tr><th>User ID</th><th>First name</th><th>Last name</th><th>Email</th><th>Member Type</th><th>Status</th><th>Online</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($list['rows'] as $row): ?>
                        <?php $viewUrl = $memberLink(['id' => $row['id']]); ?>
                        <tr class="member-row">
                            <td><a href="<?= e($viewUrl) ?>"><code><?= e((string) $row['user_id']) ?></code></a></td>
                            <td><a href="<?= e($viewUrl) ?>"><?= e((string) $row['first_name']) ?></a></td>
                            <td><a href="<?= e($viewUrl) ?>"><?= e((string) $row['last_name']) ?></a></td>
                            <td><?= e((string) $row['email']) ?></td>
                            <td><span class="member-type <?= e($typeClass((string) $row['member_type'])) ?>"><?= e((string) $row['member_type']) ?></span><?= (int) $row['is_demo'] === 1 ? ' <span class="demo-tag">demo</span>' : '' ?></td>
                            <td>
                                <span class="member-status member-status-<?= e((string) $row['account_status']) ?>"><?= e(ucfirst((string) $row['account_status'])) ?></span>
                                <?php if (in_array($row['membership_status'], ['canceled', 'past_due'], true)): ?><span class="demo-tag"><?= e($row['membership_status'] === 'canceled' ? 'cancelled' : 'past due') ?></span><?php endif; ?>
                            </td>
                            <td><?= $row['online'] ? '<span class="health-dot health-dark-green" title="Online now"></span>' : '<span class="health-dot member-offline-dot" title="Offline"></span>' ?></td>
                            <td class="member-actions">
                                <a href="<?= e($viewUrl) ?>#edit" title="Edit" aria-label="Edit <?= e($row['first_name'] . ' ' . $row['last_name']) ?>"><?= icon_svg('pencil', 'nav-icon') ?></a>
                                <a href="<?= e($viewUrl) ?>" title="View" aria-label="View <?= e($row['first_name'] . ' ' . $row['last_name']) ?>"><?= icon_svg('eye', 'nav-icon') ?></a>
                                <a href="<?= e($viewUrl) ?>#message" title="Message" aria-label="Message <?= e($row['first_name'] . ' ' . $row['last_name']) ?>"><?= icon_svg('mail-new', 'nav-icon') ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if ($list['pages'] > 1): ?>
            <nav class="members-pages" aria-label="Pages">
                <?php if ($list['page'] > 1): ?><a href="<?= e($memberLink(['filter' => $members['filter'], 'q' => $members['query'], 'page' => $list['page'] - 1])) ?>">← Previous</a><?php endif; ?>
                <span>Page <?= e((string) $list['page']) ?> of <?= e((string) $list['pages']) ?> · <?= e((string) $list['total']) ?> members</span>
                <?php if ($list['page'] < $list['pages']): ?><a href="<?= e($memberLink(['filter' => $members['filter'], 'q' => $members['query'], 'page' => $list['page'] + 1])) ?>">Next →</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>
<?php endif; ?>
