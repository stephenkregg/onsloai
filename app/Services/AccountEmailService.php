<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use PDO;

/**
 * Email verification for new members and password reset links.
 *
 * Every public answer is the same whether or not an account exists, so these pages can't be used
 * to find out who has an ONSLO account. Verification is only required while email (Resend) is set up,
 * so members can never be locked out by a missing email provider.
 */
final class AccountEmailService
{
    public const VERIFY_TTL = 86400 * 2;
    public const RESET_TTL = 3600;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function verificationRequired(): bool
    {
        try {
            $credentials = (new IntegrationConfigService($this->pdo, new ApiSecretCipher()))->credentials('resend');
        } catch (\Throwable) {
            return false;
        }

        return ($credentials['api_key'] ?? '') !== '' && ($credentials['from_email'] ?? '') !== '' && self::canSendLinks();
    }

    public function isVerified(int $userId): bool
    {
        try {
            $statement = $this->pdo->prepare('SELECT email_verified_at FROM users WHERE id = :id');
            $statement->execute(['id' => $userId]);

            return is_string($statement->fetchColumn());
        } catch (\PDOException) {
            return true;
        }
    }

    public function sendVerification(int $userId): string
    {
        $user = $this->user($userId);
        if ($user === null || !self::canSendLinks()) {
            return 'not sent';
        }
        $token = (new AccountTokenService($this->pdo))->issue($userId, AccountTokenService::VERIFY_EMAIL, self::VERIFY_TTL, $user['email']);
        $link = self::url('/verify-email/confirm?token=' . $token);

        return (new MailService($this->pdo))->send(
            $user['email'],
            'Confirm your email for ONSLO AI',
            "Hi {$user['first_name']},\n\nConfirm your email address to finish setting up your ONSLO AI account:\n{$link}\n\n"
            . "This link works for 48 hours. If you didn't create an account, you can ignore this email.\n\n— ONSLO AI"
        );
    }

    /** Someone tried to register with an email that already has an account: tell the owner instead of the visitor. */
    public function sendAlreadyRegistered(string $email): void
    {
        $user = $this->userByEmail($email);
        if ($user === null) {
            return;
        }
        (new MailService($this->pdo))->send(
            $user['email'],
            'Someone tried to sign up with your email',
            "Hi {$user['first_name']},\n\nSomeone tried to create a new ONSLO AI account with this email address, but you already have one.\n\n"
            . 'Sign in: ' . self::url('/login') . "\nForgot your password? " . self::url('/forgot-password') . "\n\n"
            . "If this wasn't you, no action is needed.\n\n— ONSLO AI"
        );
    }

