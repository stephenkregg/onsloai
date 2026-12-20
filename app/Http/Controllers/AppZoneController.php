<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\ApiSecretCipher;
use App\Services\AppPackageService;
use App\Services\IntegrationConfigService;
use App\Services\NavigationService;
use App\Services\StripeBillingService;
use App\Support\Csrf;
use PDO;
use RuntimeException;

final class AppZoneController
{
    private const NON_MARKETPLACE_TARGETS = ['/dashboard', '/settings', '/wordbase', '/spreadsheets', '/wordbase?view=notes'];

    /** Extra detail text for the built-in apps shown on the My Apps Details panel. */
    private const BUILT_IN_DETAILS = [
        'wordbase' => [
            'category' => 'Writing',
            'long' => [
                'Wordbase is your place to write. Draft documents, plans, letters and reports in a clean editor that saves as you go.',
                'Keep everything organized in folders, share with your team, and ask the Assistant to help you write, rewrite or summarize.',
            ],
            'features' => ['Clean, distraction-free editor', 'Auto-save while you type', 'Folders and sharing with your team', 'Assistant help for writing and editing'],
        ],
        'spreadsheets' => [
            'category' => 'Finance',
            'long' => [
                'Spreadsheets lets you build tables, budgets and trackers with formulas that do the math for you.',
                'Sort, total and compare your numbers, then share the sheet with your team so everyone works from the same figures.',
            ],
            'features' => ['Formulas and totals', 'Budgets, trackers and lists', 'Sorting and filtering', 'Share with your team'],
        ],
        'notes' => [
            'category' => 'Productivity',
            'long' => [
                'Notes is the quickest way to jot something down. Capture ideas, to-dos and reminders in seconds.',
                'Your notes live in Wordbase, so you can turn any note into a full document whenever you are ready.',
            ],
            'features' => ['Quick capture in seconds', 'Checklists and to-dos', 'Saved inside Wordbase', 'Find any note fast'],
        ],
        'developer' => [
            'category' => 'Developer Tools',
            'long' => [
                'ONSLO Developer lets you build and publish your own apps for AppZone.',
                'Upload your app, set a price, and get paid when people install it.',
            ],
            'features' => ['Build and upload apps', 'Set free or paid pricing', 'Track installs', 'Get paid for your apps'],
        ],
    ];

    /** Apps home: My Apps fills the big window; "Find a New App" opens AppZone. */
    public function myApps(): void
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        $installedApps = array_values(array_filter(
            (new NavigationService(app_db()))->myApps((int) $user['id']),
            static fn (array $app): bool => !empty($app['active'])
                && (in_array($app['key'], ['wordbase', 'spreadsheets', 'notes'], true)
                    || $app['key'] === 'developer'
                    || str_starts_with($app['key'], 'appzone-'))
        ));

