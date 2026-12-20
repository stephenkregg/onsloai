<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/**
 * Account page: name, profile picture, email change, theme and notification preferences.
 * Pictures are re-drawn with GD (which drops hidden data and anything that isn't an image), cropped square,
 * stored privately in var/avatars and only served to the owner, their team and admins.
 */
final class AccountProfileService
{
    public const CHANGE_EMAIL = 'change_email';
    public const NOTIFICATION_DEFAULTS = ['notify_usage_email' => true, 'notify_team_email' => true];
    private const AVATAR_SIZE = 256;
    private const AVATAR_MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(private readonly PDO $pdo, private readonly string $root)
    {
    }

    public function updateName(int $userId, string $firstName, string $lastName): void
    {
        $firstName = trim($firstName);
        $lastName = trim($lastName);
        if ($firstName === '' || mb_strlen($firstName) > 100 || $lastName === '' || mb_strlen($lastName) > 100) {
            throw new \InvalidArgumentException('Enter a first and last name of 1–100 characters each.');
        }
        $this->pdo->prepare('UPDATE users SET first_name = :first, last_name = :last, updated_at = :now WHERE id = :id')
            ->execute(['first' => $firstName, 'last' => $lastName, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $userId]);
    }

    public static function picturesSupported(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagejpeg');
    }

