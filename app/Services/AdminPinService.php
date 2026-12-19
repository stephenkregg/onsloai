<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/**
 * The 4-digit Admin PIN. Asked only for: Update Live Site (and its Roll back), editing or deleting a member,
 * editing plans, editing AppZone apps, and once when Terminal is opened.
 * Only a hash is stored, in platform_settings, so the PIN never appears in the code or the database in plain text.
 */
final class AdminPinService
{
    private const SETTING = 'admin_pin_hash';
    private const MAX_FAILURES = 5;
    private const LOCK_SECONDS = 900;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function isSet(): bool
    {
        return $this->hash() !== null;
    }

    public function set(string $pin, ?string $currentPin = null): void
    {
        if (preg_match('/\A\d{4}\z/', $pin) !== 1) {
            throw new \InvalidArgumentException('The Admin PIN must be exactly 4 numbers.');
        }
        if ($this->isSet() && ($currentPin === null || !$this->verify($currentPin))) {
            throw new \InvalidArgumentException('Enter the current Admin PIN to change it.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $hash = password_hash($pin, PASSWORD_DEFAULT);
        $update = $this->pdo->prepare('UPDATE platform_settings SET value_text = :value, updated_at = :now WHERE setting_key = :key');
        $update->execute(['value' => $hash, 'now' => $now, 'key' => self::SETTING]);
        if ($update->rowCount() === 0) {
            $this->pdo->prepare('INSERT INTO platform_settings (setting_key, value_text, updated_at) VALUES (:key, :value, :now)')
                ->execute(['key' => self::SETTING, 'value' => $hash, 'now' => $now]);
        }
    }

    /** Checks the PIN. After 5 wrong tries the PIN is locked for 15 minutes in this browser session. */
    public function verify(string $pin): bool
    {
        $failures = array_values(array_filter(
            (array) ($_SESSION['_admin_pin_failures'] ?? []),
            static fn ($time): bool => is_int($time) && $time > time() - self::LOCK_SECONDS
        ));
        if (count($failures) >= self::MAX_FAILURES) {
            throw new RuntimeException('Too many wrong PINs. Wait 15 minutes and try again.');
        }
        $hash = $this->hash();
        if ($hash !== null && preg_match('/\A\d{4}\z/', $pin) === 1 && password_verify($pin, $hash)) {
            $_SESSION['_admin_pin_failures'] = [];

            return true;
        }
        $failures[] = time();
        $_SESSION['_admin_pin_failures'] = $failures;

        return false;
    }

    /** Throws if the PIN is missing or wrong. */
    public function require(string $pin): void
    {
        if (!$this->isSet()) {
            throw new \InvalidArgumentException('Create your Admin PIN first (on the Terminal page).');
        }
        if (!$this->verify($pin)) {
            throw new \InvalidArgumentException('That Admin PIN is not correct.');
        }
    }

    private function hash(): ?string
    {
        $statement = $this->pdo->prepare('SELECT value_text FROM platform_settings WHERE setting_key = :key');
        $statement->execute(['key' => self::SETTING]);
        $value = $statement->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }
}