        $details = $this->myAppDetails(array_map(
            static fn (array $app): int => (int) substr($app['key'], 8),
            array_filter($installedApps, static fn (array $app): bool => str_starts_with($app['key'], 'appzone-'))
        ));
        $builtInImages = ['wordbase' => 'wordbase.svg', 'spreadsheets' => 'spreadsheets.svg', 'notes' => 'notes.svg', 'developer' => 'developer.svg'];
        foreach ($installedApps as &$app) {
            $id = str_starts_with($app['key'], 'appzone-') ? (int) substr($app['key'], 8) : 0;
            $image = $details[$id]['image_path'] ?? null;
            $app['image'] = appzone_image_url($image, '/assets/images/appzone/' . ($builtInImages[$app['key']] ?? 'default.svg'));
            $developer = trim((string) ($details[$id]['developer'] ?? ''));
            $app['developer'] = $developer !== '' ? $developer : 'ONSLO AI';
            // Showcase numbers: fixed per app so they don't change on reload.
            $seed = crc32('onslo-myapps-' . $app['key']);
            $app['downloads'] = 1700 + ($seed % (899000 - 1700 + 1));
            $app['rating'] = (36 + (intdiv($seed, 7) % 14)) / 10;
            $app['ratingCount'] = 120 + (intdiv($seed, 13) % 9800);
            $description = (string) ($app['description'] ?? '');
            $category = self::BUILT_IN_DETAILS[$app['key']]['category'] ?? 'Productivity';
            if (str_contains($description, ' · ')) {
                [$category, $description] = array_map('trim', explode(' · ', $description, 2));
            }
            $app['category'] = $category;
            $app['summary'] = $description;
            $app['longDescription'] = self::BUILT_IN_DETAILS[$app['key']]['long']
                ?? [$description, 'Open it from My Apps any time, change its settings with the gear button, and turn it off in settings if you no longer need it. Your work stays saved in your ONSLO AI workspace.'];
            $app['features'] = self::BUILT_IN_DETAILS[$app['key']]['features']
                ?? ['Works inside your ONSLO AI workspace', 'Opens in one click from My Apps', 'Settings you control with the gear button'];
            $galleryKey = isset(self::BUILT_IN_DETAILS[$app['key']]) ? ($app['key'] === 'notes' ? 'notes' : $app['key']) : 'default';
            $app['gallery'] = [
                $app['image'],
                '/assets/images/appzone/gallery/' . $galleryKey . '-2.svg',
                '/assets/images/appzone/gallery/' . $galleryKey . '-3.svg',
            ];
            $app['version'] = (1 + ($seed % 3)) . '.' . (intdiv($seed, 3) % 10) . '.' . (intdiv($seed, 31) % 10);
            $app['size'] = number_format(2 + (intdiv($seed, 17) % 480) / 10, 1) . ' MB';
            $app['updated'] = date('M j, Y', strtotime('-' . (3 + intdiv($seed, 11) % 80) . ' days'));
        }
        unset($app);

        try {
            $featured = $this->apps((int) $user['id'], 'random', 1, '', 'premium')[0] ?? null;
        } catch (\Throwable) {
            $featured = null;
        }

