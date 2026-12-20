<?php
$labels = App\Services\SecurityEventService::LABELS;
$when = static fn (string $time): string => date('M j, Y g:i A', (int) strtotime($time . ' UTC'));
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">ACCOUNT</p>
        <h1>Security</h1>
        <p class="page-subtitle">Your password, two-factor sign-in, and the devices signed in to your account.</p>
    </div>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<section class="admin-panel plan-panel" id="password">
    <p class="eyebrow">PASSWORD</p>
    <h2>Change your password</h2>
    <p>Changing it signs out your other devices.</p>
    <form method="post" action="/account/security/password" class="security-form">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <label><span>Current password</span><input type="password" name="current_password" autocomplete="current-password" required maxlength="1024"></label>
        <label><span>New password</span><input type="password" name="password" autocomplete="new-password" required minlength="10" maxlength="1024"></label>
        <label><span>Confirm new password</span><input type="password" name="password_confirmation" autocomplete="new-password" required minlength="10" maxlength="1024"></label>
        <button class="button" type="submit">Change password</button>
    </form>
</section>

<section class="admin-panel plan-panel" id="two-factor">
    <p class="eyebrow">TWO-FACTOR SIGN-IN</p>
    <?php if ($recoveryCodes !== null): ?>
        <h2>Save your recovery codes</h2>
        <p>Each code works once if you lose your phone. Store them somewhere safe; they won't be shown again.</p>
        <ul class="recovery-codes">
            <?php foreach ($recoveryCodes as $code): ?><li><code><?= e(substr($code, 0, 5) . '-' . substr($code, 5)) ?></code></li><?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($twoFactorEnabled): ?>
        <h2><span class="health-dot health-dark-green"></span> On</h2>
        <p>You'll enter a code from your authenticator app each time you sign in. <?= e((string) $recoveryLeft) ?> recovery code<?= $recoveryLeft === 1 ? '' : 's' ?> left.</p>
        <div class="security-columns">
            <form method="post" action="/account/security/two-factor/recovery" class="security-form">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <label><span>Current password</span><input type="password" name="current_password" autocomplete="current-password" required></label>
                <button class="button button-secondary" type="submit">Make new recovery codes</button>
            </form>
            <form method="post" action="/account/security/two-factor/disable" class="security-form">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <label><span>Current password</span><input type="password" name="current_password" autocomplete="current-password" required></label>
                <button class="button button-danger" type="submit">Turn off two-factor sign-in</button>
            </form>
        </div>
    <?php elseif ($setupSecret !== null): ?>
        <h2>Set up your authenticator app</h2>
        <ol class="security-steps">
            <li>Open an authenticator app (Google Authenticator, Microsoft Authenticator, 1Password…).</li>
            <li>Scan this code, or <a href="<?= e((string) $setupUri) ?>">tap here on your phone</a>, or type the key.</li>
        </ol>
        <div class="two-factor-setup">
            <div class="two-factor-qr" data-qr="<?= e((string) $setupUri) ?>" aria-label="QR code for your authenticator app"></div>
            <div>
                <p class="detail-label">Setup key</p>
                <p><code class="setup-key"><?= e(trim(chunk_split($setupSecret, 4, ' '))) ?></code></p>
                <form method="post" action="/account/security/two-factor/enable" class="security-form">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <label><span>Enter the 6-digit code your app shows</span><input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required></label>
                    <button class="button" type="submit">Turn on</button>
                </form>
                <form method="post" action="/account/security/two-factor/cancel">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <button class="text-link link-button" type="submit">Cancel</button>
                </form>
            </div>
        </div>
    <?php else: ?>
        <h2>Off</h2>
        <p>Add a second step to sign-in: a code from an app on your phone. Even someone who knows your password can't get in without it.</p>
        <form method="post" action="/account/security/two-factor/start">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button" type="submit">Set up two-factor sign-in</button>
        </form>
    <?php endif; ?>
</section>

<section class="admin-panel plan-panel" id="sessions">
    <p class="eyebrow">WHERE YOU'RE SIGNED IN</p>
    <h2>Active sessions</h2>
    <div class="team-member-list">
        <?php foreach ($sessions as $session): ?>
            <div class="team-member-row">
                <div class="team-member-details">
                    <strong><?= e($session['device']) ?><?= $session['current'] ? ' · this device' : '' ?></strong>
                    <span>Signed in <?= e($when($session['created_at'])) ?> · last active <?= e($when($session['last_seen_at'])) ?></span>
                </div>
                <?php if (!$session['current']): ?>
                    <form method="post" action="/account/security/sessions/revoke">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="session_id" value="<?= e((string) $session['id']) ?>">
                        <button class="button button-secondary button-small" type="submit">Sign out</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if (count($sessions) > 1): ?>
        <form method="post" action="/account/security/sessions/revoke-others">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button button-secondary" type="submit">Sign out all other devices</button>
        </form>
    <?php endif; ?>
</section>

<section class="admin-panel plan-panel">
    <p class="eyebrow">RECENT ACTIVITY</p>
    <h2>Security events</h2>
    <?php if ($events === []): ?>
        <p class="field-hint">Nothing yet.</p>
    <?php else: ?>
        <div class="team-member-list">
            <?php foreach ($events as $event): ?>
                <div class="team-member-row">
                    <div class="team-member-details">
                        <strong><?= e($labels[$event['event_type']] ?? $event['event_type']) ?></strong>
                        <span><?= e($when((string) $event['created_at'])) ?> · <?= e(App\Services\SecurityEventService::deviceLabel((string) $event['user_agent'])) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <p class="field-hint">See something you don't recognize? Change your password and sign out all other devices.</p>
</section>