    /** @param array<string, mixed> $file one entry of $_FILES */
    public function saveAvatar(int $userId, array $file): void
    {
        if (!self::picturesSupported()) {
            throw new RuntimeException('This server is missing PHP\'s GD extension, which profile pictures need. Turn on "gd" in cPanel → Select PHP Version → Extensions.');
        }
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            throw new \InvalidArgumentException('Choose a picture to upload.');
        }
        if ((int) ($file['size'] ?? 0) > self::AVATAR_MAX_BYTES) {
            throw new \InvalidArgumentException('Use a picture under 5 MB.');
        }
        $this->storeAvatar($userId, (string) file_get_contents((string) $file['tmp_name']));
    }

    /** Validates, crops and re-encodes image bytes (separate from uploads so it can be tested). */
    public function storeAvatar(int $userId, string $bytes): void
    {
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || !in_array($info[2] ?? 0, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            throw new \InvalidArgumentException('Use a JPG, PNG, WebP or GIF picture.');
        }
        if ($info[0] < 32 || $info[1] < 32 || $info[0] > 8000 || $info[1] > 8000) {
            throw new \InvalidArgumentException('Use a picture between 32 and 8,000 pixels on each side.');
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new \InvalidArgumentException('That picture could not be read.');
        }
        $side = min($info[0], $info[1]);
        $square = imagecreatetruecolor(self::AVATAR_SIZE, self::AVATAR_SIZE);
        imagefill($square, 0, 0, imagecolorallocate($square, 255, 255, 255));
        imagecopyresampled($square, $source, 0, 0, intdiv($info[0] - $side, 2), intdiv($info[1] - $side, 2), self::AVATAR_SIZE, self::AVATAR_SIZE, $side, $side);
        $directory = $this->root . '/var/avatars';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not save the picture on the server.');
        }
        $target = $this->avatarPath($userId);
        if (!imagejpeg($square, $target . '.tmp', 85) || !rename($target . '.tmp', $target)) {
            @unlink($target . '.tmp');
            throw new RuntimeException('Could not save the picture on the server.');
        }
        $this->pdo->prepare('UPDATE users SET avatar_updated_at = :now WHERE id = :id')->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $userId]);
    }

    public function removeAvatar(int $userId): void
    {
        @unlink($this->avatarPath($userId));
        $this->pdo->prepare('UPDATE users SET avatar_updated_at = NULL WHERE id = :id')->execute(['id' => $userId]);
    }

    public function avatarPath(int $userId): string
    {
        return $this->root . '/var/avatars/' . $userId . '.jpg';
    }

    /** Only the owner, people on the same team and admins can see a member's picture. */
    public function canViewAvatar(array $viewer, int $ownerId): bool
    {
        return (int) $viewer['id'] === $ownerId || ($viewer['is_admin'] ?? false)
            || (new TeamService($this->pdo))->sameTeam((int) $viewer['id'], $ownerId);
    }

    /**
     * Step 1 of changing email: checks the password and emails a link to the NEW address.
     * The answer is the same whether or not the new address is already taken, so this can't be used to find accounts.
     */
    public function requestEmailChange(int $userId, string $newEmail, string $password): void
    {
        $newEmail = strtolower(trim($newEmail));
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 255) {
            throw new \InvalidArgumentException('Enter a valid email address.');
        }
        $user = $this->pdo->prepare('SELECT email, first_name, password_hash FROM users WHERE id = :id');
        $user->execute(['id' => $userId]);
        $row = $user->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !password_verify($password, (string) $row['password_hash'])) {
            throw new \InvalidArgumentException('Your current password is not correct.');
        }
        if (strtolower((string) $row['email']) === $newEmail) {
            throw new \InvalidArgumentException('That is already your email address.');
        }
        if (!AccountEmailService::canSendLinks()) {
            throw new RuntimeException('Email changes need email sending and APP_URL set up on the server. Ask support to change it for you.');
        }
        $taken = $this->pdo->prepare('SELECT 1 FROM users WHERE LOWER(email) = :email');
        $taken->execute(['email' => $newEmail]);
        if ($taken->fetchColumn() !== false) {
            return;
        }
        $token = (new AccountTokenService($this->pdo))->issue($userId, self::CHANGE_EMAIL, 86400, $newEmail);
        (new MailService($this->pdo))->send(
            $newEmail,
            'Confirm your new ONSLO AI email',
            "Hi {$row['first_name']},\n\nConfirm this as the new email for your ONSLO AI account:\n"
            . AccountEmailService::url('/account/email/confirm?token=' . $token) . "\n\nThe link works for 24 hours. If you didn't ask for this, ignore this email.\n\n— ONSLO AI"
        );
        (new MailService($this->pdo))->send(
            (string) $row['email'],
            'Your ONSLO AI email is being changed',
            "Hi {$row['first_name']},\n\nSomeone signed in to your account asked to change its email to {$newEmail}. Nothing changes until that address confirms.\n"
            . "If this wasn't you, change your password now: " . AccountEmailService::url('/account/security') . "\n\n— ONSLO AI"
        );
        (new SecurityEventService($this->pdo))->log($userId, 'email.change_requested', $newEmail);
    }

    /** Step 2: the link from the new inbox. Returns the user id, or null for a bad/expired/used link or a taken address. */
    public function confirmEmailChange(string $token): ?int
    {
        $row = (new AccountTokenService($this->pdo))->consume(self::CHANGE_EMAIL, $token);
        if ($row === null || $row['email'] === null) {
            return null;
        }
        $old = $this->pdo->prepare('SELECT email, first_name FROM users WHERE id = :id');
        $old->execute(['id' => $row['user_id']]);
        $previous = $old->fetch(PDO::FETCH_ASSOC);
        $taken = $this->pdo->prepare('SELECT 1 FROM users WHERE LOWER(email) = :email');
        $taken->execute(['email' => strtolower($row['email'])]);
        if ($previous === false || $taken->fetchColumn() !== false) {
            return null;
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE users SET email = :email, email_verified_at = :now, updated_at = :now WHERE id = :id')
            ->execute(['email' => strtolower($row['email']), 'now' => $now, 'id' => $row['user_id']]);
        (new SecurityEventService($this->pdo))->log($row['user_id'], 'email.changed', strtolower($row['email']));
        (new MailService($this->pdo))->send(
            (string) $previous['email'],
            'Your ONSLO AI email was changed',
            "Hi {$previous['first_name']},\n\nYour account's email is now {$row['email']}. You'll sign in with that address from now on.\n"
            . "If this wasn't you, contact support right away.\n\n— ONSLO AI"
        );

        return $row['user_id'];
    }

    /** @return array<string, mixed> */
    public function preferences(int $userId): array
    {
        $statement = $this->pdo->prepare('SELECT preferences_json FROM user_preferences WHERE user_id = :id');
        $statement->execute(['id' => $userId]);
        $preferences = json_decode((string) $statement->fetchColumn(), true);

        return (is_array($preferences) ? $preferences : []) + self::NOTIFICATION_DEFAULTS + ['theme' => 'dark'];
    }

    /** @param array<string, mixed> $changes */
    public function savePreferences(int $userId, array $changes): void
    {
        $preferences = array_merge($this->preferences($userId), $changes);
        $json = json_encode($preferences, JSON_THROW_ON_ERROR);
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare('UPDATE user_preferences SET preferences_json = :json, updated_at = :now WHERE user_id = :id');
        $update->execute(['json' => $json, 'now' => $now, 'id' => $userId]);
        if ($update->rowCount() === 0) {
            $this->pdo->prepare('INSERT INTO user_preferences (user_id, preferences_json, created_at, updated_at) VALUES (:id, :json, :now, :now)')
                ->execute(['id' => $userId, 'json' => $json, 'now' => $now]);
        }
    }

    public function wantsEmail(int $userId, string $preference): bool
    {
        return (bool) ($this->preferences($userId)[$preference] ?? true);
    }

    /** Sends one of the optional emails, if the member hasn't turned it off. */
    public function notify(int $userId, string $preference, string $subject, string $body): void
    {
        if (!$this->wantsEmail($userId, $preference)) {
            return;
        }
        $statement = $this->pdo->prepare('SELECT email, first_name FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            (new MailService($this->pdo))->send((string) $row['email'], $subject, "Hi {$row['first_name']},\n\n{$body}\n\nYou can turn these emails off in Settings → Account → Notifications.\n\n— ONSLO AI");
        }
    }
}