        render('apps/my-apps', [
            'title' => 'My Apps',
            'user' => $user,
            'myApps' => $installedApps,
            'installedApps' => $installedApps,
            'featuredApp' => $featured,
        ]);
    }

    /** @param list<int> $ids @return array<int, array{image_path: ?string, developer: string}> */
    private function myAppDetails(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        try {
            $statement = app_db()->prepare(
                "SELECT i.id, i.image_path, u.first_name, u.last_name
                 FROM appzone_items i LEFT JOIN users u ON u.id = i.owner_user_id WHERE i.id IN ($marks)"
            );
            $statement->execute($ids);
        } catch (\PDOException) {
            try {
                $statement = app_db()->prepare("SELECT id, image_path, NULL AS first_name, NULL AS last_name FROM appzone_items WHERE id IN ($marks)");
                $statement->execute($ids);
            } catch (\PDOException) {
                return [];
            }
        }
        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[(int) $row['id']] = [
                'image_path' => $row['image_path'] !== null ? (string) $row['image_path'] : null,
                'developer' => trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '')),
            ];
        }

        return $rows;
    }

    public function index(): void
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        $sortInput = $_GET['sort'] ?? 'top';
        $sort = is_string($sortInput) ? $sortInput : 'top';
        $searchInput = $_GET['q'] ?? '';
        $search = is_string($searchInput) ? mb_substr(trim($searchInput), 0, 100) : '';
        $priceInput = $_GET['price'] ?? 'all';
        $priceFilter = is_string($priceInput) && in_array($priceInput, ['all', 'free', 'paid'], true) ? $priceInput : 'all';
        $apps = $this->apps($user['id'], $sort, 0, $search, $priceFilter);
        $catalogTotal = count($apps);
        $catalogPerPage = 12;
        $catalogPages = max(1, (int) ceil($catalogTotal / $catalogPerPage));
        $pageInput = $_GET['page'] ?? '1';
        $catalogPage = is_string($pageInput) && ctype_digit($pageInput) ? (int) $pageInput : 1;
        $catalogPage = min(max(1, $catalogPage), $catalogPages);
        $apps = array_slice($apps, ($catalogPage - 1) * $catalogPerPage, $catalogPerPage);
        $premiumApps = $this->apps($user['id'], 'random', 2, '', 'premium');
        $topItems = $this->apps($user['id'], 'top', 4);
        $mostViewed = $this->apps($user['id'], 'viewed', 4);
        $mostPurchased = $this->apps($user['id'], 'purchased', 4);
        $installedApps = array_values(array_filter(
            (new NavigationService(app_db()))->myApps((int) $user['id']),
            static fn (array $app): bool => in_array($app['key'], ['wordbase', 'spreadsheets', 'notes'], true)
                || $app['key'] === 'developer'
                || str_starts_with($app['key'], 'appzone-')
        ));

        render('appzone/index', [
            'title' => 'AppZone',
            'user' => $user,
            'apps' => $apps,
            'premiumApps' => $premiumApps,
            'topItems' => $topItems,
            'mostViewed' => $mostViewed,
            'mostPurchased' => $mostPurchased,
            'installedApps' => $installedApps,
            'catalogTotal' => $catalogTotal,
            'catalogPage' => $catalogPage,
            'catalogPages' => $catalogPages,
            'sort' => $sort,
            'search' => $search,
            'priceFilter' => $priceFilter,
            'checkoutState' => is_string($_GET['checkout'] ?? null) ? $_GET['checkout'] : '',
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function open(): void
    {
        $user = $this->requireWorkspaceUser();
        $appId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if ($appId === false || $appId < 1) {
            set_flash_message('error', 'That AppZone item is not available.');
            redirect('/appzone');
        }

        $pdo = app_db();
        $item = $pdo->prepare('SELECT launch_url, price_cents FROM appzone_items WHERE id = :id AND is_published = 1');
        $item->execute(['id' => $appId]);
        $row = $item->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !$this->isAppLaunchUrl((string) $row['launch_url'])) {
            set_flash_message('error', 'That app is unavailable or requires checkout.');
            redirect('/appzone');
        }

        $launchUrl = trim((string) ($row['launch_url'] ?? ''));
        if (!$this->isValidLaunchUrl($launchUrl)) {
            set_flash_message('error', 'That app is unavailable or requires checkout.');
            redirect('/appzone');
        }

        $price = (int) ($row['price_cents'] ?? 0);
        if ($price !== 0 && !$this->userHasInstalled($pdo, $appId, (int) $user['id'])) {
            set_flash_message('error', 'An active AppZone subscription or existing purchase is required to open this item.');
            redirect('/appzone');
        }

        $view = $pdo->prepare('UPDATE appzone_items SET view_count = view_count + 1 WHERE id = :id');
        $view->execute(['id' => $appId]);
        redirect((string) $row['launch_url']);
    }

    public function rate(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $appId = filter_var($_POST['app_id'] ?? null, FILTER_VALIDATE_INT);
        $rating = filter_var($_POST['rating'] ?? null, FILTER_VALIDATE_INT);
        if ($appId === false || $rating === false || $appId < 1 || $rating < 1 || $rating > 5) {
            set_flash_message('error', 'Choose a rating from one to five stars.');
            redirect('/appzone');
        }

        $pdo = app_db();
        $item = $pdo->prepare('SELECT launch_url FROM appzone_items WHERE id = :id AND is_published = 1');
        $item->execute(['id' => $appId]);
        $launchUrl = $item->fetchColumn();
        if (!is_string($launchUrl) || !$this->isAppLaunchUrl($launchUrl)) {
            set_flash_message('error', 'That AppZone item is not available.');
            redirect('/appzone');
        }

        $now = gmdate('Y-m-d H:i:s');
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            $statement = $pdo->prepare(
                'INSERT INTO appzone_ratings (app_id, user_id, rating, created_at, updated_at)
                 VALUES (:app_id, :user_id, :rating, :created_at, :updated_at)
                 ON CONFLICT (app_id, user_id) DO UPDATE SET rating = excluded.rating, updated_at = excluded.updated_at'
            );
        } else {
            $statement = $pdo->prepare(
                'INSERT INTO appzone_ratings (app_id, user_id, rating, created_at, updated_at)
                 VALUES (:app_id, :user_id, :rating, :created_at, :updated_at)
                 ON DUPLICATE KEY UPDATE rating = VALUES(rating), updated_at = VALUES(updated_at)'
            );
        }
        $statement->execute([
            'app_id' => $appId,
            'user_id' => $user['id'],
            'rating' => $rating,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        set_flash_message('success', 'Your rating was saved.');
        redirect('/appzone');
    }

    public function install(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $appId = filter_var($_POST['app_id'] ?? null, FILTER_VALIDATE_INT);
        if ($appId === false || $appId < 1) {
            set_flash_message('error', 'That AppZone item is not available.');
            redirect('/appzone');
        }

        $pdo = app_db();
        $item = $pdo->prepare('SELECT price_cents, launch_url FROM appzone_items WHERE id = :id AND is_published = 1');
        $item->execute(['id' => $appId]);
        $itemRow = $item->fetch(PDO::FETCH_ASSOC);
        if ($itemRow === false || !$this->isAppLaunchUrl((string) $itemRow['launch_url'])) {
            set_flash_message('error', 'That AppZone item is not available.');
            redirect('/appzone');
        }
        $price = $itemRow['price_cents'];
        if ((int) $price !== 0) {
            set_flash_message('error', 'Paid items must be purchased through Stripe Checkout.');
            redirect('/appzone');
        }
        if ((string) $itemRow['launch_url'] === '/developer' && (new \App\Services\RoleService($pdo))->developerApprovalRequired()
            && !$user['is_admin'] && !(new \App\Services\RoleService($pdo))->has((int) $user['id'], \App\Services\RoleService::DEVELOPER)) {
            set_flash_message('error', 'ONSLO Developer is for Authorized Developers. Ask ONSLO support to approve your account.');
            redirect('/appzone');
        }
        if (!\App\Auth\Gate::allows($user, 'plan.feature', 'free_app_downloads')) {
            set_flash_message('error', 'Your plan does not include app downloads. Upgrade on the Billing page to add apps.');
            redirect('/appzone');
        }

        $now = gmdate('Y-m-d H:i:s');
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            $install = $pdo->prepare(
                'INSERT INTO appzone_installs (app_id, user_id, installed_at)
                 VALUES (:app_id, :user_id, :installed_at) ON CONFLICT (app_id, user_id) DO NOTHING'
            );
        } else {
            $install = $pdo->prepare(
                'INSERT IGNORE INTO appzone_installs (app_id, user_id, installed_at)
                 VALUES (:app_id, :user_id, :installed_at)'
            );
        }
        $install->execute(['app_id' => $appId, 'user_id' => $user['id'], 'installed_at' => $now]);
        if ($install->rowCount() > 0) {
            AppPackageService::addMenuLinkAfterInstall($pdo, (int) $user['id'], (int) $appId);
        }
        set_flash_message('success', 'Free app added to your workspace.');
        redirect('/appzone');
    }

    public function purchase(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $appId = filter_var($_POST['app_id'] ?? null, FILTER_VALIDATE_INT);
        if ($appId === false || $appId < 1) {
            set_flash_message('error', 'That AppZone item is not available.');
            redirect('/appzone');
        }

        $item = app_db()->prepare('SELECT launch_url FROM appzone_items WHERE id = :id AND is_published = 1');
        $item->execute(['id' => $appId]);
        $launchUrl = $item->fetchColumn();
        if (!is_string($launchUrl) || !$this->isAppLaunchUrl($launchUrl)) {
            set_flash_message('error', 'That AppZone item is not available.');
            redirect('/appzone');
        }

        if (!\App\Auth\Gate::allows($user, 'plan.feature', 'paid_app_downloads')) {
            set_flash_message('error', 'Your plan does not include paid app downloads. Upgrade on the Billing page to buy apps.');
            redirect('/appzone');
        }

        try {
            $checkoutUrl = $this->billingService()->createAppZoneCheckoutSession(
                (int) $user['id'],
                (string) $user['email'],
                (string) ($user['first_name'] . ' ' . $user['last_name']),
                $appId
            );
            redirect($checkoutUrl);
        } catch (RuntimeException|\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/appzone');
        }
    }

    public function admin(): void
    {
        $admin = $this->requireAdmin();
        if ($admin === null) {
            return;
        }
        $statement = app_db()->query(
            'SELECT i.id, i.name, i.description, i.launch_url, i.image_path, i.price_cents, i.is_published,
                    i.view_count, i.purchase_count,
                    (SELECT COUNT(*) FROM appzone_installs x WHERE x.app_id = i.id) AS install_count,
                    (SELECT COUNT(*) FROM appzone_ratings r WHERE r.app_id = i.id) AS rating_count
             FROM appzone_items i ORDER BY i.created_at DESC, i.id DESC'
        );
        render('admin/appzone', [
            'title' => 'AppZone catalog',
            'user' => $admin,
            'items' => $statement->fetchAll(PDO::FETCH_ASSOC),
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function create(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }

        $nameInput = $_POST['name'] ?? '';
        $descriptionInput = $_POST['description'] ?? '';
        $launchUrlInput = $_POST['launch_url'] ?? '';
        $imagePathInput = $_POST['image_path'] ?? '';
        $priceValue = $_POST['price'] ?? '0';
        if (!is_string($nameInput) || !is_string($descriptionInput) || !is_string($launchUrlInput)
            || !is_string($imagePathInput) || !is_string($priceValue)) {
            set_flash_message('error', 'Enter a name, valid destination, optional local SVG image, and price from $0 to $99,999.99.');
            redirect('/admin/appzone');
        }
        $name = trim($nameInput);
        $description = trim($descriptionInput);
        $launchUrl = trim($launchUrlInput);
        $imagePath = trim($imagePathInput);
        $priceInput = trim($priceValue);
        $price = preg_match('/\A\d{1,5}(?:\.\d{1,2})?\z/', $priceInput) ? (int) round((float) $priceInput * 100) : false;
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || mb_strlen($description) > 2000
            || !$this->isValidLaunchUrl($launchUrl) || !$this->isAppLaunchUrl($launchUrl)
            || !$this->isValidImagePath($imagePath) || $price === false) {
            set_flash_message('error', 'Enter a name, valid destination, optional local SVG image, and price from $0 to $99,999.99.');
            redirect('/admin/appzone');
        }

        $now = gmdate('Y-m-d H:i:s');
        $statement = app_db()->prepare(
            'INSERT INTO appzone_items (name, description, launch_url, image_path, price_cents, is_published, created_at, updated_at)
             VALUES (:name, :description, :launch_url, :image_path, :price_cents, :is_published, :created_at, :updated_at)'
        );
        $statement->execute([
            'name' => $name,
            'description' => $description,
            'launch_url' => $launchUrl,
            'image_path' => $imagePath === '' ? null : $imagePath,
            'price_cents' => $price,
            'is_published' => isset($_POST['is_published']) ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        set_flash_message('success', 'AppZone item created.');
        redirect('/admin/appzone');
    }

    public function togglePublished(): void
    {
        if ($this->requireAdmin() === null || !$this->validateCsrf()) {
            return;
        }

        $appId = filter_var($_POST['app_id'] ?? null, FILTER_VALIDATE_INT);
        if ($appId === false || $appId < 1) {
            set_flash_message('error', 'Choose a valid AppZone item.');
            redirect('/admin/appzone');
        }
        $statement = app_db()->prepare(
            'UPDATE appzone_items SET is_published = CASE WHEN is_published = 1 THEN 0 ELSE 1 END,
             updated_at = :updated_at WHERE id = :id'
        );
        $statement->execute(['updated_at' => gmdate('Y-m-d H:i:s'), 'id' => $appId]);
        if ($statement->rowCount() === 0) {
            set_flash_message('error', 'AppZone item was not found.');
        } else {
            set_flash_message('success', 'AppZone item visibility updated.');
        }
        redirect('/admin/appzone');
    }

    /** @return list<array<string, mixed>> */
    private function apps(int $userId, string $sort, int $limit = 0, string $search = '', string $priceFilter = 'all'): array
    {
        $orders = [
            'top' => 'avg_rating DESC, rating_count DESC, name ASC',
            'viewed' => 'view_count DESC, name ASC',
            'purchased' => 'purchase_count DESC, name ASC',
            'price-low' => 'price_cents ASC, name ASC',
            'price-high' => 'price_cents DESC, name ASC',
            'name' => 'name ASC',
            'random' => $this->randomOrderBy(),
        ];
        $order = $orders[$sort] ?? $orders['top'];
        $limitSql = $limit > 0 ? ' LIMIT ' . min($limit, 20) : '';
        $where = ["i.is_published = 1", "i.launch_url NOT IN ('/dashboard', '/settings', '/wordbase', '/spreadsheets', '/wordbase?view=notes')"];
        $params = ['rating_user_id' => $userId, 'install_user_id' => $userId];
        if ($search !== '') {
            $where[] = '(i.name LIKE :search_name OR i.description LIKE :search_description)';
            $params['search_name'] = '%' . $search . '%';
            $params['search_description'] = '%' . $search . '%';
        }
        if ($priceFilter === 'free') {
            $where[] = 'i.price_cents = 0';
        } elseif ($priceFilter === 'paid') {
            $where[] = 'i.price_cents > 0';
        } elseif ($priceFilter === 'premium') {
            $where[] = 'i.is_premium = TRUE';
        }
        $statement = app_db()->prepare(
            'SELECT i.id, i.name, i.description, i.launch_url, i.image_path, i.price_cents, i.view_count, i.purchase_count, i.is_premium,
                    (SELECT COUNT(*) FROM appzone_installs x WHERE x.app_id = i.id) AS install_count,
                    COALESCE((SELECT AVG(r.rating) FROM appzone_ratings r WHERE r.app_id = i.id), 0) AS avg_rating,
                    (SELECT COUNT(*) FROM appzone_ratings r WHERE r.app_id = i.id) AS rating_count,
                    COALESCE((SELECT r.rating FROM appzone_ratings r WHERE r.app_id = i.id AND r.user_id = :rating_user_id), 0) AS user_rating,
                    (SELECT COUNT(*) FROM appzone_installs x WHERE x.app_id = i.id AND x.user_id = :install_user_id) AS installed
             FROM appzone_items i WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $order . $limitSql
        );
        $statement->execute($params);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function randomOrderBy(): string
    {
        return match (app_db()->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => 'RAND()',
            'sqlite', 'pgsql' => 'RANDOM()',
            default => throw new RuntimeException('The configured database driver does not support AppZone sorting.'),
        };
    }

    private function userHasInstalled(PDO $pdo, int $appId, int $userId): bool
    {
        $statement = $pdo->prepare('SELECT 1 FROM appzone_installs WHERE app_id = :app_id AND user_id = :user_id LIMIT 1');
        $statement->execute(['app_id' => $appId, 'user_id' => $userId]);

        return $statement->fetchColumn() !== false;
    }

    private function isValidLaunchUrl(string $launchUrl): bool
    {
        $trimmed = trim($launchUrl);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1 || str_contains($trimmed, ' ')) {
            return false;
        }

        if (str_starts_with($trimmed, '/')) {
            return !str_starts_with($trimmed, '//')
                && preg_match('/\A\/[^\s<>"\']*\z/', $trimmed) === 1
                && preg_match('/(?:^|\/)\.\.(?:\/|$)/', $trimmed) !== 1;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = parse_url($trimmed, PHP_URL_HOST);

        return is_string($host) && $host !== '' && filter_var($trimmed, FILTER_VALIDATE_URL) !== false;
    }

    private function isValidImagePath(string $imagePath): bool
    {
        if ($imagePath === '') {
            return true;
        }
        if (preg_match('#\A/assets/images/appzone/[A-Za-z0-9][A-Za-z0-9._/-]*\.svg\z#', $imagePath) !== 1
            || preg_match('#(?:^|/)\.\.(?:/|$)#', $imagePath) === 1) {
            return false;
        }

        return is_file(dirname(__DIR__, 3) . '/public' . $imagePath);
    }

    /** My Apps → Upload App: install an .app file just for this user (private, not listed in AppZone). */
    public function uploadPrivateApp(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $upload = $_FILES['package'] ?? null;
        if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
            $tooBig = is_array($upload) && in_array($upload['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            set_flash_message('error', $tooBig ? 'That .app file is bigger than this server accepts (' . ini_get('upload_max_filesize') . ').' : 'Choose an .app file to upload.');
            redirect('/apps');
        }
        try {
            $result = (new AppPackageService(app_db(), dirname(__DIR__, 3)))
                ->install((int) $user['id'], (string) $upload['tmp_name'], (string) ($upload['name'] ?? 'app.app'), true);
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', 'App not installed: ' . $exception->getMessage());
            redirect('/apps');
        } catch (\PDOException) {
            set_flash_message('error', 'Uploading apps needs a database update first (Super Admin → Terminal → migrate).');
            redirect('/apps');
        } catch (\Throwable $exception) {
            error_log('Private app upload failed: ' . $exception->getMessage());
            set_flash_message('error', 'The app could not be installed right now. Try again.');
            redirect('/apps');
        }
        set_flash_message('success', ($result['updated'] ? 'Updated ' : 'Installed ') . $result['name'] . ' v' . $result['version'] . '. Only you can see it.');
        redirect('/apps');
    }

    /** Open an uploaded .app in window 1 (big window), 2 (with the narrow My Apps window) or 3 (full screen). */
    public function openPackage(): void
    {
        $user = $this->requireWorkspaceUser();
        $appId = filter_var($_GET['app'] ?? '', FILTER_VALIDATE_INT);
        $pdo = app_db();
        $packages = new AppPackageService($pdo, dirname(__DIR__, 3));
        $package = $appId === false || $appId === null ? null : $packages->packageForApp((int) $appId);
        if ($package === null || !$this->canRunPackage($pdo, (int) $user['id'], (bool) $user['is_admin'], $package)) {
            set_flash_message('error', 'Install this app from AppZone to open it.');
            redirect('/appzone');
        }
        $item = $pdo->prepare('SELECT name FROM appzone_items WHERE id = :id');
        $item->execute(['id' => $package['app_id']]);
        render('appzone/open', [
            'title' => (string) $item->fetchColumn(),
            'user' => $user,
            'package' => $package,
            'appWindowMode' => (int) $package['window_mode'],
            'runUrl' => '/appzone/run/' . (int) $package['app_id'] . '/' . self::runToken((int) $package['app_id'], (int) $user['id']) . '/'
                . implode('/', array_map('rawurlencode', explode('/', (string) $package['entry_path']))),
        ]);
    }

    /** Serve one file of an uploaded app, sandboxed: /appzone/run/<app id>/<token>/<path>. */
    public function runPackageFile(string $rest): void
    {
        $parts = explode('/', $rest, 3);
        $notFound = static function (): void {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Not found';
        };
        if (count($parts) < 3 || !ctype_digit($parts[0])) {
            $notFound();
            return;
        }
        [$appId, $token, $relative] = [(int) $parts[0], $parts[1], rawurldecode($parts[2])];
        $userId = self::checkRunToken($appId, $token);
        $pdo = app_db();
        $packages = new AppPackageService($pdo, dirname(__DIR__, 3));
        $package = $userId === null ? null : $packages->packageForApp($appId);
        if ($package === null) {
            $notFound();
            return;
        }
        $owner = $pdo->prepare("SELECT CASE WHEN role_key = 'super_admin' THEN 1 ELSE 0 END FROM admin_users WHERE user_id = :id");
        $owner->execute(['id' => $userId]);
        if (!$this->canRunPackage($pdo, $userId, (bool) $owner->fetchColumn(), $package)) {
            $notFound();
            return;
        }
        $file = $packages->packageFile((string) $package['package_name'], $relative === '' ? (string) $package['entry_path'] : $relative);
        $base = strtolower(basename($relative));
        if ($file === null || in_array($base, ['appzone.json'], true)) {
            $notFound();
            return;
        }
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $type = AppPackageService::SERVE_TYPES[$extension] ?? 'application/octet-stream';
        header_remove('X-Frame-Options');
        header('X-Frame-Options: SAMEORIGIN');
        // The sandbox gives the app its own blank origin: it cannot read ONSLO AI cookies, pages or data.
        header("Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups allow-modals allow-downloads; default-src 'self' data: blob:; script-src 'self' 'unsafe-inline' 'unsafe-eval' blob:; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; media-src 'self' data: blob: https:; font-src 'self' data: https:; connect-src https:; frame-src https:; form-action https:; base-uri 'self'; frame-ancestors 'self'");
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=300');
        header('Referrer-Policy: no-referrer');
        if ($type === 'application/octet-stream') {
            header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($file)) . '"');
        }
        header('Content-Length: ' . (string) filesize($file));
        readfile($file);
    }

    /** README, Terms of Service or Privacy Policy of an uploaded app. */
    public function packageDocument(): void
    {
        $user = $this->requireWorkspaceUser();
        $appId = filter_var($_GET['app'] ?? '', FILTER_VALIDATE_INT);
        $doc = is_string($_GET['doc'] ?? null) ? (string) $_GET['doc'] : 'readme';
        $pdo = app_db();
        $packages = new AppPackageService($pdo, dirname(__DIR__, 3));
        $package = $appId === false || $appId === null ? null : $packages->packageForApp((int) $appId);
        $column = ['readme' => 'documentation_path', 'terms' => 'terms_path', 'privacy' => 'privacy_path'][$doc] ?? null;
        $file = $package !== null && $column !== null ? $packages->packageFile((string) $package['package_name'], (string) $package[$column]) : null;
        if ($file === null) {
            render('error', ['title' => 'Not found', 'message' => 'That document is not available.'], 404);
            return;
        }
        $item = $pdo->prepare('SELECT name FROM appzone_items WHERE id = :id');
        $item->execute(['id' => $package['app_id']]);
        $packageAppName = (string) $item->fetchColumn();
        $titles = ['readme' => 'Documentation', 'terms' => 'Terms of Service', 'privacy' => 'Privacy Policy'];
        render('appzone/document', [
            'title' => $titles[$doc] . ' · ' . $packageAppName,
            'user' => $user,
            'packageAppName' => $packageAppName,
            'docTitle' => $titles[$doc],
            'package' => $package,
            'bodyHtml' => DeveloperController::markdownToHtml(mb_substr((string) file_get_contents($file, false, null, 0, 300000), 0, 300000)),
        ]);
    }

    private function canRunPackage(PDO $pdo, int $userId, bool $isAdmin, array $package): bool
    {
        if ($isAdmin || (int) ($package['owner_user_id'] ?? 0) === $userId) {
            return true;
        }
        $installed = $pdo->prepare('SELECT 1 FROM appzone_installs WHERE app_id = :app_id AND user_id = :user_id');
        $installed->execute(['app_id' => $package['app_id'], 'user_id' => $userId]);

        return $installed->fetchColumn() !== false;
    }

    /** A signed, per-person token in the app's address (valid for about a day) so sandboxed files load without cookies. */
    public static function runToken(int $appId, int $userId, ?int $day = null): string
    {
        $day ??= intdiv(time(), 86400);
        $signature = substr(hash_hmac('sha256', 'appzone-run|' . $appId . '|' . $userId . '|' . $day, self::runKey()), 0, 32);

        return $userId . '-' . $day . '-' . $signature;
    }

    private static function checkRunToken(int $appId, string $token): ?int
    {
        if (preg_match('/\A(\d+)-(\d+)-([a-f0-9]{32})\z/', $token, $match) !== 1) {
            return null;
        }
        $today = intdiv(time(), 86400);
        $day = (int) $match[2];
        if ($day < $today - 1 || $day > $today) {
            return null;
        }

        return hash_equals(self::runToken($appId, (int) $match[1], $day), $token) ? (int) $match[1] : null;
    }

    private static function runKey(): string
    {
        $key = \App\Support\Env::get('APP_KEY', '');
        if ($key === '') {
            throw new RuntimeException('APP_KEY is required to open AppZone apps.');
        }

        return $key;
    }

    private function isAppLaunchUrl(string $launchUrl): bool
    {
        return !in_array($launchUrl, self::NON_MARKETPLACE_TARGETS, true);
    }

    private function billingService(): StripeBillingService
    {
        $pdo = app_db();

        return new StripeBillingService($pdo, new IntegrationConfigService($pdo, new ApiSecretCipher()));
    }

    private function requireWorkspaceUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        return $user;
    }

    private function requireAdmin(): ?array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }
        if (!$user['is_admin']) {
            render('error', [
                'title' => 'Access denied',
                'message' => 'This area is restricted to Super Admin accounts.',
            ], 403);
            return null;
        }

        return $user;
    }

    private function validateCsrf(): bool
    {
        $token = $_POST['_token'] ?? null;
        if (Csrf::isValid(is_string($token) ? $token : null)) {
            return true;
        }
        render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);

        return false;
    }
}
