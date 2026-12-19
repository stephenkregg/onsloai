<?php
$requestPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/appzone'), PHP_URL_PATH);
$catalogAction = $requestPath === '/apps' ? '/apps' : '/appzone';
$activeTab = $priceFilter === 'free' ? 'free' : ($priceFilter === 'paid' ? 'paid' : ($sort === 'viewed' ? 'top-charts' : 'for-you'));
$catalogTabs = [
    ['key' => 'for-you', 'label' => 'For you', 'sort' => 'top', 'price' => 'all'],
    ['key' => 'top-charts', 'label' => 'Top charts', 'sort' => 'viewed', 'price' => 'all'],
    ['key' => 'free', 'label' => 'Free', 'sort' => 'top', 'price' => 'free'],
    ['key' => 'paid', 'label' => 'Paid', 'sort' => 'top', 'price' => 'paid'],
];
$tabHref = static fn (array $tab): string => $catalogAction . '?' . http_build_query(array_filter([
    'q' => $search,
    'sort' => $tab['sort'],
    'price' => $tab['price'],
], static fn ($value): bool => $value !== ''));
?>
<header class="appzone-store-header">
    <div class="appzone-store-identity">
        <?= icon_tile('appzone', 'lg') ?>
        <div>
            <h1>AppZone</h1>
            <p>Find apps to make your workspace your own.</p>
        </div>
    </div>
    <form class="appzone-search-form" method="get" action="<?= e($catalogAction) ?>" role="search">
        <label class="sr-only" for="appzone-search">Search apps</label>
        <?= icon_svg('search', 'appzone-search-icon') ?>
        <input id="appzone-search" type="search" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="Search apps and tools">
        <input type="hidden" name="price" value="<?= e($priceFilter) ?>">
        <input type="hidden" name="sort" value="<?= e($sort) ?>">
        <button type="submit">Search</button>
    </form>
</header>

<nav class="appzone-category-tabs" aria-label="AppZone categories">
    <?php foreach ($catalogTabs as $tab): ?>
        <a href="<?= e($tabHref($tab)) ?>" <?= $activeTab === $tab['key'] ? 'aria-current="page"' : '' ?>><?= e($tab['label']) ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>
<?php if ($checkoutState === 'success'): ?>
    <div class="admin-alert" role="status">Subscription submitted. Your app will appear in your workspace after Stripe confirms the subscription.</div>
<?php elseif ($checkoutState === 'cancel'): ?>
    <div class="admin-alert" role="status">Checkout was canceled. No subscription was created.</div>
<?php endif; ?>

