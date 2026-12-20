<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountEmailService;
use App\Services\MailService;
use App\Services\RateLimiter;
use App\Services\SecurityEventService;
use App\Services\SessionService;
use App\Services\TwoFactorService;
use App\Support\Csrf;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Account → Security: password, two-factor sign-in, active sessions and recent security activity.
 * Every action works only on the signed-in member's own account; ids from the browser are always
 * checked against that account. Changes that weaken security ask for the current password again.
 */
final class AccountSecurityController
{
    public function index(): void
    {
        $user = $this->requireUser();
        $pdo = app_db();
        $twoFactor = new TwoFactorService($pdo);
        $pending = $_SESSION['_two_factor_setup'] ?? null;
        $setupSecret = is_array($pending) && ($pending['expires'] ?? 0) > time() ? (string) $pending['secret'] : null;
        $recoveryCodes = $_SESSION['_two_factor_codes'] ?? null;
        unset($_SESSION['_two_factor_codes']);

        render('account/security', [
            'title' => 'Security',
            'user' => $user,
            'twoFactorEnabled' => $twoFactor->isEnabled((int) $user['id']),
            'recoveryLeft' => $twoFactor->isEnabled((int) $user['id']) ? $twoFactor->recoveryCodesLeft((int) $user['id']) : 0,
            'setupSecret' => $setupSecret,
            'setupUri' => $setupSecret !== null ? TwoFactorService::provisioningUri($setupSecret, (string) $user['email']) : null,
            'recoveryCodes' => is_array($recoveryCodes) ? $recoveryCodes : null,
            'sessions' => (new SessionService($pdo))->activeForUser((int) $user['id']),
            'events' => (new SecurityEventService($pdo))->recentForUser((int) $user['id']),
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function changePassword(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $pdo = app_db();
        try {
            $this->requirePassword((int) $user['id'], (string) ($_POST['current_password'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            if (!hash_equals($password, (string) ($_POST['password_confirmation'] ?? ''))) {
                throw new InvalidArgumentException('The new passwords do not match.');
            }
            (new AccountEmailService($pdo))->setPassword((int) $user['id'], $password);
            $signedOut = (new SessionService($pdo))->revokeAll((int) $user['id']);
            (new SecurityEventService($pdo))->log((int) $user['id'], 'password.changed');
            (new MailService($pdo))->send(
                (string) $user['email'],
                'Your ONSLO AI password was changed',
                "Hi {$user['first_name']},\n\nYour password was just changed" . ($signedOut > 0 ? " and {$signedOut} other device(s) were signed out" : '') . ".\n"
                . "If this wasn't you, reset it now: " . AccountEmailService::url('/forgot-password') . "\n\n— ONSLO AI"
            );
            set_flash_message('success', 'Password changed.' . ($signedOut > 0 ? " {$signedOut} other device(s) were signed out." : ''));
        } catch (InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/account/security');
    }

    public function startTwoFactor(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $_SESSION['_two_factor_setup'] = ['secret' => TwoFactorService::newSecret(), 'expires' => time() + 900];
        redirect('/account/security#two-factor');
    }

    public function enableTwoFactor(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $pending = $_SESSION['_two_factor_setup'] ?? null;
        try {
            if (!is_array($pending) || ($pending['expires'] ?? 0) < time()) {
                throw new InvalidArgumentException('The setup timed out. Select "Set up two-factor sign-in" again.');
            }
            $codes = (new TwoFactorService(app_db()))->enable((int) $user['id'], (string) $pending['secret'], trim((string) ($_POST['code'] ?? '')));
            unset($_SESSION['_two_factor_setup']);
            $_SESSION['_two_factor_codes'] = $codes;
            (new SecurityEventService(app_db()))->log((int) $user['id'], 'two_factor.enabled');
            set_flash_message('success', 'Two-factor sign-in is on. Save your recovery codes now; they are shown only once.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/account/security#two-factor');
    }

    public function cancelTwoFactorSetup(): void
    {
        $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        unset($_SESSION['_two_factor_setup']);
        redirect('/account/security#two-factor');
    }

    public function disableTwoFactor(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        try {
            $this->requirePassword((int) $user['id'], (string) ($_POST['current_password'] ?? ''));
            (new TwoFactorService(app_db()))->disable((int) $user['id']);
            (new SecurityEventService(app_db()))->log((int) $user['id'], 'two_factor.disabled');
            (new MailService(app_db()))->send(
                (string) $user['email'],
                'Two-factor sign-in was turned off',
                "Hi {$user['first_name']},\n\nTwo-factor sign-in was just turned off for your ONSLO AI account.\n"
                . "If this wasn't you, reset your password now: " . AccountEmailService::url('/forgot-password') . "\n\n— ONSLO AI"
            );
            set_flash_message('success', 'Two-factor sign-in is off.');
        } catch (InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/account/security#two-factor');
    }

    public function regenerateRecoveryCodes(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        try {
            $this->requirePassword((int) $user['id'], (string) ($_POST['current_password'] ?? ''));
            $_SESSION['_two_factor_codes'] = (new TwoFactorService(app_db()))->regenerateRecoveryCodes((int) $user['id']);
            (new SecurityEventService(app_db()))->log((int) $user['id'], 'two_factor.recovery_regenerated');
            set_flash_message('success', 'New recovery codes made. The old ones no longer work.');
        } catch (InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/account/security#two-factor');
    }

    public function revokeSession(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $id = filter_var($_POST['session_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id !== false && $id > 0 && (new SessionService(app_db()))->revoke((int) $user['id'], (int) $id)) {
            (new SecurityEventService(app_db()))->log((int) $user['id'], 'session.revoked');
            set_flash_message('success', 'That device was signed out.');
        } else {
            set_flash_message('error', 'That session was not found.');
        }
        redirect('/account/security#sessions');
    }

    public function revokeOtherSessions(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $count = (new SessionService(app_db()))->revokeAll((int) $user['id']);
        (new SecurityEventService(app_db()))->log((int) $user['id'], 'session.revoked_others', (string) $count);
        set_flash_message('success', $count > 0 ? "{$count} other device(s) were signed out." : 'No other devices were signed in.');
        redirect('/account/security#sessions');
    }

    /** Re-checks the password for sensitive changes, with its own rate limit. */
    private function requirePassword(int $userId, string $password): void
    {
        $pdo = app_db();
        $limiter = new RateLimiter($pdo);
        $bucket = RateLimiter::key('reauth:user', (string) $userId);
        if (!$limiter->attempt($bucket, 10, 900)) {
            throw new InvalidArgumentException('Too many tries. Wait 15 minutes and try again.');
        }
        $statement = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        $hash = $statement->fetchColumn();
        if (!is_string($hash) || !password_verify($password, $hash)) {
            throw new InvalidArgumentException('Your current password is not correct.');
        }
        $limiter->clear($bucket);
    }

    /** @return array<string, mixed> */
    private function requireUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }
        if (isset($_SESSION['remote_view'])) {
            set_flash_message('error', 'Security settings are not available while viewing as a member.');
            redirect('/assistant');
        }

        return $user;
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
}