    /** Marks the email verified. Returns the user id, or null for an unknown/expired/used link. */
    public function confirm(string $token): ?int
    {
        $row = (new AccountTokenService($this->pdo))->consume(AccountTokenService::VERIFY_EMAIL, $token);
        if ($row === null) {
            return null;
        }
        $user = $this->user($row['user_id']);
        // The link only verifies the address it was sent to.
        if ($user === null || ($row['email'] !== null && strtolower($row['email']) !== strtolower($user['email']))) {
            return null;
        }
        $this->pdo->prepare('UPDATE users SET email_verified_at = :now WHERE id = :id AND email_verified_at IS NULL')
            ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $row['user_id']]);
        (new SecurityEventService($this->pdo))->log($row['user_id'], 'email.verified');

        return $row['user_id'];
    }

    /** Always succeeds from the visitor's point of view. Only sends a link when the account exists. */
    public function requestPasswordReset(string $email): void
    {
        $user = $this->userByEmail($email);
        if ($user === null || !self::canSendLinks()) {
            return;
        }
        $token = (new AccountTokenService($this->pdo))->issue($user['id'], AccountTokenService::RESET_PASSWORD, self::RESET_TTL);
        (new SecurityEventService($this->pdo))->log($user['id'], 'password.reset_requested');
        (new MailService($this->pdo))->send(
            $user['email'],
            'Reset your ONSLO AI password',
            "Hi {$user['first_name']},\n\nUse this link to choose a new password:\n" . self::url('/reset-password?token=' . $token) . "\n\n"
            . "The link works once, for one hour. If you didn't ask for this, ignore this email; your password stays the same.\n\n— ONSLO AI"
        );
    }

    public function resetTokenIsValid(string $token): bool
    {
        return (new AccountTokenService($this->pdo))->peek(AccountTokenService::RESET_PASSWORD, $token) !== null;
    }

    /** Sets the new password, signs out every session and returns the user id (null for a bad link). */
    public function resetPassword(string $token, string $password): ?int
    {
        self::assertPassword($password);
        $row = (new AccountTokenService($this->pdo))->consume(AccountTokenService::RESET_PASSWORD, $token);
        if ($row === null) {
            return null;
        }
        $this->setPassword($row['user_id'], $password);
        // Following the link proves the member controls the inbox, so the address counts as verified.
        try {
            $this->pdo->prepare('UPDATE users SET email_verified_at = COALESCE(email_verified_at, :now) WHERE id = :id')
                ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $row['user_id']]);
        } catch (\PDOException) {
        }
        (new SessionService($this->pdo))->revokeAll($row['user_id'], false);
        (new SecurityEventService($this->pdo))->log($row['user_id'], 'password.reset');
        $user = $this->user($row['user_id']);
        if ($user !== null && self::canSendLinks()) {
            (new MailService($this->pdo))->send(
                $user['email'],
                'Your ONSLO AI password was changed',
                "Hi {$user['first_name']},\n\nYour password was just reset and every device was signed out.\n"
                . "If this wasn't you, reset it again now: " . self::url('/forgot-password') . "\n\n— ONSLO AI"
            );
        }

        return $row['user_id'];
    }

    public function setPassword(int $userId, string $password): void
    {
        self::assertPassword($password);
        $now = gmdate('Y-m-d H:i:s');
        try {
            $this->pdo->prepare('UPDATE users SET password_hash = :hash, password_changed_at = :now, updated_at = :now WHERE id = :id')
                ->execute(['hash' => password_hash($password, PASSWORD_DEFAULT), 'now' => $now, 'id' => $userId]);
        } catch (\PDOException) {
            $this->pdo->prepare('UPDATE users SET password_hash = :hash, updated_at = :now WHERE id = :id')
                ->execute(['hash' => password_hash($password, PASSWORD_DEFAULT), 'now' => $now, 'id' => $userId]);
        }
    }

    public static function assertPassword(string $password): void
    {
        if (strlen($password) < 10 || strlen($password) > 1024) {
            throw new \InvalidArgumentException('Use a password between 10 and 1024 characters.');
        }
    }

    /** Links always use APP_URL, never the request's Host header, so nobody can point a reset link at another site. */
    public static function url(string $path): string
    {
        return rtrim((string) Env::get('APP_URL', ''), '/') . $path;
    }

    public static function canSendLinks(): bool
    {
        $parts = parse_url((string) Env::get('APP_URL', ''));

        return is_array($parts) && isset($parts['host']) && in_array($parts['scheme'] ?? '', ['https', 'http'], true);
    }

    /** @return array{id: int, email: string, first_name: string}|null */
    private function user(int $userId): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, email, first_name FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : ['id' => (int) $row['id'], 'email' => (string) $row['email'], 'first_name' => (string) $row['first_name']];
    }

    /** @return array{id: int, email: string, first_name: string}|null */
    private function userByEmail(string $email): ?array
    {
        $statement = $this->pdo->prepare('SELECT id FROM users WHERE LOWER(email) = :email AND is_demo = 0');
        $statement->execute(['email' => strtolower(trim($email))]);
        $id = $statement->fetchColumn();

        return $id === false ? null : $this->user((int) $id);
    }
}
