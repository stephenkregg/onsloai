<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Add-on packs, managed in Admin → Settings → Plans:
 *   seats       Team Member Seat Packs: extra team seats for a Host Member
 *   ai_credits  AI Credit Packs: extra Assistant tokens every month
 * Members subscribe monthly or yearly through Stripe. A purchase keeps the quantity and price it was bought at,
 * so editing or deleting a pack never changes what existing subscribers get or pay.
 */
final class AddonPackService
{
    public const SEATS = 'seats';
    public const AI_CREDITS = 'ai_credits';
    public const KINDS = [self::SEATS => 'Team Member Seat Pack', self::AI_CREDITS => 'AI Credit Pack'];
    public const YEARLY_DISCOUNT = 0.10;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array{id: int, kind: string, quantity: int, price_cents: int, yearly_price_cents: ?int, enabled: bool}> */
    public function packs(string $kind, bool $availableOnly = false): array
    {
        try {
            $statement = $this->pdo->prepare(
                'SELECT id, kind, quantity, price_cents, yearly_price_cents, enabled FROM addon_packs
                 WHERE kind = :kind' . ($availableOnly ? ' AND enabled = 1' : '') . ' ORDER BY quantity, price_cents'
            );
            $statement->execute(['kind' => $kind]);

            return array_map([self::class, 'normalize'], $statement->fetchAll(PDO::FETCH_ASSOC));
        } catch (\PDOException) {
            return [];
        }
    }

    /** @return array{id: int, kind: string, quantity: int, price_cents: int, yearly_price_cents: ?int, enabled: bool} */
    public function get(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT id, kind, quantity, price_cents, yearly_price_cents, enabled FROM addon_packs WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \InvalidArgumentException('That pack no longer exists.');
        }

        return self::normalize($row);
    }

    public function create(string $kind, int $quantity, int $monthlyCents, ?int $yearlyCents, bool $enabled): int
    {
        $this->validate($kind, $quantity, $monthlyCents, $yearlyCents);
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO addon_packs (kind, quantity, price_cents, yearly_price_cents, enabled, created_at, updated_at)
             VALUES (:kind, :quantity, :price, :yearly, :enabled, :now, :now)'
        )->execute([
            'kind' => $kind, 'quantity' => $quantity, 'price' => $monthlyCents,
            'yearly' => $yearlyCents ?? self::yearlyFor($monthlyCents), 'enabled' => $enabled ? 1 : 0, 'now' => $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function save(int $id, int $quantity, int $monthlyCents, ?int $yearlyCents, bool $enabled): void
    {
        $pack = $this->get($id);
        $this->validate($pack['kind'], $quantity, $monthlyCents, $yearlyCents);
        $this->pdo->prepare(
            'UPDATE addon_packs SET quantity = :quantity, price_cents = :price, yearly_price_cents = :yearly, enabled = :enabled, updated_at = :now
             WHERE id = :id'
        )->execute([
            'quantity' => $quantity, 'price' => $monthlyCents, 'yearly' => $yearlyCents ?? self::yearlyFor($monthlyCents),
            'enabled' => $enabled ? 1 : 0, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $id,
        ]);
    }

    public function setAvailable(int $id, bool $available): void
    {
        $this->get($id);
        $this->pdo->prepare('UPDATE addon_packs SET enabled = :enabled, updated_at = :now WHERE id = :id')
            ->execute(['enabled' => $available ? 1 : 0, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $id]);
    }

    /** Existing subscribers keep their pack; it just can't be bought any more. */
    public function delete(int $id): void
    {
        $this->get($id);
        $this->pdo->prepare('DELETE FROM addon_packs WHERE id = :id')->execute(['id' => $id]);
    }

    /** Extra seats or monthly tokens from the member's active add-on subscriptions. */
    public function activeQuantity(int $userId, string $kind): int
    {
        try {
            $statement = $this->pdo->prepare(
                "SELECT COALESCE(SUM(quantity), 0) FROM addon_subscriptions
                 WHERE user_id = :user_id AND kind = :kind
                   AND (status IN ('active', 'trialing') OR (status = 'past_due' AND current_period_end > :now))"
            );
            $statement->execute(['user_id' => $userId, 'kind' => $kind, 'now' => gmdate('Y-m-d H:i:s')]);

            return (int) $statement->fetchColumn();
        } catch (\PDOException) {
            return 0;
        }
    }

    /** @return list<array<string, mixed>> */
    public function subscriptionsForUser(int $userId, string $kind): array
    {
        try {
            $statement = $this->pdo->prepare(
                "SELECT quantity, billing_period, amount_cents, status, current_period_end FROM addon_subscriptions
                 WHERE user_id = :user_id AND kind = :kind AND status NOT IN ('pending', 'failed')
                 ORDER BY created_at DESC"
            );
            $statement->execute(['user_id' => $userId, 'kind' => $kind]);

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return [];
        }
    }

    /** 12 months less 10%, in cents. */
    public static function yearlyFor(int $monthlyCents): int
    {
        return (int) round($monthlyCents * 12 * (1 - self::YEARLY_DISCOUNT));
    }

    public static function label(string $kind, int $quantity): string
    {
        return $kind === self::SEATS
            ? number_format($quantity) . ' team member seat' . ($quantity === 1 ? '' : 's')
            : number_format($quantity) . ' Assistant tokens / month';
    }

    private function validate(string $kind, int $quantity, int $monthlyCents, ?int $yearlyCents): void
    {
        if (!isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException('Unknown pack type.');
        }
        $max = $kind === self::SEATS ? 10000 : 100000000;
        if ($quantity < 1 || $quantity > $max) {
            throw new \InvalidArgumentException($kind === self::SEATS ? 'Enter 1–10,000 seats.' : 'Enter 1–100,000,000 tokens.');
        }
        if ($monthlyCents < 100 || $monthlyCents > 99999999) {
            throw new \InvalidArgumentException('Enter a monthly price of at least $1.00.');
        }
        if ($yearlyCents !== null && ($yearlyCents < 100 || $yearlyCents > 999999999)) {
            throw new \InvalidArgumentException('Enter a yearly price of at least $1.00, or leave it empty to use 12 months less 10%.');
        }
    }

    /** @return array{id: int, kind: string, quantity: int, price_cents: int, yearly_price_cents: ?int, enabled: bool} */
    private static function normalize(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'quantity' => (int) $row['quantity'],
            'price_cents' => (int) $row['price_cents'],
            'yearly_price_cents' => $row['yearly_price_cents'] !== null ? (int) $row['yearly_price_cents'] : null,
            'enabled' => (bool) $row['enabled'],
        ];
    }
}
