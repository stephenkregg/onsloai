<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

final class AiBudgetService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{
     *     budget_tokens: int,
     *     spent_tokens: int,
     *     monthly_available_tokens: int,
     *     purchased_tokens: int,
     *     available_tokens: int,
     *     warning_level: float
     * }
     */
    public function status(int $userId): array
    {
        $this->refreshPeriod($userId);
        $statement = $this->pdo->prepare(
            'SELECT budget_tokens, spent_tokens, purchased_tokens
             FROM ai_budgets WHERE user_id = :user_id LIMIT 1'
        );
        $statement->execute(['user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new RuntimeException('AI token credits are unavailable for this account.');
        }

        $budgetTokens = max(0, (int) $row['budget_tokens']) + $this->creditPackTokens($userId);
        $spentTokens = max(0, (int) $row['spent_tokens']);
        $monthlyAvailable = max(0, $budgetTokens - $spentTokens);
        $purchasedTokens = max(0, (int) $row['purchased_tokens']);

        return [
            'budget_tokens' => $budgetTokens,
            'spent_tokens' => $spentTokens,
            'monthly_available_tokens' => $monthlyAvailable,
            'purchased_tokens' => $purchasedTokens,
            'available_tokens' => $monthlyAvailable + $purchasedTokens,
            'warning_level' => $budgetTokens > 0 ? min(1.0, $spentTokens / $budgetTokens) : 0.0,
        ];
    }

    /** @param list<array{role?: string, content?: string}> $history */
    public function estimateRequestTokens(array $history, string $prompt, int $maxCompletionTokens = 1000): int
    {
        $characters = mb_strlen($prompt);
        foreach ($history as $message) {
            if (is_string($message['content'] ?? null)) {
                $characters += mb_strlen($message['content']);
            }
        }

        return max(1, (int) ceil($characters / 4) + $maxCompletionTokens + 20);
    }

    public function reserve(int $userId, int $amountTokens): ?string
    {
        if ($amountTokens <= 0) {
            throw new \InvalidArgumentException('A positive number of AI tokens must be reserved.');
        }

        $this->pdo->beginTransaction();
        try {
            $periodStart = gmdate('Y-m-01 00:00:00');
            $this->refreshPeriod($userId);
            $row = $this->budgetRow($userId, true);
            if ($row === false) {
                throw new RuntimeException('AI token credits are unavailable for this account.');
            }

            $creditPackTokens = $this->creditPackTokens($userId);
            $budgetTokens = max(0, (int) $row['budget_tokens']) + $creditPackTokens;
            $spentTokens = max(0, (int) $row['spent_tokens']);
            $purchasedTokens = max(0, (int) $row['purchased_tokens']);
            $monthlyTokens = min($amountTokens, max(0, $budgetTokens - $spentTokens));
            $purchasedReservation = $amountTokens - $monthlyTokens;
            if ($purchasedTokens < $purchasedReservation) {
                $this->pdo->commit();

                return null;
            }

            $update = $this->pdo->prepare(
                'UPDATE ai_budgets
                 SET spent_tokens = spent_tokens + :monthly_tokens,
                     purchased_tokens = purchased_tokens - :purchased_tokens,
                     updated_at = :updated_at
                 WHERE user_id = :user_id
                   AND budget_tokens + :credit_pack_tokens >= spent_tokens + :required_monthly_tokens
                   AND purchased_tokens >= :required_purchased_tokens'
            );
            $update->execute([
                'monthly_tokens' => $monthlyTokens,
                'purchased_tokens' => $purchasedReservation,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'user_id' => $userId,
                'credit_pack_tokens' => $creditPackTokens,
                'required_monthly_tokens' => $monthlyTokens,
                'required_purchased_tokens' => $purchasedReservation,
            ]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('AI tokens are being used by another request. Please try again.');
            }

            $reservationId = bin2hex(random_bytes(16));
            $this->pdo->prepare(
                'INSERT INTO ai_token_reservations
                 (reservation_id, user_id, monthly_tokens, purchased_tokens, period_starts_at, status, created_at)
                 VALUES (:reservation_id, :user_id, :monthly_tokens, :purchased_tokens, :period_starts_at, :status, :created_at)'
            )->execute([
                'reservation_id' => $reservationId,
                'user_id' => $userId,
                'monthly_tokens' => $monthlyTokens,
                'purchased_tokens' => $purchasedReservation,
                'period_starts_at' => $periodStart,
                'status' => 'reserved',
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->pdo->commit();

            return $reservationId;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    public function release(int $userId, string $reservationId): void
    {
        $this->pdo->beginTransaction();
        try {
            $reservation = $this->reservation($userId, $reservationId, true);
            $budget = $this->budgetRow($userId, true);
            if ($reservation === false || $budget === false || $reservation['status'] !== 'reserved') {
                throw new RuntimeException('The AI token reservation is no longer available.');
            }

            $monthlyTokens = $reservation['period_starts_at'] === $budget['period_starts_at']
                ? (int) $reservation['monthly_tokens']
                : 0;
            $this->pdo->prepare(
                'UPDATE ai_budgets
                 SET spent_tokens = CASE
                         WHEN spent_tokens >= :monthly_tokens THEN spent_tokens - :monthly_tokens
                         ELSE 0
                     END,
                     purchased_tokens = purchased_tokens + :purchased_tokens,
                     updated_at = :updated_at
                 WHERE user_id = :user_id'
            )->execute([
                'monthly_tokens' => $monthlyTokens,
                'purchased_tokens' => $reservation['purchased_tokens'],
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'user_id' => $userId,
            ]);
            $this->finishReservation($reservationId, 'released');
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    public function settle(int $userId, string $reservationId, int $actualTokens): void
    {
        if ($actualTokens < 0) {
            throw new \InvalidArgumentException('Actual AI token usage cannot be negative.');
        }

        $this->pdo->beginTransaction();
        try {
            $reservation = $this->reservation($userId, $reservationId, true);
            $budget = $this->budgetRow($userId, true);
            if ($reservation === false || $budget === false || $reservation['status'] !== 'reserved') {
                throw new RuntimeException('The AI token reservation is no longer available.');
            }

            $reservationIsCurrent = $reservation['period_starts_at'] === $budget['period_starts_at'];
            $reservedMonthly = $reservationIsCurrent ? (int) $reservation['monthly_tokens'] : 0;
            $reservedPurchased = (int) $reservation['purchased_tokens'];
            $usedMonthly = min($actualTokens, $reservedMonthly);
            $usedPurchased = min(max(0, $actualTokens - $usedMonthly), $reservedPurchased);
            $extraTokens = max(0, $actualTokens - $reservedMonthly - $reservedPurchased);

            $currentSpent = max(0, (int) $budget['spent_tokens']);
            $currentPurchased = max(0, (int) $budget['purchased_tokens']);
            $baseSpent = max(0, $currentSpent - $reservedMonthly);
            $basePurchased = $currentPurchased + $reservedPurchased - $usedPurchased;
            $extraMonthly = min($extraTokens, max(0, (int) $budget['budget_tokens'] + $this->creditPackTokens($userId) - $baseSpent - $usedMonthly));
            $extraPurchased = min(max(0, $extraTokens - $extraMonthly), $basePurchased);
            $uncoveredTokens = max(0, $extraTokens - $extraMonthly - $extraPurchased);
            $spentTokens = $baseSpent + $usedMonthly + $extraMonthly + $uncoveredTokens;
            $purchasedTokens = $basePurchased - $extraPurchased;

            $this->pdo->prepare(
                'UPDATE ai_budgets
                 SET spent_tokens = :spent_tokens,
                     purchased_tokens = :purchased_tokens,
                     updated_at = :updated_at
                 WHERE user_id = :user_id'
            )->execute([
                'spent_tokens' => $spentTokens,
                'purchased_tokens' => $purchasedTokens,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'user_id' => $userId,
            ]);
            $this->finishReservation($reservationId, 'settled');
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    private function refreshPeriod(int $userId): void
    {
        $periodStart = gmdate('Y-m-01 00:00:00');
        $statement = $this->pdo->prepare(
            'SELECT period_starts_at FROM ai_budgets WHERE user_id = :user_id LIMIT 1'
        );
        $statement->execute(['user_id' => $userId]);
        $storedPeriod = $statement->fetchColumn();
        if (is_string($storedPeriod) && $storedPeriod < $periodStart) {
            $this->pdo->prepare(
                'UPDATE ai_budgets
                 SET spent_tokens = 0, period_starts_at = :period_start, updated_at = :updated_at
                 WHERE user_id = :user_id AND period_starts_at < :period_start'
            )->execute([
                'period_start' => $periodStart,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'user_id' => $userId,
            ]);
        }
    }

    /** @return array<string, mixed>|false */
    private function budgetRow(int $userId, bool $lock): array|false
    {
        $sql = 'SELECT budget_tokens, spent_tokens, purchased_tokens, period_starts_at
                FROM ai_budgets WHERE user_id = :user_id LIMIT 1';
        if ($lock && in_array($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'pgsql'], true)) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['user_id' => $userId]);

        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|false */
    private function reservation(int $userId, string $reservationId, bool $lock): array|false
    {
        $sql = 'SELECT monthly_tokens, purchased_tokens, period_starts_at, status
                FROM ai_token_reservations
                WHERE reservation_id = :reservation_id AND user_id = :user_id LIMIT 1';
        if ($lock && in_array($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'pgsql'], true)) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['reservation_id' => $reservationId, 'user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return false;
        }

        return [
            'monthly_tokens' => (int) $row['monthly_tokens'],
            'purchased_tokens' => (int) $row['purchased_tokens'],
            'period_starts_at' => (string) $row['period_starts_at'],
            'status' => (string) $row['status'],
        ];
    }

    private function finishReservation(string $reservationId, string $status): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ai_token_reservations
             SET status = :status, completed_at = :completed_at
             WHERE reservation_id = :reservation_id AND status = :reserved'
        );
        $statement->execute([
            'status' => $status,
            'completed_at' => gmdate('Y-m-d H:i:s'),
            'reservation_id' => $reservationId,
            'reserved' => 'reserved',
        ]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('The AI token reservation is no longer available.');
        }
    }

    /** Extra monthly tokens from active AI Credit Packs (Admin → Settings → Plans). */
    private function creditPackTokens(int $userId): int
    {
        return (new AddonPackService($this->pdo))->activeQuantity($userId, AddonPackService::AI_CREDITS);
    }
}
