<section class="auth-wrap auth-wrap-login">
    <div class="auth-card">
        <div class="auth-heading">
            <h1>Choose a new password</h1>
        </div>
        <?php if (!empty($error)): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
        <form method="post" action="/reset-password" class="form-stack">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <label>New password
                <input type="password" name="password" autocomplete="new-password" required minlength="10" maxlength="1024">
            </label>
            <label>Confirm new password
                <input type="password" name="password_confirmation" autocomplete="new-password" required minlength="10" maxlength="1024">
            </label>
            <button class="button button-full" type="submit">Save new password</button>
        </form>
        <p class="field-hint">Saving signs you out on every device.</p>
    </div>
</section>
