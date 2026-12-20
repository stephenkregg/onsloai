<section class="page-heading">
    <div>
        <p class="eyebrow">SUPER ADMIN</p>
        <h1>Settings</h1>
        <p class="page-subtitle">Every Super Admin setting, grouped by area.</p>
    </div>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<nav class="settings-tabs" aria-label="Admin settings">
    <?php foreach ($settingsTabs as $tabKey => $tabLabel): ?>
        <a href="/admin/settings?tab=<?= e($tabKey) ?>" class="<?= $tab === $tabKey ? 'selected' : '' ?>" <?= $tab === $tabKey ? 'aria-current="page"' : '' ?>><?= e($tabLabel) ?><?php if ($tabKey === 'demo-users'): ?> <span class="tab-count"><?= e((string) $demoUserCount) ?></span><?php endif; ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'plans'): ?>
    <?php
    $money = static fn (?int $cents): string => $cents === null || $cents === 0 ? '—' : '$' . number_format($cents / 100, 2);
    $editing = null;
    foreach ($membershipPlans as $candidate) {
        if ($candidate['plan_key'] === $editPlanKey) {
            $editing = $candidate;
        }
    }
    ?>
    <section class="admin-panel plan-panel">
        <div class="plan-editor-head">
            <div>
                <p class="eyebrow">PLANS</p>
                <h2>Plans members can upgrade to</h2>
            </div>
            <a class="button plan-create-button" href="/admin/settings?tab=plans&amp;edit=new#plan-form">Create New Plan</a>
        </div>
        <p class="field-hint">Available plans show on members' Billing and Upgrade pages and are bought through Stripe. Saving a plan updates storage and tokens for everyone on it; price changes apply to new checkouts.</p>

        <div class="plan-table-wrap">
        <table class="plan-table">
            <thead>
                <tr><th>Title</th><th>Description</th><th>Monthly Price</th><th>Yearly Price</th><th>Available</th><th>Best Value</th><th><span class="visually-hidden">Actions</span></th></tr>
            </thead>
            <tbody>
                <?php foreach ($membershipPlans as $plan): ?>
                    <?php $isPaidPlan = App\Services\MembershipPlanService::isPaid($plan); $members = (int) ($planMemberCounts[$plan['plan_key']] ?? 0); ?>
                    <tr class="<?= $editPlanKey === $plan['plan_key'] ? 'is-editing' : '' ?>">
                        <td><strong><?= e($plan['display_name']) ?></strong><br><span class="plan-member-count" title="<?= e((string) $members) ?> member<?= $members === 1 ? '' : 's' ?> on this plan"><?= icon_svg('users') ?><span class="visually-hidden">Members: </span><?= e((string) $members) ?></span></td>
                        <td class="plan-table-description"><?= e($plan['description']) ?></td>
                        <td><?= $isPaidPlan ? e($money($plan['price_cents'])) : 'Free' ?></td>
                        <td><?= $isPaidPlan ? e($money($plan['yearly_price_cents'])) : '—' ?></td>
                        <td>
                            <form method="post" action="/admin/membership-plans/availability" data-pin data-confirm="<?= $plan['enabled'] ? 'Hide ' . e($plan['display_name']) . ' from members?' : 'Make ' . e($plan['display_name']) . ' available to members?' ?>">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="plan_key" value="<?= e($plan['plan_key']) ?>">
                                <input type="hidden" name="enabled" value="<?= $plan['enabled'] ? '0' : '1' ?>">
                                <input type="checkbox" aria-label="<?= e($plan['display_name']) ?> available" <?= $plan['enabled'] ? 'checked' : '' ?> <?= $plan['plan_key'] === 'free' ? 'disabled title="New members always join this plan"' : 'data-submit-on-change data-revert-on-cancel' ?>>
                            </form>
                        </td>
                        <td>
                            <form method="post" action="/admin/membership-plans/best-value" data-pin data-confirm="<?= $plan['best_value'] ? 'Remove the Best Value mark from ' . e($plan['display_name']) . '?' : 'Mark ' . e($plan['display_name']) . ' as Best Value? Only one plan can have it.' ?>">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="plan_key" value="<?= e($plan['plan_key']) ?>">
                                <input type="hidden" name="best_value" value="<?= $plan['best_value'] ? '0' : '1' ?>">
                                <input type="checkbox" aria-label="<?= e($plan['display_name']) ?> is Best Value" <?= $plan['best_value'] ? 'checked' : '' ?> data-submit-on-change data-revert-on-cancel>
                            </form>
                        </td>
                        <td class="plan-table-actions">
                            <a class="icon-button" href="/admin/settings?tab=plans&amp;edit=<?= e(rawurlencode($plan['plan_key'])) ?>#plan-form" title="Edit <?= e($plan['display_name']) ?>" aria-label="Edit <?= e($plan['display_name']) ?>"><?= icon_svg('pencil') ?></a>
                            <form method="post" action="/admin/membership-plans/duplicate" data-pin data-confirm="Make a copy of <?= e($plan['display_name']) ?>?">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="plan_key" value="<?= e($plan['plan_key']) ?>">
                                <button class="icon-button" type="submit" title="Duplicate <?= e($plan['display_name']) ?>" aria-label="Duplicate <?= e($plan['display_name']) ?>"><?= icon_svg('copy') ?></button>
                            </form>
                            <?php if (!in_array($plan['plan_key'], ['free', 'pro'], true)): ?>
                                <form method="post" action="/admin/membership-plans/delete" data-pin data-confirm="Delete <?= e($plan['display_name']) ?>? This can't be undone.">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="plan_key" value="<?= e($plan['plan_key']) ?>">
                                    <button class="icon-button icon-button-danger" type="submit" title="Delete <?= e($plan['display_name']) ?>" aria-label="Delete <?= e($plan['display_name']) ?>" <?= $members > 0 ? 'disabled' : '' ?>><?= icon_svg('trash') ?></button>
                                </form>
                            <?php else: ?>
                                <span class="icon-button icon-button-placeholder" title="Built-in plans can't be deleted" aria-hidden="true"></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>

    <?php if ($editPlanKey === 'new' || $editing !== null): ?>
        <section class="admin-panel plan-panel" id="plan-form">
            <div class="plan-editor-head">
                <h2><?= $editing === null ? 'Create New Plan' : 'Edit ' . e($editing['display_name']) ?></h2>
                <a class="text-link" href="/admin/settings?tab=plans">Close</a>
            </div>
            <?php $planForm = $editing; require __DIR__ . '/plan-form.php'; ?>
        </section>
    <?php endif; ?>
    <span id="packs"></span>
    <?php $sectionKind = App\Services\AddonPackService::SEATS; $sectionPacks = $seatPacks; require __DIR__ . '/pack-section.php'; ?>
    <?php $sectionKind = App\Services\AddonPackService::AI_CREDITS; $sectionPacks = $aiCreditPacks; require __DIR__ . '/pack-section.php'; ?>
