<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Adds and removes demo AppZone apps for testing. Demo apps are marked by their launch address
 * (https://example.com/demo-apps/...), so they can always be found and removed without touching real apps.
 */
final class DemoAppService
{
    public const URL_PREFIX = 'https://example.com/demo-apps/';

    private const FIRST = ['Task', 'Budget', 'Focus', 'Pixel', 'Note', 'Cloud', 'Study', 'Recipe', 'Fit', 'Travel', 'Invoice', 'Habit',
        'Sketch', 'Sound', 'Photo', 'Code', 'Lead', 'Event', 'Garden', 'Pet', 'Market', 'Mind', 'Chat', 'Shift', 'Quiz', 'Story'];
    private const SECOND = ['Pilot', 'Buddy', 'Flow', 'Hub', 'Board', 'Desk', 'Tracker', 'Studio', 'Lab', 'Keeper', 'Planner', 'Box',
        'Mate', 'Wave', 'Craft', 'Spark', 'Nest', 'Base', 'Radar', 'Coach'];
    private const CATEGORIES = [
        'Productivity' => 'Plan your day, organize tasks, and keep projects moving.',
        'Finance' => 'Track spending, send invoices, and see where your money goes.',
        'Education' => 'Learn faster with flashcards, quizzes, and study plans.',
        'Health & Fitness' => 'Log workouts, build habits, and track your progress.',
        'Design' => 'Sketch ideas, edit images, and share designs with your team.',
        'Business' => 'Manage leads, schedule shifts, and run your small business.',
        'Lifestyle' => 'Recipes, travel plans, pets, and everyday life in one place.',
        'Developer Tools' => 'Snippets, notes, and quick tools for people who build software.',
    ];
    private const PRICES = [99, 199, 299, 499, 699, 999, 1499, 1999];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function count(): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM appzone_items WHERE launch_url LIKE :prefix');
        $statement->execute(['prefix' => self::URL_PREFIX . '%']);

        return (int) $statement->fetchColumn();
    }

    /** @return array{created: int, free: int, paid: int, premium: int, owned_by_demo_users: int} */
    public function create(int $amount = 50): array
    {
        if ($amount < 1 || $amount > 50) {
            throw new \InvalidArgumentException('Choose between 1 and 50 demo apps.');
        }
        $existingNames = array_flip($this->pdo->query('SELECT name FROM appzone_items')->fetchAll(PDO::FETCH_COLUMN));
        $demoUsers = array_map('intval', $this->pdo->query('SELECT id FROM users WHERE is_demo = 1')->fetchAll(PDO::FETCH_COLUMN));
        $categories = array_keys(self::CATEGORIES);
        $stats = ['created' => 0, 'free' => 0, 'paid' => 0, 'premium' => 0, 'owned_by_demo_users' => 0];

        $insert = $this->pdo->prepare(
            'INSERT INTO appzone_items
                (name, description, launch_url, image_path, price_cents, is_published, is_premium, owner_user_id,
                 view_count, purchase_count, created_at, updated_at)
             VALUES (:name, :description, :launch_url, :image_path, :price_cents, 1, :is_premium, :owner,
                 :views, :purchases, :created_at, :updated_at)'
        );
        $rate = $this->pdo->prepare(
            'INSERT INTO appzone_ratings (app_id, user_id, rating, created_at, updated_at) VALUES (:app, :user, :rating, :now, :now2)'
        );
        $install = $this->pdo->prepare('INSERT INTO appzone_installs (app_id, user_id, installed_at) VALUES (:app, :user, :at)');

        for ($tries = 0; $stats['created'] < $amount && $tries < $amount * 20; $tries++) {
            $name = self::FIRST[random_int(0, count(self::FIRST) - 1)] . ' ' . self::SECOND[random_int(0, count(self::SECOND) - 1)];
            if (isset($existingNames[$name])) {
                continue;
            }
            $existingNames[$name] = true;
            $category = $categories[random_int(0, count($categories) - 1)];
            $isFree = random_int(1, 100) <= 40;
            $price = $isFree ? 0 : self::PRICES[random_int(0, count(self::PRICES) - 1)];
            $isPremium = !$isFree && random_int(1, 100) <= 25 ? 1 : 0;
            $owner = $demoUsers !== [] && random_int(1, 100) <= 70 ? $demoUsers[random_int(0, count($demoUsers) - 1)] : null;
            $views = random_int(20, 5000);
            $purchases = $isFree ? 0 : random_int(0, (int) max(1, $views / 12));
            $createdAt = gmdate('Y-m-d H:i:s', time() - random_int(1, 150) * 86400 - random_int(0, 86399));

            $insert->execute([
                'name' => $name,
                'description' => $category . ' · ' . self::CATEGORIES[$category],
                'launch_url' => self::URL_PREFIX . strtolower(str_replace(' ', '-', $name)),
                'image_path' => '/assets/images/appzone/demo/demo-' . random_int(1, 12) . '.svg',
                'price_cents' => $price,
                'is_premium' => $isPremium,
                'owner' => $owner,
                'views' => $views,
                'purchases' => $purchases,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            $appId = (int) $this->pdo->lastInsertId();
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $appId = (int) $this->pdo->query("SELECT currval(pg_get_serial_sequence('appzone_items', 'id'))")->fetchColumn();
            }

            // A few ratings and installs from demo users, leaning positive like real app stores.
            if ($demoUsers !== []) {
                $raters = $demoUsers;
                shuffle($raters);
                foreach (array_slice($raters, 0, random_int(0, min(12, count($raters)))) as $raterId) {
                    $rating = [5, 5, 5, 4, 4, 4, 3, 2, 1][random_int(0, 8)];
                    $at = gmdate('Y-m-d H:i:s', random_int(strtotime($createdAt . ' UTC'), time()));
                    $rate->execute(['app' => $appId, 'user' => $raterId, 'rating' => $rating, 'now' => $at, 'now2' => $at]);
                    $install->execute(['app' => $appId, 'user' => $raterId, 'at' => $at]);
                }
            }

            // Demo sales of paid apps, spread from the app's launch until today (some older than 30 days, so payouts are due).
            if (!$isFree && $demoUsers !== []) {
                $ledger = new FinancialLedgerService($this->pdo);
                $start = (int) strtotime($createdAt . ' UTC');
                for ($sale = 0, $sales = random_int(1, 8); $sale < $sales; $sale++) {
                    $ledger->recordAppSale(
                        'demo-app:' . $appId . ':' . $sale,
                        $demoUsers[random_int(0, count($demoUsers) - 1)],
                        $appId,
                        $price,
                        gmdate('Y-m-d H:i:s', random_int($start, time())),
                        true
                    );
                }
            }

            $stats['created']++;
            $isFree ? $stats['free']++ : $stats['paid']++;
            $stats['premium'] += $isPremium;
            $stats['owned_by_demo_users'] += $owner !== null ? 1 : 0;
        }

        return $stats;
    }

    public function removeAll(): int
    {
        $delete = $this->pdo->prepare('DELETE FROM appzone_items WHERE launch_url LIKE :prefix');
        $delete->execute(['prefix' => self::URL_PREFIX . '%']);
        (new FinancialLedgerService($this->pdo))->removeDemo();

        return $delete->rowCount();
    }
}
