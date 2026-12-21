<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountEmailService;
use App\Services\AuthenticationService;
use App\Services\RateLimiter;
use App\Services\SecurityEventService;
use App\Services\SessionService;
use App\Services\TwoFactorService;
use App\Services\RegistrationService;
use App\Services\StorageProvisioner;
use App\Services\UserIdGenerator;
use App\Support\Csrf;
use App\Support\Env;
use PDOException;
use RuntimeException;

final class AuthController
{
    public function showRegister(): void
    {
        $user = current_user();
        if ($user !== null) {
            redirect($this->postAuthPath());
        }

        render('auth/register', ['title' => 'Create your account', 'old' => ['email' => $this->pendingInvitationEmail() ?? '']]);
    }

    public function register(): void
    {
        if (!$this->validateCsrf()) {
            return;
        }

        $input = [
            'first_name' => trim((string) ($_POST['first_name'] ?? '')),
            'last_name' => trim((string) ($_POST['last_name'] ?? '')),
            'email' => strtolower(trim((string) ($_POST['email'] ?? ''))),
        ];
        $password = (string) ($_POST['password'] ?? '');
        $errors = [];

        if ($input['first_name'] === '' || mb_strlen($input['first_name']) > 100) {
            $errors['first_name'] = 'Enter a first name of 1–100 characters.';
        }
        if ($input['last_name'] === '' || mb_strlen($input['last_name']) > 100) {
            $errors['last_name'] = 'Enter a last name of 1–100 characters.';
        }
        if (!filter_var($input['email'], FILTER_VALIDATE_EMAIL) || strlen($input['email']) > 255) {
            $errors['email'] = 'Enter a valid email address.';
        }
        if ($input['email'] === strtolower((string) Env::get('GARWIN_ADMIN_EMAIL', 'support@onsloai.com'))) {
            $errors['email'] = 'This email is reserved for the Super Admin account.';
        }
        if (strlen($password) < 10 || strlen($password) > 1024) {
            $errors['password'] = 'Use a password between 10 and 1024 characters.';
        }
        if (!hash_equals($password, (string) ($_POST['password_confirmation'] ?? ''))) {
            $errors['password_confirmation'] = 'The passwords do not match.';
        }
        if (($_POST['terms'] ?? '') !== 'accepted') {
            $errors['terms'] = 'Accept the terms to create an account.';
        }

        if ($errors !== []) {
            render('auth/register', ['title' => 'Create your account', 'errors' => $errors, 'old' => $input], 422);

            return;
        }

        $pdo = app_db();
        $emails = new AccountEmailService($pdo);
        $verify = $emails->verificationRequired();
        if (!(new RateLimiter($pdo))->attempt(RateLimiter::key('register:ip', (string) ($_SERVER['REMOTE_ADDR'] ?? '')), 10, 3600)) {
            render('auth/register', ['title' => 'Create your account', 'errors' => ['email' => 'Too many sign-ups from this connection. Try again in an hour.'], 'old' => $input], 429);

            return;
        }
        $registration = new RegistrationService(
            $pdo,
            new UserIdGenerator($pdo),
            new StorageProvisioner(dirname(__DIR__, 3))
        );

        try {
            $user = $registration->register(
                $input['email'],
                $password,
                $input['first_name'],
                $input['last_name'],
                true
            );
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() === 'An account with this email already exists.') {
                if ($verify) {
                    // Same answer as a new sign-up, so this form can't reveal who has an account.
                    $emails->sendAlreadyRegistered($input['email']);
                    render('auth/check-email', ['title' => 'Check your email', 'email' => $input['email']]);

                    return;
                }
                render('auth/register', [
                    'title' => 'Create your account',
                    'errors' => ['email' => $exception->getMessage()],
                    'old' => $input,
                ], 422);

                return;
            }

            throw $exception;
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000' || (string) $exception->getCode() === '19') {
                if ($verify) {
                    $emails->sendAlreadyRegistered($input['email']);
                    render('auth/check-email', ['title' => 'Check your email', 'email' => $input['email']]);

                    return;
                }
                render('auth/register', [
                    'title' => 'Create your account',
                    'errors' => ['email' => 'An account with this email already exists.'],
                    'old' => $input,
                ], 422);

                return;
            }

