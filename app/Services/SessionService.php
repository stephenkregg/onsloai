<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Tracks each signed-in browser so members can see their active sessions and sign them out.
 * The browser holds a random session key in its PHP session; the database stores only its hash.
 */
final class SessionService
{
    private const KEY = '_session_key';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Call right after sign-in. */
    public function start(int $userId): void
    {
        $key = bin2hex(random_bytes(32));
        $_SESSION[self::KEY] = $key;
        $now = gmdate('Y-m-d H:i:s');
        try {
            $this->pdo->prepare(
                'INSERT INTO user_sessions (user_id, session_hash, ip_hash, user_agent, created_at, last_seen_at)
                 VALUES (:user_id, :session_hash, :ip_hash, :user_agent, :created_at, :last_seen_at)'
            )->execute([
                'user_id' => $userId,
                'session_hash' => hash('sha256', $key),
                'ip_hash' => SecurityEventService::ipHash(),
                'user_agent' => SecurityEventService::userAgent(),
                'created_at' => $now,
                'last_seen_at' => $now,
            ]);
        } catch (\PDOException) {
            unset($_SESSION[self::KEY]);
        }
    }

    /**
     * Called on every signed-in request. Returns false when this session was signed out from elsewhere.
     * Sessions that began before session tracking existed are adopted on their next request.
     */
    public function isValid(int $userId): bool
    {
        $key = $_SESSION[self::KEY] ?? null;
        try {
            if (!is_string($key)) {
                $this->start($userId);

                return true;
            }
            $statement = $this->pdo->prepare('SELECT id, user_id, revoked_at, last_seen_at FROM user_sessions WHERE session_hash = :hash');
            $statement->execute(['hash' => hash('sha256', $key)]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if ($row === false || (int) $row['user_id'] !== $userId || $row['revoked_at'] !== null) {
                return false;
            }
            if (strtotime((string) $row['last_seen_at'] . ' UTC') < time() - 60) {
                $this->pdo->prepare('UPDATE user_sessions SET last_seen_at = :now WHERE id = :id')
                    ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $row['id']]);
            }
        } catch (\PDOException) {
            return true;
        }

        return true;
    }

    public function end(): void
    {
        $key = $_SESSION[self::KEY] ?? null;
        if (is_string($key)) {
            try {
                $this->pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE session_hash = :hash AND revoked_at IS NULL')
                    ->execute(['now' => gmdate('Y-m-d H:i:s'), 'hash' => hash('sha256', $key)]);
            } catch (\PDOException) {
            }
        }
        unset($_SESSION[self::KEY]);
    }

    /** @return list<array{id: int, device: string, created_at: string, last_seen_at: string, current: bool}> */
    public function activeForUser(int $userId): array
    {
        try {
            $statement = $this->pdo->prepare(
                'SELECT id, session_hash, user_agent, created_at, last_seen_at FROM user_sessions
                 WHERE user_id = :user_id AND revoked_at IS NULL AND last_seen_at >= :since ORDER BY last_seen_at DESC'
            );
            $statement->execute(['user_id' => $userId, 'since' => gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return [];
        }
        $current = is_string($_SESSION[self::KEY] ?? null) ? hash('sha256', $_SESSION[self::KEY]) : '';

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'device' => SecurityEventService::deviceLabel((string) $row['user_agent']),
            'created_at' => (string) $row['created_at'],
            'last_seen_at' => (string) $row['last_seen_at'],
            'current' => hash_equals((string) $row['session_hash'], $current),
        ], $rows);
    }

    /** Signs out one session. The user_id check stops anyone from signing out someone else's session. */
    public function revoke(int $userId, int $sessionId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE user_sessions SET revoked_at = :now WHERE id = :id AND user_id = :user_id AND revoked_at IS NULL'
        );
        $statement->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $sessionId, 'user_id' => $userId]);

        return $statement->rowCount() === 1;
    }

    /** Signs out every session except the current one (all of them when $keepCurrent is false). */
    public function revokeAll(int $userId, bool $keepCurrent = true): int
    {
        $current = $keepCurrent && is_string($_SESSION[self::KEY] ?? null) ? hash('sha256', $_SESSION[self::KEY]) : '';
        try {
            $statement = $this->pdo->prepare(
                'UPDATE user_sessions SET revoked_at = :now WHERE user_id = :user_id AND revoked_at IS NULL AND session_hash <> :current'
            );
            $statement->execute(['now' => gmdate('Y-m-d H:i:s'), 'user_id' => $userId, 'current' => $current]);

            return $statement->rowCount();
        } catch (\PDOException) {
            return 0;
        }
    }
}
