<?php
/** All notifications, by category, plus which categories the member wants. Expects $list, $unread, $category, $page, $preferences, $csrfToken. */

use App\Services\UserNotificationService;
use App\View\Ui;

$categories = UserNotificationService::CATEGORIES;
$accent = ['messages' => 'blue', 'calendar' => 'orange', 'team' => 'purple', 'storage' => 'green', 'apps' => 'purple', 'assistant' => 'green', 'billing' => 'orange', 'support' => 'blue', 'security' => 'red', 'system' => 'blue'];
$icon = ['messages' => 'messenger', 'calendar' => 'calendar', 'team' => 'team', 'storage' => 'storage', 'apps' => 'apps', 'assistant' => 'assistant', 'billing' => 'billing', 'support' => 'headset', 'security' => 'admin', 'system' => 'bell'];
$link = static fn (array $extra): string => '/notifications' . ($extra === [] ? '' : '?' . http_build_query($extra));
?>
<div class="ds platform-page">
    <header class="platform-page-head">
        <div>
            <p class="ui-eyebrow">Notifications</p>
            <h1 class="ui-h1"><?= $unread === 0 ? 'You\'re all caught up' : $unread . ' unread' ?></h1>
        </div>
        <?php if ($unread > 0): ?>
            <form method="post" action="/notifications/read-all">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <?php if ($category !== null): ?><input type="hidden" name="category" value="<?= e($category) ?>"><?php endif; ?>
                <input type="hidden" name="return" value="<?= e($link($category !== null ? ['category' => $category] : [])) ?>">
                <?= Ui::button($category !== null ? 'Mark these as read' : 'Mark all as read', ['type' => 'submit', 'icon' => 'check']) ?>
            </form>
        <?php endif; ?>
    </header>

    <nav class="ui-tabs__list" aria-label="Categories">
        <a class="ui-tabs__tab" href="/notifications" <?= $category === null ? 'aria-selected="true"' : '' ?>>All</a>
        <?php foreach ($categories as $key => [$label]): ?>
            <a class="ui-tabs__tab" href="<?= e($link(['category' => $key])) ?>" <?= $category === $key ? 'aria-selected="true"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <?= Ui::card(['tag' => 'section'], static function () use ($list, $accent, $icon, $csrfToken, $category, $page, $link): void { ?>
        <?php if ($list['items'] === []): ?>
            <?= Ui::emptyState('No notifications', 'Messages, invitations and updates from your apps will appear here.', ['icon' => 'bell']) ?>
        <?php else: ?>
            <ul class="ui-list platform-notifications">
                <?php foreach ($list['items'] as $item): ?>
                    <li class="<?= $item['read'] ? 'is-read' : 'is-unread' ?>">
                        <div class="ui-list__item">
                            <?= Ui::tile($icon[$item['category']] ?? 'bell', $accent[$item['category']] ?? 'blue', 'sm') ?>
                            <span class="ui-list__main">
                                <span class="ui-list__title"><?php if (!$item['read']): ?><span class="sr-only">Unread: </span><?php endif; ?><?= e($item['title']) ?></span>
                                <?php if ($item['body'] !== ''): ?><span class="ui-list__meta"><?= e($item['body']) ?></span><?php endif; ?>
                                <span class="ui-list__meta"><?= e($item['category_label']) ?> · <time datetime="<?= e(str_replace(' ', 'T', $item['created_at']) . 'Z') ?>"><?= e(Ui::ago($item['created_at'])) ?></time></span>
                            </span>
                            <span class="platform-notification-actions">
                                <?php if ($item['link'] !== null): ?><?= Ui::button('Open', ['href' => $item['link'], 'size' => 'sm', 'variant' => 'secondary', 'attrs' => ['data-notification-open' => (string) $item['id']]]) ?><?php endif; ?>
                                <?php if (!$item['read']): ?>
                                    <form method="post" action="/notifications/read">
                                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
                                        <input type="hidden" name="return" value="<?= e($link(array_filter(['category' => $category, 'page' => $page > 1 ? $page : null]))) ?>">
                                        <?= Ui::button('Mark as read', ['type' => 'submit', 'size' => 'sm', 'variant' => 'ghost', 'icon' => 'check', 'iconOnly' => true, 'tooltip' => 'Mark as read']) ?>
                                    </form>
                                <?php endif; ?>
                            </span>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <nav class="platform-pager" aria-label="Pages">
                <?php if ($page > 1): ?><?= Ui::button('Newer', ['href' => $link(array_filter(['category' => $category, 'page' => $page - 1])), 'icon' => 'chevron-left', 'size' => 'sm']) ?><?php endif; ?>
                <?php if ($list['has_more']): ?><?= Ui::button('Older', ['href' => $link(array_filter(['category' => $category, 'page' => $page + 1])), 'iconAfter' => 'chevron-right', 'size' => 'sm']) ?><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php }) ?>

    <?= Ui::card(['id' => 'preferences', 'title' => 'What you get notified about', 'icon' => 'settings', 'subtitle' => 'Billing, support, security and ONSLO account messages are always on.'], static function () use ($categories, $preferences, $csrfToken): void { ?>
        <form class="platform-preferences" method="post" action="/notifications/preferences">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="categories[_]" value="1">
            <div class="platform-preference-grid">
                <?php foreach ($categories as $key => [$label, $description, $optional]): ?>
                    <div class="platform-preference">
                        <?= Ui::switch('categories[' . $key . ']', $label, $preferences[$key], $optional ? [] : ['disabled' => true]) ?>
                        <p class="ui-hint"><?= e($description) ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
            <?= Ui::button('Save preferences', ['type' => 'submit', 'variant' => 'primary']) ?>
        </form>
    <?php }) ?>
</div>
