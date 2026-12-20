<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Storage activity and failed storage operations, shown in Admin → Storage.
 * Logging never stops the member's action: if the tables are missing it quietly does nothing.
 */
final class StorageActivityService
{
    public static function record(PDO $pdo, string $action, ?int $userId, array $drive, string $item, int $bytes = 0): void
    {
        try {
            $pdo->prepare(
                'INSERT INTO storage_activity (user_id, owner_user_id, drive_id, action, item, bytes, created_at)
                 VALUES (:user_id, :owner_user_id, :drive_id, :action, :item, :bytes, :created_at)'
            )->execute([
                'user_id' => $userId,
                'owner_user_id' => isset($drive['owner_user_id']) ? (int) $drive['owner_user_id'] : null,
                'drive_id' => isset($drive['id']) ? (int) $drive['id'] : null,
                'action' => substr($action, 0, 32),
                'item' => mb_substr($item, 0, 700),
                'bytes' => max(0, $bytes),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Activity is informational only.
        }
    }

    public static function failed(PDO $pdo, string $operation, ?int $userId, string $item, string $error): void
    {
        try {
            $pdo->prepare(
                'INSERT INTO storage_failed_operations (user_id, operation, item, error, created_at)
                 VALUES (:user_id, :operation, :item, :error, :created_at)'
            )->execute([
                'user_id' => $userId,
                'operation' => substr($operation, 0, 32),
                'item' => mb_substr($item, 0, 700),
                'error' => mb_substr($error, 0, 2000),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            error_log('Storage ' . $operation . ' failed for ' . $item . ': ' . $error);
        }
    }

    /** @return list<array<string, mixed>> */
    public static function recent(PDO $pdo, int $limit = 25): array
    {
        try {
            $statement = $pdo->prepare(
                'SELECT a.*, u.email FROM storage_activity a LEFT JOIN users u ON u.id = a.user_id
                 ORDER BY a.id DESC LIMIT ' . max(1, min(200, $limit))
            );
            $statement->execute();

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    public static function openFailures(PDO $pdo, int $limit = 25): array
    {
        try {
            $statement = $pdo->prepare(
                'SELECT f.*, u.email FROM storage_failed_operations f LEFT JOIN users u ON u.id = f.user_id
                 WHERE f.resolved_at IS NULL ORDER BY f.id DESC LIMIT ' . max(1, min(200, $limit))
            );
            $statement->execute();

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    public static function resolveFailures(PDO $pdo): void
    {
        $pdo->prepare('UPDATE storage_failed_operations SET resolved_at = :now WHERE resolved_at IS NULL')
            ->execute(['now' => gmdate('Y-m-d H:i:s')]);
    }
}
