<section class="page-heading">
    <div>
        <p class="eyebrow">DEVELOPER PROGRAM</p>
        <h1>Developer</h1>
        <p class="page-subtitle">Build apps, dashboard widgets, and themes for ONSLO AI.</p>
    </div>
    <a class="button button-secondary" href="/appzone">Back to AppZone</a>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>
<?php if ($premiumState === 'success'): ?>
    <div class="admin-alert" role="status">Premium checkout is complete. Stripe will confirm and activate your placement shortly.</div>
<?php elseif ($premiumState === 'cancel'): ?>
    <div class="admin-alert" role="status">Premium checkout was canceled. Your app remains listed without premium placement.</div>
<?php endif; ?>

<section class="admin-panel developer-package-upload" id="upload-app">
    <div>
        <p class="eyebrow">APPZONE PACKAGE FORMAT 1.0</p>
        <h2>Upload an .app package</h2>
        <p>Build your app, add <code>appzone.json</code>, your listing images, README and legal files, ZIP it and rename it to <code>.app</code>. AppZone checks the package and lists it for you. Upload the same app <code>name</code> again with a new <code>version</code> to update it.</p>
        <p class="field-hint">Up to 50 MB. See the AppZone Developers guide below for the exact format, or <a href="/downloads/hello-appzone.app" download>download the sample Hello AppZone .app</a> and unzip it to see a working example.</p>
    </div>
    <form class="settings-form developer-package-form" method="post" action="/developer/apps/upload" enctype="multipart/form-data">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <label class="developer-package-drop">
            <span class="developer-package-icon" aria-hidden="true">.app</span>
            <span><strong>Choose your .app file</strong><small>MyApp.app</small></span>
            <input type="file" name="package" accept=".app,.zip,application/zip" required>
        </label>
        <button class="button" type="submit">Upload and publish</button>
    </form>
</section>

<section class="admin-panel developer-app-upload">
    <div>
        <p class="eyebrow">APPZONE PUBLISHING</p>
        <h2>Or list an app that lives on your own website</h2>
        <p>Publish a listing with a monthly user price. Premium placement costs an additional 20% of that price each month and is available for paid apps.</p>
    </div>
    <form class="settings-form" method="post" action="/developer/apps/create">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <label>App name <input type="text" name="name" maxlength="120" required></label>
        <label>Description <textarea name="description" rows="3" maxlength="2000"></textarea></label>
        <label>App preview image path <input type="text" name="image_path" maxlength="500" placeholder="/assets/images/appzone/default.svg"></label>
        <label>Destination URL <input type="text" name="launch_url" maxlength="2048" placeholder="https://example.com/app" required></label>
        <label>Monthly user price (USD) <input type="number" name="price" min="0" max="99999.99" step="0.01" value="0" required></label>
        <label class="checkbox-label"><input type="checkbox" name="premium" value="1"> Add Premium placement (20% extra per month)</label>
        <button class="button" type="submit">Publish app</button>
    </form>
</section>

<section class="admin-panel developer-app-list">
    <div>
        <p class="eyebrow">YOUR LISTINGS</p>
        <h2>My AppZone apps</h2>
    </div>
    <?php if ($apps === []): ?>
        <p class="field-hint">Your AppZone listings will appear here after you publish an app.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead><tr><th>App</th><th>User price</th><th>Premium placement</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($apps as $app): ?>
                        <tr>
                            <td><strong><?= e($app['name']) ?></strong><?php if (!empty($app['package_version'])): ?> <span class="developer-version">.app v<?= e((string) $app['package_version']) ?></span><?php endif; ?><br><span class="field-hint"><?= e($app['description']) ?></span></td>
                            <td><?= (int) $app['price_cents'] === 0 ? 'Free' : '$' . number_format((int) $app['price_cents'] / 100, 2) . '/mo' ?></td>
                            <td>
                                <?php if ((int) $app['is_premium'] === 1): ?>
                                    Active · $<?= e(number_format((int) $app['premium_fee_cents'] / 100, 2)) ?>/mo
                                <?php elseif ((int) $app['price_cents'] > 0): ?>
                                    <form method="post" action="/developer/apps/premium">
                                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="app_id" value="<?= e((string) $app['id']) ?>">
                                        <button class="button button-small button-secondary" type="submit">
                                            Add · $<?= e(number_format((int) $app['premium_fee_cents'] / 100, 2)) ?>/mo
                                        </button>
                                    </form>
                                <?php else: ?>
                                    Not available for free apps
                                <?php endif; ?>
                            </td>
                            <td><?= (int) $app['is_published'] === 1 ? 'Published' : 'Draft' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<article class="developer-guide" aria-label="Developer documentation">
    <?= $guideHtml ?>
</article>
