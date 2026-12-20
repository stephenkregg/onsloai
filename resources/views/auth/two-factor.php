<section class="auth-wrap auth-wrap-login">
    <div class="auth-card">
        <div class="auth-heading">
            <h1>Two-factor sign-in</h1>
        </div>
        <?php if (!empty($error)): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
        <p>Enter the 6-digit code from your authenticator app.</p>
        <form method="post" action="/login/two-factor" class="form-stack">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <label>Code
                <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" required maxlength="14" autofocus>
            </label>
            <button class="button button-full" type="submit">Sign in <span aria-hidden="true">→</span></button>
        </form>
        <p class="field-hint">Lost your phone? Enter one of your recovery codes instead.</p>
        <p class="auth-switch"><a href="/login">Start over</a></p>
    </div>
</section>
