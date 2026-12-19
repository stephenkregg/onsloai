<?php
$appId = (int) $package['app_id'];
$isFull = (int) $package['window_mode'] === 3;
?>
<section class="appframe<?= $isFull ? ' is-full' : '' ?>">
    <header class="appframe-bar">
        <?php if ($isFull): ?>
            <a class="appframe-back" href="/apps" aria-label="Back to My Apps" title="Back to My Apps">←</a>
        <?php endif; ?>
        <img class="appframe-icon" src="<?= e(appzone_image_url($package['icon_path'])) ?>" alt="" width="36" height="36">
        <div class="appframe-title">
            <h1><?= e($title) ?></h1>
            <p><?= e((string) $package['developer_name']) ?> · v<?= e((string) $package['version']) ?> · © <?= e((string) $package['copyright_text']) ?></p>
        </div>
        <nav class="appframe-links" aria-label="About this app">
            <a href="/appzone/document?app=<?= $appId ?>&amp;doc=readme">Docs</a>
            <a href="/appzone/document?app=<?= $appId ?>&amp;doc=terms">Terms</a>
            <a href="/appzone/document?app=<?= $appId ?>&amp;doc=privacy">Privacy</a>
            <a href="<?= e($runUrl) ?>" target="_blank" rel="noopener">Open in new tab</a>
        </nav>
    </header>
    <iframe class="appframe-frame" src="<?= e($runUrl) ?>" title="<?= e($title) ?>"
            sandbox="allow-scripts allow-forms allow-popups allow-modals allow-downloads"
            allow="fullscreen; clipboard-write" referrerpolicy="no-referrer"></iframe>
</section>
