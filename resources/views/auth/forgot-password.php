<section class="auth-wrap auth-wrap-login">
    <div class="auth-card">
        <div class="auth-heading">
            <h1>Reset your password</h1>
        </div>
        <?php if (!empty($error)): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
        <?php if ($sent): ?>
            <p>If an account uses that email, a reset link is on its way. It works once, for one hour.</p>
            <p class="field-hint">Nothing arrived? Check your spam folder, or wait a few minutes and try again.</p>
            <p class="auth-switch"><a href="/login">Back to sign in</a></p>
        <?php else: ?>
            <p>Enter your account's email and we'll send you a link to choose a new password.</p>
            <form method="post" action="/forgot-password" class="form-stack">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <label>Email address
                    <input type="email" name="email" autocomplete="email" required maxlength="255">
                </label>
                <button class="button button-full" type="submit">Send reset link</button>
            </form>
            <p class="auth-switch"><a href="/login">Back to sign in</a></p>
        <?php endif; ?>
    </div>
</section>