            throw $exception;
        }

        // Registering from a team invitation link for the invited address: the link already proved the inbox,
        // so the account is verified and signed in straight away (the invitation itself still has to be accepted).
        if ($verify && $this->pendingInvitationEmail() === $input['email']) {
            try {
                $pdo->prepare('UPDATE users SET email_verified_at = :now WHERE id = :id')
                    ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $user['id']]);
                (new SecurityEventService($pdo))->log((int) $user['id'], 'email.verified', 'team invitation link');
            } catch (PDOException) {
            }
            $this->completeLogin($user);
        }

        if ($verify) {
            try {
                $pdo->prepare('UPDATE users SET email_verified_at = NULL WHERE id = :id')->execute(['id' => $user['id']]);
            } catch (PDOException) {
            }
            $emails->sendVerification((int) $user['id']);
            render('auth/check-email', ['title' => 'Check your email', 'email' => $input['email']]);

            return;
        }

        $this->completeLogin($user);
    }

    public function showLogin(): void
    {
        $user = current_user();
        if ($user !== null) {
            redirect($this->postAuthPath());
        }

        render('auth/login', ['title' => 'Sign in', 'flashMessage' => take_flash_message(), 'old' => ['email' => $this->pendingInvitationEmail() ?? '']]);
    }

    public function login(): void
    {
        if (!$this->validateCsrf()) {
            return;
        }

        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $errors = [];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            $errors['email'] = 'Enter a valid email address.';
        }
        if ($password === '' || strlen($password) > 1024) {
            $errors['password'] = 'Enter your password.';
        }

        if ($errors !== []) {
            render('auth/login', ['title' => 'Sign in', 'errors' => $errors, 'old' => ['email' => $email]], 422);

            return;
        }

        // Per-connection limit across all emails (the service also limits each email + connection pair).
        if (!(new RateLimiter(app_db()))->attempt(RateLimiter::key('login:ip', (string) ($_SERVER['REMOTE_ADDR'] ?? '')), 50, 900)) {
            render('auth/login', ['title' => 'Sign in', 'errors' => ['form' => 'Email or password is incorrect, or sign-in is temporarily limited.'], 'old' => ['email' => $email]], 429);

            return;
        }

        $authentication = new AuthenticationService(app_db());
        $user = $authentication->attempt(
            $email,
            $password,
            (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
        );

        if ($user === null) {
            (new SecurityEventService(app_db()))->log($this->userIdForEmail($email), 'login.failed');
            render('auth/login', [
                'title' => 'Sign in',
                'errors' => ['form' => $authentication->lastFailureWasSuspension
                    ? 'This account is suspended. Please contact support.'
                    : 'Email or password is incorrect, or sign-in is temporarily limited.'],
                'old' => ['email' => $email],
            ], 422);

            return;
        }

        if ((new TwoFactorService(app_db()))->isEnabled((int) $user['id'])) {
            session_regenerate_id(true);
            $_SESSION['_two_factor_pending'] = ['user_id' => (int) $user['id'], 'expires' => time() + 300, 'tries' => 0];
            redirect('/login/two-factor');
        }

        $this->completeLogin($user);
    }

    public function showTwoFactor(): void
    {
        if ($this->pendingTwoFactorUserId() === null) {
            redirect('/login');
        }
        render('auth/two-factor', ['title' => 'Two-factor sign-in']);
    }

    public function verifyTwoFactor(): void
    {
        if (!$this->validateCsrf()) {
            return;
        }
        $userId = $this->pendingTwoFactorUserId();
        if ($userId === null) {
            set_flash_message('error', 'Your sign-in timed out. Enter your email and password again.');
            redirect('/login');
        }
        $pdo = app_db();
        $result = (new TwoFactorService($pdo))->verify($userId, (string) ($_POST['code'] ?? ''));
        if ($result === null) {
            $_SESSION['_two_factor_pending']['tries']++;
            (new SecurityEventService($pdo))->log($userId, 'login.two_factor_failed');
            if ($_SESSION['_two_factor_pending']['tries'] >= 5) {
                unset($_SESSION['_two_factor_pending']);
                set_flash_message('error', 'Too many wrong codes. Enter your email and password again.');
                redirect('/login');
            }
            render('auth/two-factor', ['title' => 'Two-factor sign-in', 'error' => 'That code did not work. Try the newest code from your app, or a recovery code.'], 422);

            return;
        }
        unset($_SESSION['_two_factor_pending']);
        $statement = $pdo->prepare('SELECT id, user_id, email, first_name, last_name FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        $user = $statement->fetch(\PDO::FETCH_ASSOC);
        if ($user === false) {
            redirect('/login');
        }
        if ($result === 'recovery') {
            (new SecurityEventService($pdo))->log($userId, 'login.recovery_code_used');
            set_flash_message('success', 'Signed in with a recovery code. You have ' . (new TwoFactorService($pdo))->recoveryCodesLeft($userId) . ' left; make new ones in Account → Security.');
        }
        $this->completeLogin($user);
    }

    public function showForgotPassword(): void
    {
        render('auth/forgot-password', ['title' => 'Reset your password', 'sent' => false]);
    }

    public function sendPasswordReset(): void
    {
        if (!$this->validateCsrf()) {
            return;
        }
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $limiter = new RateLimiter(app_db());
        // The same answer appears whether or not the email has an account, and whether or not it was rate limited.
        if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && $limiter->attempt(RateLimiter::key('reset:ip', (string) ($_SERVER['REMOTE_ADDR'] ?? '')), 10, 3600)
            && $limiter->attempt(RateLimiter::key('reset:email', $email), 3, 3600)) {
            (new AccountEmailService(app_db()))->requestPasswordReset($email);
        }
        render('auth/forgot-password', ['title' => 'Reset your password', 'sent' => true]);
    }

    public function showResetPassword(): void
    {
        $token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
        if (!(new AccountEmailService(app_db()))->resetTokenIsValid($token)) {
            render('auth/forgot-password', ['title' => 'Reset your password', 'sent' => false, 'error' => 'That reset link has expired or was already used. Ask for a new one.'], 410);

            return;
        }
        render('auth/reset-password', ['title' => 'Choose a new password', 'token' => $token]);
    }

    public function resetPassword(): void
    {
        if (!$this->validateCsrf()) {
            return;
        }
        $token = (string) ($_POST['token'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        if (!hash_equals($password, (string) ($_POST['password_confirmation'] ?? ''))) {
            render('auth/reset-password', ['title' => 'Choose a new password', 'token' => $token, 'error' => 'The passwords do not match.'], 422);

            return;
        }
        try {
            $userId = (new AccountEmailService(app_db()))->resetPassword($token, $password);
        } catch (\InvalidArgumentException $exception) {
            render('auth/reset-password', ['title' => 'Choose a new password', 'token' => $token, 'error' => $exception->getMessage()], 422);

            return;
        }
        if ($userId === null) {
            render('auth/forgot-password', ['title' => 'Reset your password', 'sent' => false, 'error' => 'That reset link has expired or was already used. Ask for a new one.'], 410);

            return;
        }
        $_SESSION = [];
        session_regenerate_id(true);
        set_flash_message('success', 'Your password was changed and every device was signed out. Sign in with your new password.');
        redirect('/login');
    }

    /** Shown to signed-in members who still need to confirm their email address. */
    public function showVerifyEmail(): void
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }
        if ((new AccountEmailService(app_db()))->isVerified((int) $user['id'])) {
            redirect($this->postAuthPath());
        }
        render('auth/verify-email', ['title' => 'Confirm your email', 'email' => (string) $user['email'], 'flashMessage' => take_flash_message()]);
    }

    public function resendVerification(): void
    {
        $user = current_user();
        if ($user === null || !$this->validateCsrf()) {
            redirect('/login');
        }
        $pdo = app_db();
        if ((new RateLimiter($pdo))->attempt(RateLimiter::key('verify:user', (string) $user['id']), 3, 3600)) {
            $status = (new AccountEmailService($pdo))->sendVerification((int) $user['id']);
            set_flash_message($status === 'sent' ? 'success' : 'error', $status === 'sent'
                ? 'We sent a new link to ' . $user['email'] . '.'
                : 'The email could not be sent right now. Try again in a few minutes.');
        } else {
            set_flash_message('error', 'You asked for several links already. Check your inbox and spam folder, or try again in an hour.');
        }
        redirect('/verify-email');
    }

    public function confirmEmail(): void
    {
        $token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
        $userId = (new AccountEmailService(app_db()))->confirm($token);
        $current = current_user();
        if ($userId === null) {
            set_flash_message('error', 'That confirmation link has expired or was already used.' . ($current !== null ? ' Ask for a new one below.' : ' Sign in to get a new one.'));
            redirect($current !== null ? '/verify-email' : '/login');
        }
        set_flash_message('success', 'Your email address is confirmed.' . ($current === null ? ' Sign in to continue.' : ''));
        // The link confirms the address only; it never signs anyone in, so two-factor can't be skipped.
        redirect($current !== null && (int) $current['id'] === $userId ? $this->postAuthPath() : '/login');
    }

    /** @param array<string, mixed> $user */
    private function completeLogin(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        unset($_SESSION['_launch_checklist_dismissed'], $_SESSION['_csrf_token'], $_SESSION['_two_factor_pending']);
        $pdo = app_db();
        (new SessionService($pdo))->start((int) $user['id']);
        $_SESSION['_usage_check_on_sign_in'] = true; // the first page shows any 80%+ usage warning
        try {
            $savedTheme = (new \App\Services\AccountProfileService($pdo, dirname(__DIR__, 3)))->preferences((int) $user['id'])['theme'] ?? null;
            if (in_array($savedTheme, ['dark', 'light'], true)) {
                AccountController::setThemeCookie($savedTheme); // the theme chosen in Settings → Account follows them to new devices
            }
        } catch (\Throwable) {
        }
        (new SecurityEventService($pdo))->log((int) $user['id'], 'login.success', SecurityEventService::deviceLabel(SecurityEventService::userAgent()));
        redirect($this->postAuthPath());
    }

    private function pendingTwoFactorUserId(): ?int
    {
        $pending = $_SESSION['_two_factor_pending'] ?? null;
        if (!is_array($pending) || !is_int($pending['user_id'] ?? null) || ($pending['expires'] ?? 0) < time()) {
            unset($_SESSION['_two_factor_pending']);

            return null;
        }

        return $pending['user_id'];
    }

    private function userIdForEmail(string $email): ?int
    {
        $statement = app_db()->prepare('SELECT id FROM users WHERE email = :email');
        $statement->execute(['email' => $email]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** Marks a pop-up notice as read (the OK button on admin messages). */
    public function dismissNotification(): void
    {
        $user = current_user();
        if ($user === null || !$this->validateCsrf()) {
            return;
        }
        (new \App\Services\UserNotificationService(app_db()))->markRead((int) $user['id'], (int) ($_POST['id'] ?? 0));
        $back = (string) ($_POST['return'] ?? '/assistant');
        redirect(str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : '/assistant');
    }

    public function logout(): void
    {
        if (!$this->validateCsrf()) {
            return;
        }

        $loggedOut = current_user();
        (new SessionService(app_db()))->end();
        if ($loggedOut !== null) {
            (new SecurityEventService(app_db()))->log((int) $loggedOut['id'], 'logout');
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $parameters = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $parameters['path'],
                'domain' => $parameters['domain'],
                'secure' => $parameters['secure'],
                'httponly' => $parameters['httponly'],
                'samesite' => $parameters['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
        redirect('/');
    }

    private function validateCsrf(): bool
    {
        if (Csrf::isValid(isset($_POST['_token']) ? (string) $_POST['_token'] : null)) {
            return true;
        }

        http_response_code(419);
        render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);

        return false;
    }

    private function postAuthPath(): string
    {
        $invite = $_SESSION['pending_team_invite'] ?? null;
        if (is_string($invite) && preg_match(\App\Services\TeamInvitationService::TOKEN_PATTERN, $invite) === 1) {
            return \App\Services\TeamInvitationService::ACCEPT_PATH . $invite;
        }

        return is_string($_SESSION['pending_team_phone_invite'] ?? null)
            ? '/team/phone-invite'
            : '/assistant';
    }

    /** The invited address of the pending invitation link in this session, if it is still valid. */
    private function pendingInvitationEmail(): ?string
    {
        $invite = $_SESSION['pending_team_invite'] ?? null;
        if (!is_string($invite)) {
            return null;
        }
        $found = (new \App\Services\TeamInvitationService(app_db()))->lookup($invite);

        return $found['status'] === 'pending' ? strtolower((string) $found['email']) : null;
    }
}
