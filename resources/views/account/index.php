<?php
$money = static fn (int $cents): string => '$' . number_format($cents / 100, 2);
$fullName = trim($user['first_name'] . ' ' . $user['last_name']);
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">SETTINGS</p>
        <h1>Account</h1>
        <p class="page-subtitle">Your details, picture, email, theme, notifications and membership. Password, two-factor sign-in and devices are on <a href="/account/security">Security</a>.</p>
    </div>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<section class="admin-panel plan-panel account-summary">
    <?= user_avatar((int) $user['id'], $fullName, 'lg') ?>
    <div>
        <h2><?= e($fullName) ?></h2>
        <p><?= e($user['email']) ?></p>
        <p class="field-hint">ONSLO AI ID <code><?= e($user['user_id']) ?></code> · member since <?= e(date('F j, Y', (int) strtotime($memberSince . ' UTC'))) ?></p>
    </div>
</section>

<section class="admin-panel plan-panel" id="personal">
    <p class="eyebrow">PERSONAL INFORMATION</p>
    <h2>Your name</h2>
    <form method="post" action="/account/profile" class="security-form account-name-form">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <label><span>First name</span><input type="text" name="first_name" maxlength="100" required autocomplete="given-name" value="<?= e($user['first_name']) ?>"></label>
        <label><span>Last name</span><input type="text" name="last_name" maxlength="100" required autocomplete="family-name" value="<?= e($user['last_name']) ?>"></label>
        <button class="button" type="submit">Save name</button>
    </form>
</section>

<section class="admin-panel plan-panel" id="picture">
    <p class="eyebrow">PROFILE PICTURE</p>
    <h2>Your picture</h2>
    <p class="field-hint">Shown to you, your team and ONSLO support. JPG, PNG, WebP or GIF under 5 MB; it's cropped to a square.</p>
    <?php if (!$picturesSupported): ?>
        <p class="field-hint">Profile pictures aren't available on this server yet.</p>
    <?php else: ?>
        <div class="account-picture-row">
            <?= user_avatar((int) $user['id'], $fullName, 'lg') ?>
            <form method="post" action="/account/avatar" enctype="multipart/form-data" class="settings-actions">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif" required>
                <button class="button" type="submit">Upload picture</button>
            </form>
            <?php if ($hasAvatar): ?>
                <form method="post" action="/account/avatar/remove">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <button class="button button-secondary" type="submit">Remove</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<section class="admin-panel plan-panel" id="email">
    <p class="eyebrow">EMAIL</p>
    <h2>Change your email</h2>
    <p class="field-hint">We'll send a link to the new address. Your email only changes once you open it, and we'll tell your current address too.</p>
    <form method="post" action="/account/email" class="security-form">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <label><span>New email</span><input type="email" name="email" maxlength="255" required autocomplete="email"></label>
        <label><span>Current password</span><input type="password" name="current_password" required autocomplete="current-password"></label>
        <button class="button" type="submit">Send confirmation link</button>
    </form>
</section>

<section class="admin-panel plan-panel" id="preferences">
    <p class="eyebrow">THEME &amp; NOTIFICATIONS</p>
    <h2>Preferences</h2>
    <form method="post" action="/account/preferences" class="security-form">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <fieldset class="account-fieldset">
            <legend>Theme</legend>
            <label class="confirm-label"><input type="radio" name="theme" value="dark" <?= $preferences['theme'] !== 'light' ? 'checked' : '' ?>> Dark</label>
            <label class="confirm-label"><input type="radio" name="theme" value="light" <?= $preferences['theme'] === 'light' ? 'checked' : '' ?>> Light</label>
        </fieldset>
        <fieldset class="account-fieldset">
            <legend>Email me when…</legend>
            <label class="confirm-label"><input type="checkbox" name="notify_usage_email" value="1" <?= $preferences['notify_usage_email'] ? 'checked' : '' ?>> my storage or Assistant tokens reach 90% or run out</label>
            <label class="confirm-label"><input type="checkbox" name="notify_team_email" value="1" <?= $preferences['notify_team_email'] ? 'checked' : '' ?>> my team role changes, my access is paused or resumed, or I'm removed from a team</label>
            <label class="confirm-label"><input type="checkbox" checked disabled> security alerts (password, email and two-factor changes), always on</label>
        </fieldset>
        <button class="button" type="submit">Save preferences</button>
    </form>
</section>

<section class="admin-panel plan-panel" id="membership">
    <p class="eyebrow">MEMBERSHIP</p>
    <h2><?= e($plan['display_name']) ?><?= !empty($plan['best_value']) ? ' <span class="best-value-badge">Best Value</span>' : '' ?></h2>
    <dl class="settings-list">
        <dt>Status</dt><dd><?= e(ucfirst(str_replace('_', ' ', (string) $membership['status']))) ?><?= $membership['current_period_end'] !== null ? ' · renews/ends ' . e(substr((string) $membership['current_period_end'], 0, 10)) : '' ?></dd>
        <dt>Price</dt><dd><?= App\Services\MembershipPlanService::isPaid($plan) ? e($money($plan['price_cents'])) . ' / month' : 'Free' ?></dd>
        <dt>Storage</dt><dd><?= e((string) $usage['storage']) ?>% used</dd>
        <dt>Assistant tokens</dt><dd><?= e((string) $usage['tokens']) ?>% used this month<?= $extraTokens > 0 ? ' · includes ' . e(number_format($extraTokens)) . ' from AI Credit Packs' : '' ?></dd>
        <dt>Team seats</dt><dd><?= e((string) $plan['team_seats']) ?> with your plan<?= $extraSeats > 0 ? ' + ' . e((string) $extraSeats) . ' from Seat Packs' : '' ?></dd>
        <?php if ($team !== null && $team['role_key'] === 'member'): ?>
            <dt>Team</dt><dd><?= e(App\Auth\Policies\TeamPolicy::ROLES[$team['member_role']] ?? 'Member') ?><?= $team['status'] === 'suspended' ? ' · access paused' : '' ?></dd>
        <?php endif; ?>
    </dl>
    <div class="settings-actions">
        <a class="button" href="/upgrade">Upgrade</a>
        <a class="button button-secondary" href="/billing">Billing</a>
    </div>
</section>

<section class="admin-panel plan-panel" id="invitations">
    <p class="eyebrow">TEAM INVITATIONS</p>
    <h2>Invitations for you</h2>
    <?php if ($invitations === []): ?>
        <p class="field-hint">No invitations right now. When a Host invites <?= e($user['email']) ?>, it shows up here and on Team.</p>
    <?php else: ?>
        <div class="team-member-list">
            <?php foreach ($invitations as $invitation): ?>
                <?php $hostName = trim($invitation['host_first_name'] . ' ' . $invitation['host_last_name']); ?>
                <div class="team-member-row">
                    <?= user_avatar((int) $invitation['host_id'], $hostName) ?>
                    <div class="team-member-details">
                        <strong><?= e($hostName) ?></strong>
                        <span>invited you to their team · <?= e(substr((string) $invitation['created_at'], 0, 10)) ?></span>
                    </div>
                    <form method="post" action="/team/accept">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="invitation_id" value="<?= e((string) $invitation['id']) ?>">
                        <button class="button button-small" type="submit">Accept</button>
                    </form>
                    <form method="post" action="/team/invitations/decline">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="invitation_id" value="<?= e((string) $invitation['id']) ?>">
                        <button class="button button-small button-secondary" type="submit">Decline</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
