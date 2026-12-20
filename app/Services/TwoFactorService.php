<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/**
 * Optional two-factor sign-in with an authenticator app (TOTP, RFC 6238: 6 digits, 30 seconds, SHA-1).
 * Secrets are encrypted with APP_KEY. Recovery codes are stored hashed and work once each.
 */
final class TwoFactorService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const RECOVERY_CODES = 8;

    public function __construct(private readonly PDO $pdo, private readonly ApiSecretCipher $cipher = new ApiSecretCipher())
    {
    }

    public function isEnabled(int $userId): bool
    {
        try {
            $statement = $this->pdo->prepare('SELECT two_factor_enabled_at FROM users WHERE id = :id');
            $statement->execute(['id' => $userId]);

            return is_string($statement->fetchColumn());
        } catch (\PDOException) {
            return false;
        }
    }

    public static function newSecret(): string
    {
        $secret = '';
        for ($i = 0; $i < 32; $i++) {
            $secret .= self::ALPHABET[random_int(0, 31)];
        }

        return $secret;
    }

    public static function provisioningUri(string $secret, string $email, string $issuer = 'ONSLO AI'): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $email)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    /** Turns two-factor on once the member proves their app shows the right code. @return list<string> recovery codes to show once */
    public function enable(int $userId, string $secret, string $code): array
    {
        if (!$this->cipher->isConfigured()) {
            throw new RuntimeException('Two-factor sign-in needs APP_KEY set on the server.');
        }
        if (preg_match('/\A[A-Z2-7]{32}\z/', $secret) !== 1) {
            throw new \InvalidArgumentException('Start the setup again.');
        }
        $step = self::matchingStep($secret, $code, null);
        if ($step === null) {
            throw new \InvalidArgumentException('That code did not match. Check the time on your phone and try the newest code.');
        }
        $codes = self::makeRecoveryCodes();
        $this->pdo->prepare(
            'UPDATE users SET two_factor_secret = :secret, two_factor_enabled_at = :now, two_factor_recovery_codes = :codes,
                              two_factor_last_step = :step, updated_at = :now WHERE id = :id'
        )->execute([
            'secret' => $this->cipher->encrypt($secret),
            'now' => gmdate('Y-m-d H:i:s'),
            'codes' => json_encode(array_map(static fn (string $c): string => hash('sha256', $c), $codes), JSON_THROW_ON_ERROR),
            'step' => $step,
            'id' => $userId,
        ]);

        return $codes;
    }

    public function disable(int $userId): void
    {
        $this->pdo->prepare(
            'UPDATE users SET two_factor_secret = NULL, two_factor_enabled_at = NULL, two_factor_recovery_codes = NULL,
                              two_factor_last_step = NULL, updated_at = :now WHERE id = :id'
        )->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $userId]);
    }

    /** @return list<string> */
    public function regenerateRecoveryCodes(int $userId): array
    {
        $codes = self::makeRecoveryCodes();
        $this->pdo->prepare('UPDATE users SET two_factor_recovery_codes = :codes WHERE id = :id AND two_factor_enabled_at IS NOT NULL')
            ->execute([
                'codes' => json_encode(array_map(static fn (string $c): string => hash('sha256', $c), $codes), JSON_THROW_ON_ERROR),
                'id' => $userId,
            ]);

        return $codes;
    }

    /**
     * Checks a sign-in code: a 6-digit app code (each one works once) or a recovery code (used up).
     * Returns "code", "recovery" or null.
     */
    public function verify(int $userId, string $input): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT two_factor_secret, two_factor_recovery_codes, two_factor_last_step FROM users WHERE id = :id AND two_factor_enabled_at IS NOT NULL'
        );
        $statement->execute(['id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !is_string($row['two_factor_secret'])) {
            return null;
        }
        $input = strtoupper(str_replace([' ', '-'], '', trim($input)));

        if (preg_match('/\A\d{6}\z/', $input) === 1) {
            $secret = $this->cipher->decrypt($row['two_factor_secret']);
            $step = self::matchingStep($secret, $input, $row['two_factor_last_step'] !== null ? (int) $row['two_factor_last_step'] : null);
            if ($step === null) {
                return null;
            }
            // Only accept a step newer than the last one used, so a code can't be replayed.
            $update = $this->pdo->prepare(
                'UPDATE users SET two_factor_last_step = :step WHERE id = :id AND (two_factor_last_step IS NULL OR two_factor_last_step < :step_check)'
            );
            $update->execute(['step' => $step, 'id' => $userId, 'step_check' => $step]);

            return $update->rowCount() === 1 ? 'code' : null;
        }

        if (preg_match('/\A[A-Z0-9]{10}\z/', $input) === 1) {
            $hashes = json_decode((string) $row['two_factor_recovery_codes'], true);
            if (!is_array($hashes)) {
                return null;
            }
            $hash = hash('sha256', $input);
            foreach ($hashes as $index => $stored) {
                if (is_string($stored) && hash_equals($stored, $hash)) {
                    unset($hashes[$index]);
                    $this->pdo->prepare('UPDATE users SET two_factor_recovery_codes = :codes WHERE id = :id')
                        ->execute(['codes' => json_encode(array_values($hashes), JSON_THROW_ON_ERROR), 'id' => $userId]);

                    return 'recovery';
                }
            }
        }

        return null;
    }

    public function recoveryCodesLeft(int $userId): int
    {
        $statement = $this->pdo->prepare('SELECT two_factor_recovery_codes FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        $hashes = json_decode((string) $statement->fetchColumn(), true);

        return is_array($hashes) ? count($hashes) : 0;
    }

    /** The current 6-digit code for a secret (used by tests and the setup check). */
    public static function codeAt(string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        $hash = hash_hmac('sha1', pack('N2', intdiv($step, 0x100000000), $step & 0xFFFFFFFF), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Allows one 30-second step either side for clock drift. */
    private static function matchingStep(string $secret, string $code, ?int $lastStep): ?int
    {
        if (preg_match('/\A\d{6}\z/', $code) !== 1) {
            return null;
        }
        $now = intdiv(time(), 30);
        foreach ([$now, $now - 1, $now + 1] as $step) {
            if (($lastStep === null || $step > $lastStep) && hash_equals(self::codeAt($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    private static function base32Decode(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper($secret)) as $char) {
            $position = strpos(self::ALPHABET, $char);
            if ($position === false) {
                throw new RuntimeException('Invalid two-factor secret.');
            }
            $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $bytes .= chr((int) bindec($byte));
            }
        }

        return $bytes;
    }

    /** @return list<string> */
    private static function makeRecoveryCodes(): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = $code;
        }

        return $codes;
    }
}
