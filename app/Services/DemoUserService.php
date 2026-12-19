<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/**
 * Creates and removes realistic demo accounts for testing.
 *
 * A batch looks like real sign-ups: about 40% are paid Host Members with their own team,
 * most of those teams have Team Members (free users who joined), and the rest are free users,
 * a few of whom cancelled a paid plan earlier. Sign-up dates are spread over the last six months.
 * Demo accounts use reserved .invalid email addresses and random passwords, so they can never be
 * mistaken for (or receive email as) real customers.
 */
final class DemoUserService
{
    private const FIRST_NAMES = [
        'Olivia', 'Liam', 'Emma', 'Noah', 'Ava', 'Elijah', 'Sophia', 'James', 'Isabella', 'Lucas',
        'Mia', 'Mateo', 'Amelia', 'Ethan', 'Harper', 'Aiden', 'Evelyn', 'Kai', 'Aaliyah', 'Daniel',
        'Priya', 'Arjun', 'Mei', 'Hiroshi', 'Fatima', 'Omar', 'Sofia', 'Diego', 'Chloe', 'Samuel',
        'Grace', 'Leo', 'Zoe', 'Jackson', 'Layla', 'Gabriel', 'Nora', 'Caleb', 'Hannah', 'Isaac',
        'Maya', 'Julian', 'Aria', 'Ryan', 'Leah', 'Nathan', 'Elena', 'Adrian', 'Camila', 'Marcus',
        'Jasmine', 'Tyler', 'Naomi', 'Andre', 'Ruby', 'Felix', 'Ingrid', 'Tariq', 'Yuki', 'Rosa',
    ];

    private const LAST_NAMES = [
        'Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Garcia', 'Miller', 'Davis', 'Rodriguez', 'Martinez',
        'Hernandez', 'Lopez', 'Wilson', 'Anderson', 'Thomas', 'Taylor', 'Moore', 'Jackson', 'Martin', 'Lee',
        'Thompson', 'White', 'Harris', 'Clark', 'Lewis', 'Robinson', 'Walker', 'Young', 'Allen', 'King',
        'Patel', 'Nguyen', 'Chen', 'Kim', 'Singh', 'Khan', 'Tanaka', 'Silva', 'Okafor', 'Murphy',
        'Rossi', 'Novak', 'Cohen', 'Rivera', 'Brooks', 'Price', 'Bennett', 'Foster', 'Hughes', 'Reed',
    ];

    private const PAID_SHARE = 0.4;
    private const SEAT_FILL_CHANCE = 0.8;
    private const CANCELLED_SHARE = 0.15;
    private const CANCEL_AT_PERIOD_END_CHANCE = 0.1;

    public function __construct(
        private readonly PDO $pdo,
        private readonly RegistrationService $registration,
        private readonly StorageProvisioner $storage
    ) {
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users WHERE is_demo = 1')->fetchColumn();
    }

