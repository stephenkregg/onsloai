<?php
$imagePath = appzone_image_url($item['image_path'] ?? null);
$priceCents = (int) $item['price_cents'];
$subscribeLabel = $priceCents === 0
    ? 'Subscribe FREE'
    : 'Subscribe $' . number_format($priceCents / 100, 2) . '/mo';
?>
<?php $isPremium = !empty($item['is_premium']); ?>
<article class="appzone-item <?= $sectionKey === 'all' ? 'appzone-item-row' : 'appzone-item-feature' ?><?= $isPremium ? ' is-premium' : '' ?>">
    <?php if ($isPremium): ?><span class="appzone-premium-badge">★ PREMIUM</span><?php endif; ?>
    <img class="appzone-app-image" src="<?= e($imagePath) ?>" alt="Preview image for <?= e($item['name']) ?>" width="480" height="270" loading="lazy" decoding="async">
    <div class="appzone-item-content">
        <div class="appzone-item-heading">
            <h3><?= e($item['name']) ?></h3>
            <span class="appzone-price <?= $priceCents === 0 ? 'is-free' : '' ?>">
                <?= $priceCents === 0 ? 'Free' : '$' . number_format($priceCents / 100, 2) . '/mo' ?>
            </span>
        </div>
        <p class="appzone-description"><?= e($item['description']) ?></p>
        <div class="appzone-item-rating">
            <span class="stars-display" aria-hidden="true">
                <?php for ($star = 1; $star <= 5; $star++): ?><span class="<?= $star <= (int) round((float) $item['avg_rating']) ? 'filled' : '' ?>">★</span><?php endfor; ?>
            </span>
            <span><?= number_format((float) $item['avg_rating'], 1) ?></span>
            <span class="appzone-rating-count">(<?= e((string) $item['rating_count']) ?>)</span>
            <span class="appzone-item-meta"><?= e((string) $item['install_count']) ?> <?= (int) $item['install_count'] === 1 ? 'install' : 'installs' ?></span>
        </div>
        <details class="appzone-rate">
            <summary><?= (int) $item['user_rating'] > 0 ? 'Edit your rating' : 'Rate this app' ?></summary>
            <form class="star-rating-form" method="post" action="/appzone/rate">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="app_id" value="<?= e((string) $item['id']) ?>">
                <fieldset>
                    <legend><?= (int) $item['user_rating'] > 0 ? 'Your rating' : 'Rate this app' ?></legend>
                    <div class="star-rating-options">
                        <?php for ($star = 1; $star <= 5; $star++): ?>
                            <?php $ratingId = $sectionKey . '-app-' . (int) $item['id'] . '-rating-' . $star; ?>
                            <input type="radio" id="<?= e($ratingId) ?>" name="rating" value="<?= $star ?>" <?= (int) $item['user_rating'] === $star ? 'checked' : '' ?> required>
                            <label class="<?= $star <= (int) $item['user_rating'] ? 'is-rated' : '' ?>" for="<?= e($ratingId) ?>" aria-label="<?= $star ?> star<?= $star === 1 ? '' : 's' ?>">★</label>
                        <?php endfor; ?>
                        <button class="button button-small" type="submit">Save</button>
                    </div>
                </fieldset>
            </form>
        </details>
    </div>
    <div class="appzone-item-actions">
        <?php if ((int) $item['installed'] > 0): ?>
            <span class="installed-label">Added</span>
        <?php elseif ($priceCents === 0): ?>
            <form method="post" action="/appzone/install">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="app_id" value="<?= e((string) $item['id']) ?>">
                <button class="appzone-action-button is-free" type="submit"><?= e($subscribeLabel) ?></button>
            </form>
        <?php else: ?>
            <form method="post" action="/appzone/purchase">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="app_id" value="<?= e((string) $item['id']) ?>">
                <button class="appzone-action-button is-paid" type="submit"><?= e($subscribeLabel) ?></button>
            </form>
        <?php endif; ?>
        <?php if ((int) $item['installed'] > 0 || $priceCents === 0): ?>
            <a class="appzone-open-button" href="/appzone/open?id=<?= e((string) $item['id']) ?>" target="_blank" rel="noopener noreferrer">Open</a>
        <?php else: ?>
            <span class="appzone-purchase-required">Subscription required</span>
        <?php endif; ?>
    </div>
</article>
