<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountProfileService;
use App\Services\AddonPackService;
use App\Services\RateLimiter;
use App\Services\SecurityEventService;
use App\Services\StripeBillingService;
use App\Services\IntegrationConfigService;
use App\Services\ApiSecretCipher;
use App\Services\MembershipPlanService;
use App\Services\TeamService;
use App\Services\UsageLimitService;
use App\Support\Csrf;
use InvalidArgumentException;
use RuntimeException;

/**
 * Settings → Account: personal information, profile picture, email, theme, notifications, membership and
 * team invitations. Password, two-factor sign-in and sessions live on Settings → Security.
 * Every action changes only the signed-in member's own account.
 */
final class AccountController
{
    public function index(): void
    {
        $user = $this->requireUser();
        $pdo = app_db();
        $profiles = $this->profiles();
        $membership = (new StripeBillingService($pdo, new IntegrationConfigService($pdo, new ApiSecretCipher())))->membership((int) $user['id']);
        $plans = new MembershipPlanService($pdo);
        try {
            $plan = $plans->get($membership['plan_key']);
        } catch (RuntimeException) {
            $plan = $plans->get('free');
        }
        $account = $pdo->prepare('SELECT created_at FROM users WHERE id = :id');
        $account->execute(['id' => $user['id']]);
        $addons = new AddonPackService($pdo);

        render('account/index', [
            'title' => 'Account',
            'user' => $user,
            'memberSince' => (string) $account->fetchColumn(),
            'hasAvatar' => user_avatar_version((int) $user['id']) !== null,
            'picturesSupported' => AccountProfileService::picturesSupported(),
            'preferences' => $profiles->preferences((int) $user['id']),
            'membership' => $membership,
            'plan' => $plan,
            'usage' => (new UsageLimitService($pdo))->status((int) $user['id']),
            'extraSeats' => $addons->activeQuantity((int) $user['id'], AddonPackService::SEATS),
            'extraTokens' => $addons->activeQuantity((int) $user['id'], AddonPackService::AI_CREDITS),
            'invitations' => (new TeamService($pdo))->summaryForUser((int) $user['id'])['incomingInvitations'],
            'team' => (new TeamService($pdo))->membership((int) $user['id']),
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function saveProfile(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        try {
            $this->profiles()->updateName((int) $user['id'], (string) ($_POST['first_name'] ?? ''), (string) ($_POST['last_name'] ?? ''));
            (new SecurityEventService(app_db()))->log((int) $user['id'], 'profile.updated', 'name');
            set_flash_message('success', 'Your name was saved.');
        } catch (InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/account#personal');
    }

    public function uploadAvatar(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        try {
            $file = $_FILES['avatar'] ?? null;
            if (!is_array($file)) {
                throw new InvalidArgumentException('Choose a picture under 5 MB.');
            }
            $this->profiles()->saveAvatar((int) $user['id'], $file);
            (new SecurityEventService(app_db()))->log((int) $user['id'], 'profile.updated', 'picture');
            set_flash_message('success', 'Profile picture updated.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/account#picture');
    }

    public function removeAvatar(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $this->profiles()->removeAvatar((int) $user['id']);
        set_flash_message('success', 'Profile picture removed.');
        redirect('/account#picture');
    }

    /** Serves a profile picture to the owner, their team and admins only. */
    public function avatar(): void
    {
        $viewer = current_user();
        $publicId = is_string($_GET['u'] ?? null) ? $_GET['u'] : '';
        $statement = app_db()->prepare('SELECT id FROM users WHERE user_id = :public_id');
        $statement->execute(['public_id' => $publicId]);
        $ownerId = $statement->fetchColumn();
        $profiles = $this->profiles();
        if ($viewer === null || $ownerId === false || !$profiles->canViewAvatar($viewer, (int) $ownerId) || !is_file($profiles->avatarPath((int) $ownerId))) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . (string) filesize($profiles->avatarPath((int) $ownerId)));
        readfile($profiles->avatarPath((int) $ownerId));
        exit;
    }

    public function changeEmail(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $newEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
        try {
            if (!(new RateLimiter(app_db()))->attempt(RateLimiter::key('email-change:user', (string) $user['id']), 5, 3600)) {
                throw new InvalidArgumentException('Too many email change requests. Try again in an hour.');
            }
            $this->profiles()->requestEmailChange((int) $user['id'], $newEmail, (string) ($_POST['current_password'] ?? ''));
            set_flash_message('success', 'We sent a confirmation link to ' . $newEmail . '. Your email changes once you open it. Until then, keep signing in with your current email.');
        } catch (InvalidArgumentException | RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/account#email');
    }

    public function confirmEmail(): void
    {
        $token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
        $userId = $this->profiles()->confirmEmailChange($token);
        $current = current_user();
        if ($userId === null) {
            set_flash_message('error', 'That link has expired, was already used, or the address is no longer available.');
            redirect($current !== null ? '/account#email' : '/login');
        }
        set_flash_message('success', 'Your email address was changed.' . ($current === null ? ' Sign in with your new email.' : ''));
        redirect($current !== null && (int) $current['id'] === $userId ? '/account#email' : '/login');
    }

    public function savePreferences(): void
    {
        $user = $this->requireUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $theme = ($_POST['theme'] ?? '') === 'light' ? 'light' : 'dark';
        $this->profiles()->savePreferences((int) $user['id'], [
            'theme' => $theme,
            'notify_usage_email' => ($_POST['notify_usage_email'] ?? '') === '1',
            'notify_team_email' => ($_POST['notify_team_email'] ?? '') === '1',
        ]);
        self::setThemeCookie($theme);
        set_flash_message('success', 'Preferences saved.');
        redirect('/account#preferences');
    }

    /** The same cookie the top-right toggle uses. */
    public static function setThemeCookie(string $theme): void
    {
        setcookie('onslo_theme', $theme === 'light' ? 'light' : 'dark', [
            'expires' => time() + 31536000,
            'path' => '/',
            'secure' => ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off',
            'samesite' => 'Lax',
        ]);
    }

    private function profiles(): AccountProfileService
    {
        return new AccountProfileService(app_db(), dirname(__DIR__, 3));
    }

    /** @return array<string, mixed> */
    private function requireUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }
        if (isset($_SESSION['remote_view']) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            set_flash_message('error', 'Account changes are not available while viewing as a member.');
            redirect('/account');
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
