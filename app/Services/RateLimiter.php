<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Counts attempts per bucket (e.g. "reset:ip:<hash>") inside a sliding window.
 * Buckets hold hashes, never raw emails or IP addresses.
 */
final class RateLimiter
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Records one attempt and returns false when the bucket already had $max attempts in the window. */
    public function attempt(string $bucket, int $max, int $windowSeconds): bool
    {
        $bucket = substr($bucket, 0, 200);
        $now = time();
        try {
            $this->pdo->prepare('DELETE FROM rate_limit_hits WHERE hit_at < :cutoff')
                ->execute(['cutoff' => gmdate('Y-m-d H:i:s', $now - 86400)]);
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM rate_limit_hits WHERE bucket = :bucket AND hit_at >= :since');
            $count->execute(['bucket' => $bucket, 'since' => gmdate('Y-m-d H:i:s', $now - $windowSeconds)]);
            if ((int) $count->fetchColumn() >= $max) {
                return false;
            }
            $this->pdo->prepare('INSERT INTO rate_limit_hits (bucket, hit_at) VALUES (:bucket, :hit_at)')
                ->execute(['bucket' => $bucket, 'hit_at' => gmdate('Y-m-d H:i:s', $now)]);
        } catch (\PDOException) {
            // Before the security migration runs, don't block anyone.
            return true;
        }

        return true;
    }

    public function clear(string $bucket): void
    {
        try {
            $this->pdo->prepare('DELETE FROM rate_limit_hits WHERE bucket = :bucket')->execute(['bucket' => substr($bucket, 0, 200)]);
        } catch (\PDOException) {
        }
    }

    public static function key(string $kind, string $value): string
    {
        return $kind . ':' . hash('sha256', strtolower(trim($value)));
    }
}
