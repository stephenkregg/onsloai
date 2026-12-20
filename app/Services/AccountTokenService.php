<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Single-use links for email verification and password reset.
 * Only a SHA-256 hash of each token is stored; a new link replaces older ones of the same kind.
 */
final class AccountTokenService
{
    public const VERIFY_EMAIL = 'verify_email';
    public const RESET_PASSWORD = 'reset_password';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function issue(int $userId, string $purpose, int $ttlSeconds, ?string $email = null): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('DELETE FROM account_tokens WHERE user_id = :user_id AND purpose = :purpose')
            ->execute(['user_id' => $userId, 'purpose' => $purpose]);
        $this->pdo->prepare(
            'INSERT INTO account_tokens (user_id, purpose, token_hash, email, expires_at, created_at)
             VALUES (:user_id, :purpose, :token_hash, :email, :expires_at, :created_at)'
        )->execute([
            'user_id' => $userId,
            'purpose' => $purpose,
            'token_hash' => hash('sha256', $token),
            'email' => $email,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttlSeconds),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return $token;
    }

    /** Checks a token without using it up. @return array{user_id: int, email: ?string}|null */
    public function peek(string $purpose, string $token): ?array
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            return null;
        }
        $statement = $this->pdo->prepare(
            'SELECT user_id, email, expires_at FROM account_tokens WHERE token_hash = :token_hash AND purpose = :purpose'
        );
        $statement->execute(['token_hash' => hash('sha256', $token), 'purpose' => $purpose]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false || strtotime((string) $row['expires_at'] . ' UTC') < time()) {
            return null;
        }

        return ['user_id' => (int) $row['user_id'], 'email' => $row['email'] !== null ? (string) $row['email'] : null];
    }

    /** Uses a token up. Returns its owner, or null when it is unknown, expired or already used. @return array{user_id: int, email: ?string}|null */
    public function consume(string $purpose, string $token): ?array
    {
        $row = $this->peek($purpose, $token);
        if ($row === null) {
            return null;
        }
        $delete = $this->pdo->prepare('DELETE FROM account_tokens WHERE token_hash = :token_hash AND purpose = :purpose');
        $delete->execute(['token_hash' => hash('sha256', $token), 'purpose' => $purpose]);

        return $delete->rowCount() === 1 ? $row : null;
    }
}
