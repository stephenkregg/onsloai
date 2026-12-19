<article class="legal-page">
    <?php foreach ($blocks as $index => $block): ?>
        <?php if ($block['type'] === 'heading'): ?>
            <?php if ($index === 0): ?><h1><?= e($block['text']) ?></h1><?php else: ?><h2><?= e($block['text']) ?></h2><?php endif; ?>
        <?php elseif ($block['type'] === 'list'): ?>
            <ul><?php foreach ($block['text'] as $item): ?><li><?= e($item) ?></li><?php endforeach; ?></ul>
        <?php else: ?>
            <p><?= e($block['text']) ?></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <p class="legal-updated">Published <?= e(date('F j, Y', (int) strtotime($legal['published_at'] . ' UTC'))) ?></p>
</article>