    /** @return list<array{id: int, email: string, first_name: string, last_name: string, created_at: string, plan: string, membership_status: string, team_role: ?string}> */
    public function list(): array
    {
        return $this->pdo->query(
            'SELECT u.id, u.email, u.first_name, u.last_name, u.created_at,
                    COALESCE(p.display_name, m.plan_key, \'Free\') AS plan,
                    COALESCE(m.status, \'active\') AS membership_status,
                    tm.role_key AS team_role
             FROM users u
             LEFT JOIN memberships m ON m.user_id = u.id
             LEFT JOIN membership_plans p ON p.plan_key = m.plan_key
             LEFT JOIN team_members tm ON tm.user_id = u.id
             WHERE u.is_demo = 1 ORDER BY u.created_at DESC, u.id DESC LIMIT 100'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Creates $amount realistic demo accounts and returns how many were created. */
    public function create(int $amount): int
    {
        return $this->createRealistic($amount)['created'];
    }

    /**
     * @return array{created: int, hosts: int, members: int, free: int, cancelled: int}
     */
    public function createRealistic(int $amount): array
    {
        if ($amount < 1 || $amount > 100) {
            throw new \InvalidArgumentException('Choose between 1 and 100 demo users.');
        }

        $paidPlans = array_values(array_filter(
            (new MembershipPlanService($this->pdo))->all(),
            static fn (array $plan): bool => (int) $plan['price_cents'] > 0 && (bool) ($plan['enabled'] ?? true)
        ));
        $freePlan = (new MembershipPlanService($this->pdo))->get('free');

        $hostCount = $paidPlans === [] ? 0 : max($amount >= 2 ? 1 : 0, (int) round($amount * self::PAID_SHARE));
        $stats = ['created' => 0, 'hosts' => 0, 'members' => 0, 'free' => 0, 'cancelled' => 0];
        $teams = new TeamService($this->pdo);
        $usedEmails = [];

        // 1. Paid Host Members, each with a team.
        $hosts = [];
        for ($index = 0; $index < $hostCount; $index++) {
            $createdAt = $this->randomPastTime(180, 14);
            $user = $this->createDemoAccount($usedEmails, $createdAt, $stats['created']);
            $plan = $paidPlans[random_int(0, count($paidPlans) - 1)];
            $this->setMembership($user['id'], $plan, 'active', $createdAt);
            $this->recordDemoPayments($user['id'], $plan, $createdAt);
            $teams->createTeam($user['id']);
            $this->backdateTeam($user['id'], $createdAt);
            $hosts[] = ['id' => $user['id'], 'created_at' => $createdAt, 'seats' => max(0, (int) $plan['team_seats'])];
            $stats['created']++;
            $stats['hosts']++;
        }

        // 2. Team Members: free users who joined a host's team.
        foreach ($hosts as $host) {
            for ($seat = 0; $seat < $host['seats'] && $stats['created'] < $amount; $seat++) {
                if (random_int(1, 100) > (int) (self::SEAT_FILL_CHANCE * 100)) {
                    continue;
                }
                $createdAt = $this->randomTimeAfter($host['created_at']);
                $user = $this->createDemoAccount($usedEmails, $createdAt, $stats['created']);
                $this->setMembership($user['id'], $freePlan, 'active', $createdAt);
                $this->joinTeam($host['id'], $user['id'], $this->randomTimeAfter($createdAt));
                $stats['created']++;
                $stats['members']++;
            }
        }

        // 3. Everyone else: free users, some of whom cancelled a paid plan earlier.
        while ($stats['created'] < $amount) {
            $createdAt = $this->randomPastTime(180, 0);
            $user = $this->createDemoAccount($usedEmails, $createdAt, $stats['created']);
            $cancelled = random_int(1, 100) <= (int) (self::CANCELLED_SHARE * 100);
            $this->setMembership($user['id'], $freePlan, $cancelled ? 'canceled' : 'active', $createdAt);
            $stats['created']++;
            $cancelled ? $stats['cancelled']++ : $stats['free']++;
        }

        return $stats;
    }

    /** Removes up to $limit demo users (for the progress bar); returns how many were removed. */
    public function removeBatch(int $limit): int
    {
        $ids = $this->pdo->query('SELECT id FROM users WHERE is_demo = 1 ORDER BY id LIMIT ' . max(1, min(100, $limit)))
            ->fetchAll(PDO::FETCH_COLUMN);

        return $ids === [] ? 0 : $this->removeAll(array_map('intval', $ids));
    }

    /** @param list<int>|null $onlyIds */
    public function removeAll(?array $onlyIds = null): int
    {
        $rows = $this->pdo->query(
            'SELECT u.id, u.user_id, s.storage_key
             FROM users u
             JOIN storage_accounts s ON s.user_id = u.id
             WHERE u.is_demo = 1'
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($onlyIds !== null) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => in_array((int) $row['id'], $onlyIds, true)));
        }
        foreach ($rows as $row) {
            if (preg_match('/\AUCSD-(?:[A-Za-z0-9]{9}|[A-Za-z0-9]{12})-001\z/', (string) $row['storage_key']) !== 1) {
                throw new RuntimeException('Demo-user storage ownership validation failed; no accounts were removed.');
            }
        }
        foreach ($rows as $row) {
            $this->storage->removeForUser((string) $row['storage_key']);
        }

        if ($onlyIds !== null) {
            $delete = $this->pdo->prepare('DELETE FROM users WHERE is_demo = 1 AND id = :id');
            $removed = 0;
            foreach ($onlyIds as $id) {
                $delete->execute(['id' => $id]);
                $removed += $delete->rowCount();
            }
            (new FinancialLedgerService($this->pdo))->removeDemo();

            return $removed;
        }
        $delete = $this->pdo->prepare('DELETE FROM users WHERE is_demo = 1');
        $delete->execute();
        (new FinancialLedgerService($this->pdo))->removeDemo();

        return $delete->rowCount();
    }

    /**
     * @param array<string, true> $usedEmails
     * @return array{id: int}
     */
    private function createDemoAccount(array &$usedEmails, string $createdAt, int $createdSoFar): array
    {
        $first = self::FIRST_NAMES[random_int(0, count(self::FIRST_NAMES) - 1)];
        $last = self::LAST_NAMES[random_int(0, count(self::LAST_NAMES) - 1)];
        do {
            $local = match (random_int(1, 4)) {
                1 => strtolower($first . '.' . $last),
                2 => strtolower($first[0] . $last),
                3 => strtolower($first . $last[0]),
                default => strtolower($first . '_' . $last),
            } . random_int(1, 999);
            $email = $local . '@demo.invalid';
        } while (isset($usedEmails[$email]));
        $usedEmails[$email] = true;

        $user = null;
        try {
            $user = $this->registration->register($email, bin2hex(random_bytes(32)), $first, $last, true);
            $this->pdo->prepare('UPDATE users SET is_demo = 1, created_at = :created_at WHERE id = :id')
                ->execute(['id' => $user['id'], 'created_at' => $createdAt]);
        } catch (\Throwable $exception) {
            if ($user !== null) {
                $this->discardAccount((int) $user['id'], $createdSoFar);
            }
            throw new RuntimeException("Demo-user creation stopped after {$createdSoFar} accounts.", 0, $exception);
        }

        return ['id' => (int) $user['id']];
    }

    private function discardAccount(int $userId, int $createdSoFar): void
    {
        try {
            $storageAccount = $this->pdo->prepare('SELECT storage_key FROM storage_accounts WHERE user_id = :user_id');
            $storageAccount->execute(['user_id' => $userId]);
            $storageKey = $storageAccount->fetchColumn();
            if (is_string($storageKey) && $storageKey !== '') {
                $this->storage->removeForUser($storageKey);
            }
            $this->pdo->prepare('DELETE FROM users WHERE id = :id AND is_demo = 0')->execute(['id' => $userId]);
        } catch (\Throwable $cleanupException) {
            throw new RuntimeException(
                "Demo-user creation stopped after {$createdSoFar} accounts and cleanup failed.",
                0,
                $cleanupException
            );
        }
    }

    /** @param array<string, mixed> $plan */
    private function setMembership(int $userId, array $plan, string $status, string $createdAt): void
    {
        $isPaid = (int) $plan['price_cents'] > 0;
        $periodEnd = $isPaid ? gmdate('Y-m-d H:i:s', time() + random_int(1, 30) * 86400) : null;
        $this->pdo->prepare(
            'UPDATE memberships
             SET plan_key = :plan_key, status = :status, current_period_end = :period_end,
                 cancel_at_period_end = :cancel_at_period_end, created_at = :created_at, updated_at = :updated_at
             WHERE user_id = :user_id'
        )->execute([
            'plan_key' => $plan['plan_key'],
            'status' => $status,
            'period_end' => $periodEnd,
            'cancel_at_period_end' => $isPaid && random_int(1, 100) <= (int) (self::CANCEL_AT_PERIOD_END_CHANCE * 100) ? 1 : 0,
            'created_at' => $createdAt,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'user_id' => $userId,
        ]);
        (new MembershipPlanService($this->pdo))->synchronizeStorageQuota($userId, (int) $plan['storage_quota_bytes']);
        $this->pdo->prepare('UPDATE ai_budgets SET budget_tokens = :tokens, updated_at = :updated_at WHERE user_id = :user_id')
            ->execute(['tokens' => (int) $plan['ai_budget_tokens'], 'updated_at' => gmdate('Y-m-d H:i:s'), 'user_id' => $userId]);
    }

    /** Demo monthly membership payments from sign-up until today, so Financial has something to show. */
    private function recordDemoPayments(int $userId, array $plan, string $createdAt): void
    {
        $ledger = new FinancialLedgerService($this->pdo);
        $yearly = ($plan['billing_interval'] ?? 'month') === 'year';
        $time = (int) strtotime($createdAt . ' UTC');
        for ($n = 0; $time <= time() && $n < 24; $n++) {
            $ledger->record(
                'demo-membership:' . $userId . ':' . $n,
                'membership',
                'Host Member subscription (' . $plan['display_name'] . ', ' . ($yearly ? 'yearly' : 'monthly') . ')',
                $userId,
                null,
                (int) $plan['price_cents'],
                gmdate('Y-m-d H:i:s', $time),
                true
            );
            $time = (int) strtotime($yearly ? '+1 year' : '+1 month', $time);
        }
    }

    private function backdateTeam(int $hostUserId, string $createdAt): void
    {
        $this->pdo->prepare('UPDATE teams SET created_at = :created_at WHERE host_user_id = :host')
            ->execute(['created_at' => $createdAt, 'host' => $hostUserId]);
        $this->pdo->prepare(
            'UPDATE team_members SET joined_at = :joined_at
             WHERE user_id = :host AND team_id = (SELECT id FROM teams WHERE host_user_id = :host_again)'
        )->execute(['joined_at' => $createdAt, 'host' => $hostUserId, 'host_again' => $hostUserId]);
    }

    private function joinTeam(int $hostUserId, int $memberUserId, string $joinedAt): void
    {
        $team = $this->pdo->prepare('SELECT id FROM teams WHERE host_user_id = :host');
        $team->execute(['host' => $hostUserId]);
        $teamId = $team->fetchColumn();
        if ($teamId === false) {
            throw new RuntimeException('A demo host team could not be found.');
        }
        $this->pdo->prepare(
            'INSERT INTO team_members (team_id, user_id, role_key, joined_at) VALUES (:team_id, :user_id, :role, :joined_at)'
        )->execute(['team_id' => (int) $teamId, 'user_id' => $memberUserId, 'role' => 'member', 'joined_at' => $joinedAt]);
    }

    private function randomPastTime(int $maxDaysAgo, int $minDaysAgo): string
    {
        return gmdate('Y-m-d H:i:s', time() - random_int($minDaysAgo * 86400, $maxDaysAgo * 86400));
    }

    private function randomTimeAfter(string $start): string
    {
        $from = (int) strtotime($start . ' UTC');

        return gmdate('Y-m-d H:i:s', random_int(min($from, time()), time()));
    }
}