<?php
$hasPurchases = count(array_filter($mostPurchased, static fn (array $item): bool => (int) $item['purchase_count'] > 0)) > 0;
$topItems = array_values(array_filter($topItems, static fn (array $item): bool => (int) $item['rating_count'] > 0));
?>
<?php if ($search === '' && $priceFilter === 'all'): ?>
    <section class="appzone-featured" aria-label="Featured app lists">
        <?php foreach ([
            ['title' => 'Premium Apps', 'items' => $premiumApps, 'key' => 'premium'],
            ['title' => 'Top Items', 'items' => $topItems, 'key' => 'top'],
            ['title' => 'Most Viewed', 'items' => $mostViewed, 'key' => 'viewed'],
            ['title' => 'Most purchased', 'items' => $mostPurchased, 'key' => 'purchased'],
        ] as $section): ?>
            <?php $sectionPrice = $section['key'] === 'premium' ? 'paid' : $priceFilter; ?>
            <div class="<?= $section['key'] === 'premium' ? 'appzone-premium-section' : '' ?>">
                <div class="appzone-section-heading">
                    <div><p class="eyebrow"><?= $section['key'] === 'premium' ? 'FEATURED' : 'DISCOVER' ?></p><h2><?= e($section['title']) ?></h2></div>
                    <a class="text-link" href="<?= e($catalogAction . '?' . http_build_query(['sort' => $section['key'] === 'premium' ? 'viewed' : $section['key'], 'price' => $sectionPrice, 'q' => $search])) ?>#all-items">View all <span aria-hidden="true">→</span></a>
                </div>
                <?php if ($section['key'] === 'premium'): ?>
                    <p class="appzone-premium-intro">Powerful tools to take your workspace further. Subscribe to the apps that fit your team.</p>
                <?php endif; ?>
                <?php if ($section['items'] === [] || ($section['key'] === 'purchased' && !$hasPurchases)): ?>
                    <p class="appzone-empty-note"><?php
                        if ($section['key'] === 'premium') {
                            echo 'Premium apps will be featured here.';
                        } elseif ($section['key'] === 'purchased') {
                            echo 'Purchase rankings will appear as users subscribe to apps.';
                        } elseif ($section['key'] === 'top' && $apps !== []) {
                            echo 'Top rankings will appear after users rate published apps.';
                        } else {
                            echo 'No published apps yet. Check back soon.';
                        }
                    ?></p>
                <?php else: ?>
                    <div class="appzone-grid appzone-featured-grid <?= $section['key'] === 'premium' ? 'appzone-premium-grid' : '' ?>">
                        <?php foreach ($section['items'] as $item): ?>
                            <?php $sectionKey = $section['key']; require __DIR__ . '/item-card.php'; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<section class="appzone-all" id="all-items">
    <div class="appzone-section-heading">
        <div>
            <p class="eyebrow">APP COLLECTION</p>
            <h2><?= $search === '' ? 'Browse apps' : 'Search results' ?></h2>
            <p class="appzone-results-copy"><?= (int) $catalogTotal ?> <?= (int) $catalogTotal === 1 ? 'app' : 'apps' ?> available<?= $catalogPages > 1 ? ' · Page ' . (int) $catalogPage . ' of ' . (int) $catalogPages : '' ?></p>
        </div>
        <form class="appzone-filter-controls" method="get" action="<?= e($catalogAction) ?>">
            <input type="hidden" name="q" value="<?= e($search) ?>">
            <label class="sr-only" for="appzone-price">Filter by price</label>
            <select id="appzone-price" name="price">
                <option value="all" <?= $priceFilter === 'all' ? 'selected' : '' ?>>All prices</option>
                <option value="free" <?= $priceFilter === 'free' ? 'selected' : '' ?>>Free</option>
                <option value="paid" <?= $priceFilter === 'paid' ? 'selected' : '' ?>>Paid</option>
            </select>
            <label class="sr-only" for="appzone-sort">Sort apps</label>
            <select id="appzone-sort" name="sort">
                <?php foreach (['top' => 'Recommended', 'viewed' => 'Most viewed', 'purchased' => 'Most purchased', 'price-low' => 'Price: low to high', 'price-high' => 'Price: high to low', 'name' => 'Name'] as $sortKey => $sortLabel): ?>
                    <option value="<?= e($sortKey) ?>" <?= $sort === $sortKey ? 'selected' : '' ?>><?= e($sortLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="appzone-filter-button" type="submit">Apply</button>
        </form>
    </div>
    <?php if ($apps === []): ?>
        <section class="appzone-empty">
            <?= icon_tile('search', 'lg') ?>
            <h2>No apps found</h2>
            <p>Try another search or choose a different price filter.</p>
        </section>
    <?php else: ?>
        <div class="appzone-results-grid">
            <?php foreach ($apps as $item): ?>
                <?php $sectionKey = 'results'; require __DIR__ . '/item-card.php'; ?>
            <?php endforeach; ?>
        </div>
        <?php if ($catalogPages > 1): ?>
            <?php
            $pageHref = static fn (int $page): string => '/appzone?' . http_build_query(array_filter([
                'q' => $search, 'price' => $priceFilter !== 'all' ? $priceFilter : '', 'sort' => $sort !== 'top' ? $sort : '', 'page' => $page > 1 ? (string) $page : '',
            ], static fn (string $v): bool => $v !== '')) . '#all-items';
            ?>
            <nav class="appzone-pager" aria-label="App pages">
                <?php if ($catalogPage > 1): ?>
                    <a class="appzone-pager-button" href="<?= e($pageHref($catalogPage - 1)) ?>" rel="prev"><span aria-hidden="true">←</span> Previous</a>
                <?php else: ?>
                    <span class="appzone-pager-button is-disabled" aria-disabled="true"><span aria-hidden="true">←</span> Previous</span>
                <?php endif; ?>
                <span class="appzone-pager-status">Page <?= (int) $catalogPage ?> of <?= (int) $catalogPages ?></span>
                <?php if ($catalogPage < $catalogPages): ?>
                    <a class="appzone-pager-button" href="<?= e($pageHref($catalogPage + 1)) ?>" rel="next">Next <span aria-hidden="true">→</span></a>
                <?php else: ?>
                    <span class="appzone-pager-button is-disabled" aria-disabled="true">Next <span aria-hidden="true">→</span></span>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
