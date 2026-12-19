<?php
/**
 * The official ONSLO dashboard: welcome banner, key numbers and panels built from the member's
 * real records (App\Services\DashboardStatsService). Every panel has an empty state for new
 * accounts instead of sample figures.
 *
 * Expects $user, $account, $dashboard, $csrfToken.
 */

use App\Services\DashboardStatsService;
use App\View\Ui;

$members = $dashboard['members'];
$storage = $dashboard['storage'];
$apps = $dashboard['apps'];
$projects = $dashboard['projects'];
$events = $dashboard['events'];
$activity = $dashboard['activity'];
$analytics = $dashboard['analytics'];

$storageFree = max(0, $storage['quota'] - $storage['used']);
$percentLabel = $storage['percent'] > 0 && $storage['percent'] < 1 ? '<1%' : number_format($storage['percent']) . '%';
$isNewAccount = $activity === [] && $events['items'] === [] && $projects['total'] === 0;
?>
<div class="od" aria-label="Dashboard">
    <section class="od-banner" aria-labelledby="od-greeting">
        <div class="od-banner__text">
            <p class="ui-eyebrow" data-today><?= e(gmdate('l, F j')) ?></p>
            <h1 class="ui-h1" id="od-greeting" data-greeting data-first-name="<?= e($user['first_name']) ?>">Welcome back, <?= e($user['first_name']) ?></h1>
            <p class="od-banner__sub">
                <?php if ($isNewAccount): ?>
                    Your workspace is ready. Create your first doc, schedule an event or ask Assistant to get started.
                <?php elseif ($events['count'] > 0): ?>
                    You have <?= e((string) $events['count']) ?> upcoming <?= $events['count'] === 1 ? 'event' : 'events' ?> in the next <?= DashboardStatsService::UPCOMING_DAYS ?> days.
                <?php else: ?>
                    Here's what's happening across your workspace.
                <?php endif; ?>
            </p>
            <div class="od-banner__meta">
                <?= Ui::badge($account['plan_name'] . ' plan', 'green', true) ?>
                <?= Ui::badge('ID ' . $user['user_id']) ?>
            </div>
        </div>
        <div class="od-banner__actions">
            <?= Ui::button('Ask Assistant', ['href' => '/assistant', 'icon' => 'assistant']) ?>
            <?= Ui::button('Add event', ['href' => '/calendar#event-form', 'variant' => 'primary', 'icon' => 'calendar-plus']) ?>
        </div>
    </section>

    <section class="od-metrics" aria-label="Key numbers">
        <?= Ui::metric($members['scope'] === 'platform' ? 'Total Members' : 'Team Members', number_format($members['value']), [
            'icon' => 'users', 'accent' => 'blue', 'caption' => $members['caption'], 'href' => $members['href'],
        ]) ?>
        <?= Ui::metric('Storage Used', Ui::bytes($storage['used']), [
            'icon' => 'database', 'accent' => $storage['percent'] >= 90 ? 'red' : 'green',
            'caption' => $storage['quota'] > 0 ? $percentLabel . ' of ' . Ui::bytes($storage['quota']) : 'No storage plan yet', 'href' => '/storage',
        ]) ?>
        <?= Ui::metric('Apps Installed', (string) $apps['installed'], [
            'icon' => 'apps', 'accent' => 'purple', 'caption' => 'Browse more in AppZone', 'href' => '/apps',
        ]) ?>
        <?= Ui::metric('Active Projects', (string) $projects['active'], [
            'icon' => 'folder-kanban', 'accent' => 'orange',
            'caption' => $projects['total'] === 0 ? 'Create a doc or sheet to start' : $projects['total'] . ' total · edited in last ' . DashboardStatsService::ACTIVE_PROJECT_DAYS . ' days',
            'href' => '/wordbase',
        ]) ?>
        <?= Ui::metric('Upcoming Events', (string) $events['count'], [
            'icon' => 'calendar-clock', 'accent' => 'red',
            'caption' => $events['count'] === 0 ? 'Nothing scheduled' : 'Next ' . DashboardStatsService::UPCOMING_DAYS . ' days', 'href' => '/calendar',
        ]) ?>
    </section>

    <div class="od-grid">
        <div class="od-col">
            <?php
            $rangeSwitch = '<nav class="ui-segmented" aria-label="Chart range">';
            foreach (DashboardStatsService::RANGES as $rangeDays) {
                $rangeSwitch .= '<a class="ui-btn ui-btn--ghost ui-btn--sm" href="/dashboard?range=' . $rangeDays . '#od-analytics"' . ($analytics['days'] === $rangeDays ? ' aria-current="true"' : '') . '>' . $rangeDays . 'd</a>';
            }
            $rangeSwitch .= '</nav>';
            $datasets = [];
            foreach (DashboardStatsService::SERIES as $seriesKey => [$seriesLabel, $seriesColor]) {
                $datasets[] = ['label' => $seriesLabel, 'data' => $analytics['series'][$seriesKey], 'color' => $seriesColor];
            }
            $change = $analytics['previous'] > 0 ? (int) round(($analytics['total'] - $analytics['previous']) / $analytics['previous'] * 100) : null;
            echo Ui::card([
                'id' => 'od-analytics', 'title' => 'Platform Analytics', 'icon' => 'line-chart', 'accent' => 'blue',
                'subtitle' => 'Your workspace activity, last ' . $analytics['days'] . ' days', 'action' => $rangeSwitch,
            ], static function () use ($analytics, $datasets, $change): void { ?>
                <?php if ($analytics['total'] === 0): ?>
                    <?= Ui::emptyState('No activity yet', 'Messages, docs, events and Assistant chats you create will be charted here.', [
                        'icon' => 'line-chart', 'action' => Ui::button('Start a chat', ['href' => '/assistant', 'size' => 'sm', 'variant' => 'secondary']),
                    ]) ?>
                <?php else: ?>
                    <div class="od-analytics-head">
                        <div class="od-analytics-total">
                            <strong><?= e(number_format($analytics['total'])) ?></strong>
                            <span>actions</span>
                            <?php if ($change !== null): ?>
                                <?= Ui::badge(($change >= 0 ? '+' : '') . $change . '% vs previous ' . $analytics['days'] . ' days', $change >= 0 ? 'green' : 'red') ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?= Ui::chart(['type' => 'bar', 'stacked' => true, 'labels' => $analytics['labels'], 'datasets' => $datasets], ['label' => 'Workspace activity per day']) ?>
                <?php endif; ?>
            <?php }) ?>

            <?= Ui::card([
                'id' => 'od-activity', 'title' => 'Recent Activity', 'icon' => 'activity', 'accent' => 'green',
            ], static function () use ($activity): void { ?>
                <?php if ($activity === []): ?>
                    <?= Ui::emptyState('Nothing here yet', 'Your docs, messages, events and installs will show up here as you work.', ['icon' => 'activity', 'accent' => 'green', 'compact' => true]) ?>
                <?php else: ?>
                    <ul class="ui-list">
                        <?php foreach ($activity as $item): ?>
                            <li><a class="ui-list__item" href="<?= e($item['href']) ?>">
                                <?= Ui::tile($item['icon'], $item['accent'], 'sm') ?>
                                <span class="ui-list__main">
                                    <span class="ui-list__title"><?= e($item['text']) ?></span>
                                    <span class="ui-list__meta"><?= e($item['meta']) ?></span>
                                </span>
                                <time class="ui-list__aside" datetime="<?= e(str_replace(' ', 'T', $item['time']) . 'Z') ?>"><?= e(Ui::ago($item['time'])) ?></time>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php }) ?>
        </div>

        <div class="od-col">
            <?= Ui::card([
                'id' => 'od-events', 'title' => 'Upcoming Events', 'icon' => 'calendar-clock', 'accent' => 'orange',
                'action' => Ui::button('Calendar', ['href' => '/calendar', 'variant' => 'ghost', 'size' => 'sm', 'iconAfter' => 'arrow-right']),
            ], static function () use ($events): void { ?>
                <?php if ($events['items'] === []): ?>
                    <?= Ui::emptyState('No upcoming events', 'Plan meetings and deadlines in Calendar.', [
                        'icon' => 'calendar-plus', 'accent' => 'orange', 'compact' => true,
                        'action' => Ui::button('Add event', ['href' => '/calendar#event-form', 'size' => 'sm', 'variant' => 'secondary', 'icon' => 'plus']),
                    ]) ?>
                <?php else: ?>
                    <ul class="ui-list">
                        <?php foreach ($events['items'] as $event): $start = (int) strtotime($event['starts_at'] . ' UTC'); ?>
                            <li><a class="ui-list__item" href="/calendar?month=<?= e(gmdate('Y-m', $start)) ?><?= $event['calendar_id'] !== null ? '&amp;calendar=' . (int) $event['calendar_id'] : '' ?>">
                                <span class="od-event-date" aria-hidden="true"><small><?= e(gmdate('M', $start)) ?></small><strong><?= e(gmdate('j', $start)) ?></strong></span>
                                <span class="ui-list__main">
                                    <span class="ui-list__title"><?= e($event['title']) ?></span>
                                    <span class="ui-list__meta"><time datetime="<?= e(gmdate('c', $start)) ?>"><?= e(gmdate('D, M j · g:i A', $start)) ?> UTC</time> · <?= e($event['calendar']) ?></span>
                                </span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php }) ?>

            <?= Ui::card([
                'id' => 'od-storage', 'title' => 'Storage Usage', 'icon' => 'storage', 'accent' => 'green',
                'action' => Ui::button('Manage', ['href' => '/storage', 'variant' => 'ghost', 'size' => 'sm', 'iconAfter' => 'arrow-right']),
            ], static function () use ($storage, $storageFree, $percentLabel): void { ?>
                <?php if ($storage['quota'] === 0): ?>
                    <?= Ui::emptyState('No storage yet', 'Choose a plan with storage to keep files in ONSLO.', ['icon' => 'storage', 'accent' => 'green', 'compact' => true, 'action' => Ui::button('View plans', ['href' => '/billing', 'size' => 'sm', 'variant' => 'secondary'])]) ?>
                <?php else: ?>
                    <div class="od-storage">
                        <?= Ui::ring($storage['percent'], $percentLabel, 'used', $storage['percent'] >= 90 ? 'red' : ($storage['percent'] >= 80 ? 'orange' : 'green')) ?>
                        <div class="od-storage__details">
                            <div class="od-storage__row">
                                <div class="od-storage__row-top"><strong><?= e(Ui::bytes($storage['used'])) ?> used</strong><span><?= e(Ui::bytes($storageFree)) ?> free</span></div>
                                <?= Ui::progress((float) $storage['used'], (float) $storage['quota'], ['label' => 'Total storage used', 'accent' => 'green']) ?>
                            </div>
                            <?php foreach ($storage['drives'] as $drive): ?>
                                <div class="od-storage__row">
                                    <div class="od-storage__row-top"><span><?= e($drive['title']) ?></span><span><?= e(Ui::bytes($drive['used'])) ?> of <?= e(Ui::bytes($drive['quota'])) ?></span></div>
                                    <?= Ui::progress((float) $drive['used'], (float) max(1, $drive['quota']), ['label' => $drive['title'] . ' used', 'size' => 'sm']) ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php }) ?>

            <?= Ui::card([
                'id' => 'od-apps', 'title' => 'Recently Used Applications', 'icon' => 'apps', 'accent' => 'purple',
            ], static function () use ($apps): void { ?>
                <?php if ($apps['recent'] === []): ?>
                    <?= Ui::emptyState('No recent apps', 'Apps you use will appear here for one-click access.', [
                        'icon' => 'apps', 'accent' => 'purple', 'compact' => true,
                        'action' => Ui::button('Open My Apps', ['href' => '/apps', 'size' => 'sm', 'variant' => 'secondary']),
                    ]) ?>
                <?php else: ?>
                    <div class="od-apps">
                        <?php foreach ($apps['recent'] as $app): ?>
                            <a class="od-app" href="<?= e($app['href']) ?>">
                                <?= Ui::tile($app['icon'], 'blue', 'sm') ?>
                                <span><span class="od-app__name"><?= e($app['label']) ?></span><span class="od-app__when"><?= e(Ui::ago($app['last_used'])) ?></span></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php }) ?>
        </div>
    </div>

    <div class="od-widgets-heading">
        <h2 class="ui-h2">Your widgets</h2>
    </div>
</div>
