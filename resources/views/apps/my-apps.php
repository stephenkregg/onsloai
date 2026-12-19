<?php
$myAppsIcons = require __DIR__ . '/../partials/icons.php';
$myAppsIcon = static fn (string $name): string => '<svg class="nav-icon" viewBox="0 0 24 24" aria-hidden="true">' . ($myAppsIcons[$name] ?? $myAppsIcons['app']) . '</svg>';
$formatDownloads = static function (int $n): string {
    return $n >= 100000 ? round($n / 1000) . 'k' : rtrim(rtrim(number_format($n / 1000, 1), '0'), '.') . 'k';
};
?>
<section class="my-apps-page">
    <header class="my-apps-header">
        <?= icon_tile('apps', 'lg') ?>
        <div>
            <h1>My Apps</h1>
            <p class="page-subtitle"><?= count($myApps) ?> app<?= count($myApps) === 1 ? '' : 's' ?> in your workspace</p>
        </div>
    </header>

    <?php if ($myApps === []): ?>
        <p class="my-apps-empty">You don't have any apps turned on yet. Find one in AppZone below.</p>
    <?php else: ?>
        <ul class="my-apps-grid" aria-label="My Apps">
            <?php foreach ($myApps as $app): ?>
                <?php
                $launch = (string) ($app['launchHref'] ?? $app['href']);
                $rating = (float) $app['rating'];
                $full = (int) floor($rating);
                $half = ($rating - $full) >= 0.5;
                ?>
                <li class="my-apps-card">
                    <a class="my-apps-cover" href="<?= e($launch) ?>" tabindex="-1" aria-hidden="true">
                        <img src="<?= e($app['image']) ?>" alt="" width="480" height="270" loading="lazy" decoding="async">
                    </a>
                    <div class="my-apps-body">
                        <div class="my-apps-title-row">
                            <?= icon_tile($app['icon'], 'lg') ?>
                            <div class="my-apps-text">
                                <h2><a href="<?= e($launch) ?>"><?= e($app['label']) ?></a></h2>
                                <p class="my-apps-developer"><?= e($app['developer']) ?></p>
                            </div>
                        </div>
                        <p class="my-apps-description"><?= e((string) ($app['description'] ?? '')) ?></p>
                        <div class="my-apps-meta">
                            <span class="my-apps-rating" aria-label="Rated <?= e(number_format($rating, 1)) ?> out of 5">
                                <span class="my-apps-stars" aria-hidden="true"><?php for ($i = 1; $i <= 5; $i++): ?><span class="<?= $i <= $full ? 'star-full' : ($i === $full + 1 && $half ? 'star-half' : 'star-empty') ?>">★</span><?php endfor; ?></span>
                                <strong><?= e(number_format($rating, 1)) ?></strong>
                            </span>
                            <span class="my-apps-dot" aria-hidden="true">·</span>
                            <span class="my-apps-downloads"><?= $myAppsIcon('download') ?><?= e($formatDownloads((int) $app['downloads'])) ?> downloads</span>
                        </div>
                        <div class="my-apps-actions">
                            <div class="my-apps-tools">
                                <a class="my-apps-action" href="/apps/settings?app=<?= e(rawurlencode($app['key'])) ?>"
                                   title="<?= e($app['label']) ?> settings" aria-label="<?= e($app['label']) ?> settings"><?= $myAppsIcon('gear') ?></a>
                                <button class="my-apps-action my-apps-details-toggle" type="button" data-my-app-details
                                        aria-expanded="false" aria-controls="my-app-details-<?= e($app['key']) ?>"
                                        title="<?= e($app['label']) ?> details" aria-label="Show <?= e($app['label']) ?> details"><?= $myAppsIcon('info') ?></button>
                            </div>
                            <a class="my-apps-go" href="<?= e($launch) ?>" aria-label="Open <?= e($app['label']) ?>" title="Open <?= e($app['label']) ?>"><?= $myAppsIcon('play') ?></a>
                        </div>
                    </div>
                    <div class="my-apps-details" id="my-app-details-<?= e($app['key']) ?>" hidden>
                        <div class="my-apps-details-head">
                            <?= icon_tile($app['icon'], 'lg') ?>
                            <div>
                                <h3><?= e($app['label']) ?></h3>
                                <p><?= e($app['developer']) ?> · <?= e($app['category']) ?></p>
                            </div>
                            <button class="my-apps-action my-apps-details-close" type="button" data-my-app-details-close aria-label="Close details"><?= $myAppsIcon('close') ?></button>
                        </div>
                        <div class="my-apps-gallery" data-my-app-gallery>
                            <img class="my-apps-gallery-main" src="<?= e($app['gallery'][0]) ?>" alt="<?= e($app['label']) ?> screenshot 1" width="480" height="270" loading="lazy" decoding="async" data-my-app-gallery-main>
                            <div class="my-apps-gallery-thumbs">
                                <?php foreach ($app['gallery'] as $i => $shot): ?>
                                    <button type="button" class="my-apps-gallery-thumb<?= $i === 0 ? ' is-active' : '' ?>" data-my-app-gallery-thumb data-src="<?= e($shot) ?>" data-alt="<?= e($app['label']) ?> screenshot <?= $i + 1 ?>" aria-label="Show screenshot <?= $i + 1 ?>">
                                        <img src="<?= e($shot) ?>" alt="" width="120" height="68" loading="lazy" decoding="async">
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="my-apps-details-columns">
                            <div class="my-apps-details-description">
                                <h4>Description</h4>
                                <?php foreach ($app['longDescription'] as $paragraph): ?>
                                    <p><?= e($paragraph) ?></p>
                                <?php endforeach; ?>
                                <h4>Features</h4>
                                <ul class="my-apps-features">
                                    <?php foreach ($app['features'] as $feature): ?>
                                        <li><?= e($feature) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                            <aside class="my-apps-about">
                                <h4>About</h4>
                                <dl>
                                    <div><dt>Developer</dt><dd><?= e($app['developer']) ?></dd></div>
                                    <div><dt>Category</dt><dd><?= e($app['category']) ?></dd></div>
                                    <div><dt>Rating</dt><dd>★ <?= e(number_format($rating, 1)) ?> (<?= e(number_format((int) $app['ratingCount'])) ?> ratings)</dd></div>
                                    <div><dt>Downloads</dt><dd><?= e($formatDownloads((int) $app['downloads'])) ?></dd></div>
                                    <div><dt>Version</dt><dd><?= e($app['version']) ?></dd></div>
                                    <div><dt>Size</dt><dd><?= e($app['size']) ?></dd></div>
                                    <div><dt>Updated</dt><dd><?= e($app['updated']) ?></dd></div>
                                    <div><dt>Language</dt><dd>English</dd></div>
                                </dl>
                                <a class="my-apps-go my-apps-go-wide" href="<?= e($launch) ?>" aria-label="Open <?= e($app['label']) ?>" title="Open <?= e($app['label']) ?>"><?= $myAppsIcon('play') ?></a>
                            </aside>
                        </div>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <div class="my-apps-ads" aria-label="Sponsored">
        <a class="my-apps-ad my-apps-ad-upgrade" href="/billing">
            <span class="my-apps-ad-label">Ad</span>
            <span class="my-apps-ad-icon" aria-hidden="true"><?= $myAppsIcon('storage') ?></span>
            <span class="my-apps-ad-text">
                <strong>Go Host: 100 GB + 15 team seats</strong>
                <span>More room for files and your whole team in one workspace.</span>
            </span>
            <span class="my-apps-ad-cta">Upgrade <span aria-hidden="true">→</span></span>
        </a>
        <a class="my-apps-ad my-apps-ad-developer" href="/developer">
            <span class="my-apps-ad-label">Ad</span>
            <span class="my-apps-ad-icon" aria-hidden="true"><?= $myAppsIcon('codebase') ?></span>
            <span class="my-apps-ad-text">
                <strong>Build an app. Get paid.</strong>
                <span>Sell your apps on AppZone and keep 85% of every sale.</span>
            </span>
            <span class="my-apps-ad-cta">Start building <span aria-hidden="true">→</span></span>
        </a>
    </div>

    <?php if (!empty($featuredApp)): ?>
        <?php
        $featuredImage = appzone_image_url($featuredApp['image_path'] ?? null);
        $featuredText = (string) ($featuredApp['description'] ?? '');
        $featuredCategory = 'Premium';
        if (str_contains($featuredText, ' · ')) {
            [$featuredCategory, $featuredText] = array_map('trim', explode(' · ', $featuredText, 2));
        }
        $featuredPrice = (int) $featuredApp['price_cents'] > 0 ? '$' . number_format(((int) $featuredApp['price_cents']) / 100, 2) . '/mo' : 'FREE';
        $featuredRating = (float) $featuredApp['avg_rating'];
        if ($featuredRating <= 0) {
            $featuredRating = (36 + (crc32('onslo-featured-' . $featuredApp['id']) % 14)) / 10;
        }
        $featuredHref = '/appzone?q=' . rawurlencode((string) $featuredApp['name']);
        ?>
        <section class="my-apps-featured" aria-labelledby="my-apps-featured-title">
            <a class="my-apps-featured-image" href="<?= e($featuredHref) ?>" tabindex="-1" aria-hidden="true">
                <img src="<?= e($featuredImage) ?>" alt="" width="480" height="270" loading="lazy" decoding="async">
            </a>
            <div class="my-apps-featured-body">
                <span class="my-apps-featured-badge">★ PREMIUM FEATURED APP</span>
                <h2 id="my-apps-featured-title"><?= e((string) $featuredApp['name']) ?></h2>
                <p class="my-apps-featured-meta"><?= e($featuredCategory) ?> · <span class="my-apps-featured-stars" aria-label="Rated <?= e(number_format($featuredRating, 1)) ?> out of 5">★ <?= e(number_format($featuredRating, 1)) ?></span></p>
                <p class="my-apps-featured-text"><?= e($featuredText) ?></p>
                <div class="my-apps-featured-actions">
                    <span class="my-apps-featured-price"><?= e($featuredPrice) ?></span>
                    <a class="my-apps-featured-button" href="<?= e($featuredHref) ?>">View in AppZone <span aria-hidden="true">→</span></a>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <a class="my-apps-banner" href="/appzone" aria-label="Browse Hundreds of Apps on AppZone. Click Here">
        <div class="my-apps-banner-text">
            <span class="my-apps-banner-eyebrow"><?= icon_tile('appzone', 'sm') ?> AppZone</span>
            <h2>Browse Hundreds of Apps on AppZone</h2>
            <p>Find new tools for writing, planning, money, learning and more.</p>
            <span class="my-apps-banner-button">Click Here <span aria-hidden="true">→</span></span>
        </div>
        <div class="my-apps-banner-collage" aria-hidden="true">
            <?php foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12] as $n): ?>
                <img src="/assets/images/appzone/demo/demo-<?= $n ?>.svg" alt="" width="64" height="64" loading="lazy" decoding="async">
            <?php endforeach; ?>
        </div>
    </a>
</section>