<?php elseif ($tab === 'demo-users'): ?>
    <div class="demo-tools-grid">
        <section class="admin-panel demo-tool">
            <div>
                <p class="eyebrow">TEST ACCOUNTS</p>
                <h2>Demo Users <span class="tab-count"><?= e((string) $demoUserCount) ?></span></h2>
                <p>Realistic test accounts: about 4 in 10 are paid Host Members with their own team, most teams get Team Members, and the rest are free members (a few cancelled a paid plan). They use reserved <code>.invalid</code> emails, so they never receive email.</p>
            </div>
            <form class="demo-create-form" method="post" action="/admin/demo-users/create" data-demo-job="users-add" data-demo-total="100" data-demo-max="500" data-demo-size="10" data-demo-label="demo users">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <div class="demo-amount-row">
                    <label>How many <input type="number" name="amount" value="100" min="1" max="500" required></label>
                    <button class="button" type="submit">Add Demo Users</button>
                </div>
                <small class="field-hint">Can take a minute or two.</small>
            </form>
            <div class="demo-progress" data-demo-progress hidden>
                <div class="demo-progress-track"><div class="demo-progress-fill" data-demo-fill></div></div>
                <span data-demo-text>Starting…</span>
            </div>
            <form class="demo-remove-form" method="post" action="/admin/demo-users/remove" data-confirm="Permanently remove every demo user, their teams, and their private files?" data-demo-job="users-remove" data-demo-total="<?= e((string) $demoUserCount) ?>" data-demo-size="10" data-demo-label="demo users">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="confirm_remove" value="yes">
                <button class="button button-danger" type="submit" <?= $demoUserCount === 0 ? 'disabled' : '' ?>>Remove all demo users</button>
            </form>
        </section>

        <section class="admin-panel demo-tool">
            <div>
                <p class="eyebrow">TEST APPS</p>
                <h2>Demo Apps <span class="tab-count"><?= e((string) $demoAppCount) ?></span></h2>
                <p>Adds published AppZone apps across many categories: about 4 in 10 free, the rest paid ($0.99–$19.99), some premium, with views, sales, ratings, and installs. Most are owned by demo users, so add demo users first for the most realistic result. Real apps are never touched.</p>
            </div>
            <form class="demo-create-form" method="post" action="/admin/demo-apps/create" data-demo-job="apps-add" data-demo-total="50" data-demo-max="200" data-demo-size="5" data-demo-label="demo apps">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <div class="demo-amount-row">
                    <label>How many <input type="number" name="amount" value="50" min="1" max="200" required></label>
                    <button class="button" type="submit">Add Demo Apps</button>
                </div>
            </form>
            <div class="demo-progress" data-demo-progress hidden>
                <div class="demo-progress-track"><div class="demo-progress-fill" data-demo-fill></div></div>
                <span data-demo-text>Starting…</span>
            </div>
            <form class="demo-remove-form" method="post" action="/admin/demo-apps/remove" data-confirm="Remove every demo app, with its ratings and installs?" data-demo-job="apps-remove" data-demo-total="<?= e((string) $demoAppCount) ?>" data-demo-size="<?= e((string) max(1, $demoAppCount)) ?>" data-demo-label="demo apps">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button-danger" type="submit" <?= $demoAppCount === 0 ? 'disabled' : '' ?>>Remove all demo apps</button>
            </form>
        </section>
    </div>

    <section class="admin-panel demo-list-panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">ISOLATED ACCOUNTS</p>
                <h2>Demo Users <span class="tab-count"><?= e((string) $demoUserCount) ?></span></h2>
            </div>
        </div>
        <?php if ($demoUsers === []): ?>
            <div class="empty-state">
                <span class="empty-icon">◇</span>
                <strong>No demo users yet</strong>
                <span>Use Add Demo Users above to create test accounts.</span>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Name</th><th>Email</th><th>Plan</th><th>Team</th><th>Joined</th></tr></thead>
                    <tbody>
                    <?php foreach ($demoUsers as $demoUser): ?>
                        <tr>
                            <td><?= e($demoUser['first_name'] . ' ' . $demoUser['last_name']) ?></td>
                            <td><code><?= e($demoUser['email']) ?></code></td>
                            <td><?= e($demoUser['plan']) ?><?= $demoUser['membership_status'] === 'canceled' ? ' <span class="demo-tag">cancelled</span>' : '' ?></td>
                            <td><?= e(match ($demoUser['team_role']) { 'host' => 'Host', 'member' => 'Team Member', default => '—' }) ?></td>
                            <td><?= e(substr($demoUser['created_at'], 0, 10)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($demoUserCount > count($demoUsers)): ?>
                <p class="field-hint">Showing the newest <?= e((string) count($demoUsers)) ?> accounts. Remove all deletes every demo account.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php elseif ($tab === 'storage'): ?>
    <?php $info = $groupInfo; $gbText = static fn (int $bytes): string => number_format($bytes / 1073741824, $bytes >= 10737418240 ? 0 : 1) . ' GB'; ?>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">STORAGE</p>
            <h2>Where files are kept</h2>
            <dl class="settings-list">
                <dt>Storage system</dt><dd><?= e(['r2' => 'Cloudflare R2', 'local' => 'Server folders', 'database' => 'Database', 'webdav' => 'WebDAV'][$info['driver']] ?? $info['driver']) ?> <small>(APP_STORAGE_DRIVER in .env)</small></dd>
                <?php if ($info['driver'] === 'r2'): ?><dt>R2 bucket</dt><dd><code><?= e($info['bucket']) ?></code></dd><?php endif; ?>
                <dt>Status</dt><dd><span class="member-status member-status-<?= $info['readiness']['ready'] ? 'active' : 'suspended' ?>"><?= $info['readiness']['ready'] ? 'Working' : 'Needs attention' ?></span> — <?= e($info['readiness']['detail']) ?></dd>
                <dt>Folder layout</dt><dd><code>USD-&lt;user id&gt;/USD-&lt;user id&gt;-001</code>, <code>-002</code> … one folder per member, one per drive</dd>
                <dt>Check it</dt><dd>Run <code>storage:check-r2</code> in <a href="/admin?section=terminal">Terminal</a></dd>
            </dl>
        </div>
    </section>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">PLANS</p>
            <h2>Storage included with each plan</h2>
            <dl class="settings-list">
                <?php foreach ($info['plans'] as $plan): ?>
                    <dt><?= e($plan['display_name']) ?></dt><dd><?= e($gbText((int) $plan['storage_quota_bytes'])) ?><?= $plan['plan_key'] === 'admin' ? ' (Super Admin)' : '' ?></dd>
                <?php endforeach; ?>
            </dl>
            <p class="field-hint">Change these on <a href="/admin/settings?tab=plans">Plans</a>. See actual use on <a href="/admin?section=storage">USD (User Storage Drives)</a>.</p>
        </div>
    </section>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">ADD-ONS</p>
            <h2>Extra storage packages (monthly)</h2>
            <dl class="settings-list">
                <?php foreach ($info['packages'] as $package): ?>
                    <dt><?= e($package['label']) ?></dt><dd>$<?= e(number_format($package['price_cents'] / 100, 2)) ?> / month</dd>
                <?php endforeach; ?>
            </dl>
        </div>
    </section>
<?php elseif ($tab === 'legal'): ?>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">TERMS &amp; PRIVACY</p>
            <h2>Legal pages</h2>
            <p>These start as drafts written for ONSLO AI (including the support-access / Remote View part). <strong>They are a starting point, not legal advice</strong> — read them carefully, fill in every [square-bracket] placeholder, and ideally have a lawyer review them. Once published they appear at <code>/terms</code> and <code>/privacy</code>, in the website footer, and in the sign-up box.</p>
            <p class="field-hint">Formatting: a line starting with <code># </code> is a heading, a line starting with <code>- </code> is a bullet, and a blank line starts a new paragraph.</p>
        </div>
    </section>
    <?php foreach ($groupInfo as $legalPage): ?>
        <section class="admin-panel settings-group legal-editor" id="legal-<?= e($legalPage['key']) ?>">
            <div class="legal-editor-head">
                <h2><?= e($legalPage['title']) ?></h2>
                <span class="member-status member-status-<?= $legalPage['published_at'] !== null ? 'active' : 'suspended' ?>"><?= $legalPage['published_at'] !== null ? 'Published ' . e(substr((string) $legalPage['published_at'], 0, 10)) : ($legalPage['is_draft_template'] ? 'Starter draft — not published' : 'Draft — not published') ?></span>
            </div>
            <form method="post" action="/admin/legal" data-pin="publish unpublish">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="page" value="<?= e($legalPage['key']) ?>">
                <textarea name="text" rows="18" maxlength="100000" class="legal-textarea"><?= e($legalPage['text']) ?></textarea>
                <div class="legal-buttons">
                    <button class="button button-secondary" type="submit" name="action" value="save">Save draft</button>
                    <button class="button" type="submit" name="action" value="publish"><?= $legalPage['published_at'] !== null ? 'Publish changes' : 'Publish' ?></button>
                    <?php if ($legalPage['published_at'] !== null): ?>
                        <a class="text-link" href="/<?= e($legalPage['key']) ?>" target="_blank" rel="noopener">View page</a>
                        <button class="button button-danger" type="submit" name="action" value="unpublish" formnovalidate>Take down</button>
                    <?php endif; ?>
                </div>
            </form>
        </section>
    <?php endforeach; ?>
<?php elseif ($tab === 'calendars'): ?>
    <?php $info = $groupInfo; ?>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">CALENDARS</p>
            <h2>Calendar rules and use</h2>
            <dl class="settings-list">
                <dt>Personal calendars</dt><dd>Free members: 1 · Paid Host Members and Super Admin: up to 5</dd>
                <dt>Team calendar</dt><dd>Every paid Host Member's team gets one shared Team Calendar</dd>
                <dt>Personal calendars made</dt><dd><?= e(number_format($info['personal'])) ?></dd>
                <dt>Team calendars</dt><dd><?= e(number_format($info['team'])) ?></dd>
                <dt>Events</dt><dd><?= e(number_format($info['events'])) ?> total · <?= e(number_format($info['upcoming'])) ?> upcoming</dd>
            </dl>
        </div>
    </section>
<?php elseif ($tab === 'apps'): ?>
    <?php $info = $groupInfo; ?>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">APPZONE</p>
            <h2>Apps &amp; AppZone</h2>
            <dl class="settings-list">
                <dt>Apps in AppZone</dt><dd><?= e((string) $info['total']) ?> (<?= e((string) $info['published']) ?> published, <?= e((string) $info['paid']) ?> paid, <?= e((string) $info['premium']) ?> premium)</dd>
                <dt>Made by developers</dt><dd><?= e((string) $info['developer_apps']) ?></dd>
                <dt>Installs</dt><dd><?= e(number_format($info['installs'])) ?></dd>
                <dt>Demo apps</dt><dd><?= e((string) $info['demo']) ?> · <a href="/admin/settings?tab=demo-users">Demo Data</a></dd>
                <dt>ONSLO AI fee</dt><dd><?= App\Services\FinancialLedgerService::FEE_PERCENT ?>% of each app sale</dd>
                <dt>Developer payouts</dt><dd>After <?= App\Services\FinancialLedgerService::HOLD_DAYS ?> days, on the 1st and 15th of each month, by Cash App · <a href="/admin?section=financial&amp;tab=payable">Accounts Payable</a></dd>
            </dl>
            <p><a class="button" href="/admin/appzone">Open the AppZone catalog</a></p>
        </div>
    </section>
<?php elseif ($tab === 'integrations'): ?>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">EMAIL &amp; INTEGRATIONS</p>
            <h2>Email, SMS, and other services</h2>
            <p>Resend sends emails (like developer payout confirmations). Twilio sends SMS team invitations. All service keys, including Claude and Stripe, are on the <a href="/admin/settings?tab=launch">API Keys</a> tab. Cloudflare R2 keys live in the server <code>.env</code> file.</p>
        </div>
    </section>
    <?php $cardKeys = array_values(array_intersect(['resend', 'twilio', 'openai'], array_keys($providerDefinitions))); require __DIR__ . '/provider-cards.php'; ?>
<?php elseif ($tab === 'security'): ?>
    <?php $info = $groupInfo; ?>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">ADMIN PIN</p>
            <h2><?= $pinIsSet ? 'Change your Admin PIN' : 'Create your Admin PIN' ?></h2>
            <p>Asked for before major changes: changing a member's status or email, deleting members, Remote View, going offline, updating, paying developers, and Terminal commands that change data.</p>
            <form class="pin-form" method="post" action="/admin/pin">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="return" value="security">
                <?php if ($pinIsSet): ?><input type="password" name="current_pin" inputmode="numeric" maxlength="4" required placeholder="Current" aria-label="Current PIN"><?php endif; ?>
                <input type="password" name="new_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="New" aria-label="New PIN">
                <input type="password" name="new_pin_confirm" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="Again" aria-label="New PIN again">
                <button class="button" type="submit">Save PIN</button>
            </form>
            <p class="field-hint">To change an admin password, run <code>php bin/console admin:set-password</code> in cPanel Terminal.</p>
        </div>
    </section>
    <section class="admin-panel members-panel">
        <p class="eyebrow">ADMINS</p>
        <h2>Super Admin accounts</h2>
        <ul class="member-team">
            <?php foreach ($info['admins'] as $adminRow): ?>
                <li><?= e($adminRow['first_name'] . ' ' . $adminRow['last_name']) ?> <code><?= e((string) $adminRow['user_id']) ?></code> <small><?= e((string) $adminRow['email']) ?> · since <?= e(substr((string) $adminRow['created_at'], 0, 10)) ?></small></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <section class="admin-panel members-panel">
        <p class="eyebrow">ADMIN LOG</p>
        <h2>Recent admin actions</h2>
        <div class="table-wrap">
            <table class="admin-table members-table">
                <thead><tr><th>When (UTC)</th><th>Admin</th><th>Action</th><th>Member</th><th>Details</th></tr></thead>
                <tbody>
                <?php foreach ($info['log'] as $entry): ?>
                    <tr><td><?= e(substr((string) $entry['created_at'], 0, 16)) ?></td><td><?= e((string) ($entry['first_name'] ?? '—')) ?></td><td><code><?= e((string) $entry['action']) ?></code></td><td><?= e((string) ($entry['target_user_id'] ?? '')) ?></td><td><?= e(mb_strimwidth((string) $entry['detail'], 0, 120, '…')) ?></td></tr>
                <?php endforeach; ?>
                <?php if ($info['log'] === []): ?><tr><td colspan="5">No admin actions recorded yet.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php elseif ($tab === 'website'): ?>
    <?php $info = $groupInfo; ?>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">WEBSITE</p>
            <h2>Website status</h2>
            <dl class="settings-list">
                <dt>Status</dt><dd><span class="health-dot <?= $info['offline'] ? 'health-black' : 'health-dark-green' ?>"></span> <?= $info['offline'] ? 'Offline since ' . e((string) $info['offline_since']) . ' UTC' : 'Online' ?></dd>
                <dt>Last updated</dt><dd><?= $info['last_update'] !== null ? e($info['last_update']['deployed_at']) . ' UTC · version <code>' . e($info['last_update']['commit']) . '</code>' : 'Not recorded yet' ?></dd>
                <dt>Update button</dt><dd><?= $info['can_update'] ? 'Ready (GitHub token set)' : 'Needs GITHUB_DEPLOY_TOKEN in .env' ?></dd>
                <dt>Website address</dt><dd><?= e($info['app_url'] !== '' ? $info['app_url'] : 'APP_URL not set') ?></dd>
                <dt>Debug mode</dt><dd><?= $info['debug'] ? 'On (turn off before launch)' : 'Off' ?></dd>
            </dl>
            <p><a class="button" href="/admin?section=overview#website-status">Go offline / online, or Update</a></p>
        </div>
    </section>
<?php elseif ($tab === 'updates'): ?>
    <!-- Receive Claude test: this line arrived from a claude/ branch. -->
    <?php $info = $groupInfo; ?>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">UPDATES</p>
            <h2>Update the website</h2>
            <dl class="settings-list">
                <dt>Last updated</dt><dd><?= $info['last_update'] !== null ? e($info['last_update']['deployed_at']) . ' UTC · <code>' . e($info['last_update']['commit']) . '</code> · ' . e($info['last_update']['message']) : 'Not recorded yet' ?></dd>
            </dl>
            <p><strong>Update</strong> publishes the newest version on GitHub. <strong>Receive Claude</strong> first merges the edits Claude made in chat (GitHub branches named <code>claude/…</code>), then publishes them.</p>
            <?php if ($info['can_update']): ?>
                <div class="settings-actions">
                    <form class="site-action" method="post" action="/admin/receive-claude" data-confirm="Merge the edits Claude made in chat into the website and publish them?">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="return" value="updates">
                        <button class="button button-orange" type="submit">Receive Claude</button>
                    </form>
                    <form class="site-action" method="post" action="/admin/update" data-pin data-confirm="Update the website with the newest version from GitHub?">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="return" value="updates">
                        <button class="button button-green" type="submit">Update</button>
                    </form>
                </div>
            <?php else: ?>
                <div class="settings-actions">
                    <button class="button button-orange" type="button" disabled>Receive Claude</button>
                    <button class="button button-green" type="button" disabled>Update</button>
                </div>
                <p class="field-hint">Both need <code>GITHUB_DEPLOY_TOKEN</code> in the server <code>.env</code>: a GitHub token for the onsloai repository with "Actions: Read and write" and "Contents: Read and write".</p>
            <?php endif; ?>
        </div>
    </section>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">UPLOAD A ZIP</p>
            <h2>Upload the website as a .zip</h2>
            <p>Uploading only stores the zip. Nothing changes until you select <strong>Extract</strong>, which writes its files over the live website. <code>.env</code>, <code>var/</code> (database and private storage) and <code>public/uploads/</code> are never touched. A single wrapping folder (like <code>onsloai-main/</code> from GitHub's Download ZIP) is removed automatically.</p>
            <?php if (!$info['zip_available']): ?>
                <p class="field-hint">This server is missing PHP's zip extension. Turn on <code>zip</code> in cPanel → Select PHP Version → Extensions.</p>
            <?php elseif ($info['pending'] !== null): ?>
                <?php $pending = $info['pending']; ?>
                <dl class="settings-list">
                    <dt>Ready to extract</dt><dd><?= e($pending['name']) ?> · <?= e(App\Services\UpdatePackageService::formatBytes($pending['size'])) ?> · <?= e((string) $pending['files']) ?> files</dd>
                    <dt>Uploaded</dt><dd><?= e($pending['uploaded_at']) ?> UTC</dd>
                    <?php if ($pending['prefix'] !== ''): ?><dt>Top folder removed</dt><dd><code><?= e($pending['prefix']) ?></code></dd><?php endif; ?>
                </dl>
                <div class="settings-actions">
                    <form class="site-action" method="post" action="/admin/update-package/extract" data-pin data-confirm="Extract <?= e($pending['name']) ?> over the live website? Files with the same name are replaced.">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <button class="button button-danger" type="submit">Extract</button>
                    </form>
                    <form class="site-action" method="post" action="/admin/update-package/discard">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <button class="button button-secondary" type="submit">Remove zip</button>
                    </form>
                </div>
            <?php else: ?>
                <form method="post" action="/admin/update-package/upload" enctype="multipart/form-data">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="file" name="package" accept=".zip,application/zip" required>
                    <button class="button" type="submit">Upload zip</button>
                    <p class="field-hint">Up to <?= e(App\Services\UpdatePackageService::formatBytes((int) $info['upload_limit'])) ?> on this server.</p>
                </form>
            <?php endif; ?>
            <?php if (!$pinIsSet): ?>
                <p class="field-hint">Update and Extract ask for your Admin PIN. Create it on the <a href="/admin?section=terminal">Terminal</a> page first.</p>
            <?php endif; ?>
        </div>
    </section>
<?php else: ?>
    <section class="admin-panel settings-group">
        <div>
            <p class="eyebrow">API KEYS</p>
            <h2>Connected services</h2>
            <p>Save each service's keys and select Save &amp; verify. Keys are encrypted and never shown again.</p>
        </div>
    </section>
    <?php $cardKeys = array_values(array_intersect(['claude', 'stripe', 'resend', 'cloudflare_r2', 'twilio', 'openai'], array_keys($providerDefinitions))); require __DIR__ . '/provider-cards.php'; ?>
<?php endif; ?>
