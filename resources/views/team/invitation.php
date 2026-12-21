<?php
/**
 * Team invitation link: /team/invitations/accept/{token}. Shown to guests and signed-in members.
 * $invitation['status'] is pending, expired, accepted, invalid or limited.
 */
$status = $invitation['status'];
$emailMatches ??= false;
?>
<section class="auth-wrap auth-wrap-login">
    <div class="auth-card">
        <div class="auth-heading">
            <p class="eyebrow">ONSLO AI · TEAM INVITATION</p>
            <h1><?= match ($status) {
                'pending' => 'Join ' . e($invitation['host_name']) . '’s team',
                'expired' => 'This invitation has expired',
                'accepted' => 'Invitation already accepted',
                'limited' => 'Please wait a moment',
                default => 'Invitation not found',
            } ?></h1>
        </div>

        <?php if (!empty($flashMessage)): ?>
            <div class="<?= $flashMessage['type'] === 'error' ? 'alert' : 'admin-alert success' ?>" role="status"><?= e($flashMessage['message']) ?></div>
        <?php endif; ?>

        <?php if ($status === 'pending'): ?>
            <p><strong><?= e($invitation['host_name']) ?></strong> invited <strong><?= e($invitation['masked_email']) ?></strong> to join their ONSLO AI workspace as a Team Member.</p>
            <p class="field-hint">This invitation works once and expires on <?= e(gmdate('F j, Y', (int) strtotime($invitation['expires_at'] . ' UTC'))) ?>.</p>

            <?php if ($user === null): ?>
                <p>To accept, <?= $accountExists ? 'sign in to your ONSLO AI account' : 'create your free ONSLO AI account' ?> with the invited email address.</p>
                <div class="form-stack">
                    <?php if ($accountExists): ?>
                        <a class="button button-full" href="/login">Sign in to accept <span aria-hidden="true">→</span></a>
                        <p class="auth-switch">New to ONSLO AI? <a href="/register">Create an account</a></p>
                    <?php else: ?>
                        <a class="button button-full" href="/register">Create account and accept <span aria-hidden="true">→</span></a>
                        <p class="auth-switch">Already have an account? <a href="/login">Sign in</a></p>
                    <?php endif; ?>
                </div>
            <?php elseif (!$emailMatches): ?>
                <div class="alert" role="alert">You are signed in as <?= e($user['email']) ?>, but this invitation was sent to <?= e($invitation['masked_email']) ?>. Sign out, then sign in or create an account with the invited email address.</div>
                <form method="post" action="/logout" class="form-stack">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <button class="button button-full button-secondary" type="submit">Sign out</button>
                </form>
                <p class="field-hint">After signing out, open the link from your email again.</p>
            <?php else: ?>
                <p>You’re signed in as <strong><?= e($user['email']) ?></strong>. Accepting gives you Team Member access to the drives, calendars and messages <?= e($invitation['host_name']) ?> shares with the team. Your own account and files stay yours.</p>
                <form method="post" action="/team/invitations/accept" class="form-stack">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="token" value="<?= e($token) ?>">
                    <button class="button button-full" type="submit">Accept Invitation <span aria-hidden="true">→</span></button>
                </form>
                <p class="auth-switch"><a href="/assistant">Not now</a></p>
            <?php endif; ?>
        <?php elseif ($status === 'expired'): ?>
            <p>Invitation links work for 7 days. Ask the Host Member who invited you to resend the invitation from Settings → Team Members, then use the link in the new email.</p>
        <?php elseif ($status === 'accepted'): ?>
            <p>Each invitation link can be used once, and this one has already been accepted.</p>
            <p><a class="button button-full" href="<?= $user === null ? '/login' : '/team' ?>"><?= $user === null ? 'Sign in' : 'Go to Team' ?></a></p>
        <?php elseif ($status === 'limited'): ?>
            <p>Too many invitation links were opened from this connection. Please wait a few minutes and try again.</p>
        <?php else: ?>
            <p>This invitation link is invalid. It may have been cancelled, or replaced by a newer invitation email. Check for a more recent email, or ask the Host Member to resend it.</p>
        <?php endif; ?>
    </div>
</section>
