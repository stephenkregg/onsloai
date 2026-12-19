<?php
/** Global search results. Expects $query, $type (one source or null), $types, $groups, $page. */

use App\View\Ui;

$baseQuery = static fn (array $extra): string => '/search?' . http_build_query(array_filter(['q' => $query] + $extra, static fn ($v): bool => $v !== null && $v !== ''));
?>
<div class="ds platform-page">
    <header>
        <p class="ui-eyebrow">Search</p>
        <h1 class="ui-h1"><?= $query === '' ? 'Search your workspace' : 'Results for “' . e($query) . '”' ?></h1>
    </header>

    <form class="platform-search-form" method="get" action="/search" role="search">
        <?= Ui::search(['name' => 'q', 'value' => $query, 'placeholder' => 'Search apps, files, members, conversations, docs and events', 'label' => 'Search ONSLO']) ?>
        <?php if ($type !== null): ?><input type="hidden" name="type" value="<?= e($type) ?>"><?php endif; ?>
        <?= Ui::button('Search', ['type' => 'submit', 'variant' => 'primary']) ?>
    </form>

    <nav class="ui-tabs__list" aria-label="Search in">
        <a class="ui-tabs__tab" href="<?= e($baseQuery([])) ?>" <?= $type === null ? 'aria-selected="true"' : '' ?>>Everything</a>
        <?php foreach ($types as $typeKey => $typeLabel): ?>
            <a class="ui-tabs__tab" href="<?= e($baseQuery(['type' => $typeKey])) ?>" <?= $type === $typeKey ? 'aria-selected="true"' : '' ?>><?= e($typeLabel) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if (mb_strlen($query) < App\Services\SearchService::MIN_LENGTH): ?>
        <?= Ui::emptyState('Type at least ' . App\Services\SearchService::MIN_LENGTH . ' letters', 'Tip: press Ctrl+K (⌘K on a Mac) anywhere in ONSLO to search.', ['icon' => 'search']) ?>
    <?php elseif ($groups === []): ?>
        <?= Ui::emptyState('Nothing matched', 'Try a different word, or search everything instead of one kind.', ['icon' => 'search']) ?>
    <?php else: ?>
        <?php foreach ($groups as $group): ?>
            <?= Ui::card(['title' => $group['label'], 'action' => $type === null && $group['has_more'] ? '<a class="ui-link" href="' . e($baseQuery(['type' => $group['type']])) . '">See all</a>' : null], static function () use ($group): void { ?>
                <ul class="ui-list">
                    <?php foreach ($group['items'] as $item): ?>
                        <li><a class="ui-list__item" href="<?= e($item['href']) ?>">
                            <?= Ui::tile($item['icon'], 'blue', 'sm') ?>
                            <span class="ui-list__main"><span class="ui-list__title"><?= e($item['title']) ?></span><span class="ui-list__meta"><?= e($item['detail']) ?></span></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            <?php }) ?>
        <?php endforeach; ?>
        <?php if ($type !== null): ?>
            <nav class="platform-pager" aria-label="Pages">
                <?php if ($page > 1): ?><?= Ui::button('Previous', ['href' => $baseQuery(['type' => $type, 'page' => $page - 1]), 'icon' => 'chevron-left', 'size' => 'sm']) ?><?php endif; ?>
                <span class="ui-muted">Page <?= (int) $page ?></span>
                <?php if (($groups[0]['has_more'] ?? false)): ?><?= Ui::button('Next', ['href' => $baseQuery(['type' => $type, 'page' => $page + 1]), 'iconAfter' => 'chevron-right', 'size' => 'sm']) ?><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
