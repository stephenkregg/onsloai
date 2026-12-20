<section class="auth-wrap auth-wrap-login">
    <div class="auth-card">
        <div class="auth-heading">
            <h1>Confirm your email</h1>
        </div>
        <?php if (!empty($flashMessage)): ?><div class="<?= $flashMessage['type'] === 'error' ? 'alert' : 'admin-alert success' ?>" role="status"><?= e($flashMessage['message']) ?></div><?php endif; ?>
        <p>Before you use your workspace, open the link we sent to <strong><?= e($email) ?></strong>.</p>
        <form method="post" action="/verify-email/resend" class="form-stack">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button button-full" type="submit">Send a new link</button>
        </form>
        <form method="post" action="/logout">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <p class="auth-switch">Wrong account? <button class="text-link link-button" type="submit">Sign out</button></p>
        </form>
    </div>
</section>
