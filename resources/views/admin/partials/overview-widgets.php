<?php
/**
 * System Overview widgets: Total Views (line graph + top 5 pages), Users, Payments, Support & Messages.
 * Needs: $views, $overviewUsers, $overviewPayments, $overviewInbox (each null when it couldn't be read).
 */
$money = static fn (int $cents): string => '$' . number_format($cents / 100, 2);
$count = static fn (int $n): string => number_format($n);
$who = static fn (array $row): string => trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '')) ?: 'Member';
?>
<div class="ov-widgets">
    <section class="ui-card ov-widget ov-views" aria-labelledby="ov-views-title"
             <?php if ($views !== null): ?>data-ov-views="<?= e(json_encode($views, JSON_THROW_ON_ERROR)) ?>"<?php endif; ?>>
        <header class="ov-widget__head">
            <div>
                <h2 class="ov-widget__title" id="ov-views-title"><?= App\View\Ui::icon('trending-up') ?><span>Total views</span></h2>
                <p class="ov-widget__sub">Page views on the website. Admin pages and bots aren't counted.</p>
            </div>
            <?php if ($views !== null): ?>
                <div class="ov-range" role="group" aria-label="Show views">
                    <?php foreach (App\Services\PageViewService::RANGES as $rangeKey => $rangeLabel): ?>
                        <button type="button" class="ov-range__btn<?= $rangeKey === 'day' ? ' is-active' : '' ?>" data-ov-range="<?= e($rangeKey) ?>" aria-pressed="<?= $rangeKey === 'day' ? 'true' : 'false' ?>" title="<?= e($rangeLabel) ?>"><?= e(ucfirst($rangeKey)) ?></button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </header>
        <?php if ($views === null): ?>
            <p class="field-hint">Views can't be shown yet. Run <code>migrate</code> in Terminal, then come back.</p>
        <?php else: ?>
            <?php $day = $views['day']; ?>
            <div class="ov-views__body">
                <div class="ov-views__chart">
                    <p class="ov-big"><strong data-ov-total><?= e($count($day['total'])) ?></strong> <span data-ov-caption>views in the last 30 days</span></p>
                    <?= App\View\Ui::chart(['type' => 'line', 'labels' => $day['labels'], 'datasets' => [['label' => 'Views', 'data' => $day['data'], 'color' => 'blue']]], ['label' => 'Page views', 'id' => 'ov-views-chart']) ?>
                </div>
                <div class="ov-views__top">
                    <h3>Top 5 pages</h3>
                    <ol class="ov-top" data-ov-top>
                        <?php foreach ($day['top'] as $page): ?>
                            <li><code><?= e($page['path']) ?></code><span><?= e($count($page['views'])) ?></span></li>
                        <?php endforeach; ?>
                    </ol>
                    <p class="field-hint ov-empty" data-ov-empty <?= $day['top'] !== [] ? 'hidden' : '' ?>>No views counted in this period yet.</p>
                </div>
            </div>
        <?php endif; ?>
    </section>

    <section class="ui-card ov-widget" aria-labelledby="ov-users-title">
        <header class="ov-widget__head">
            <h2 class="ov-widget__title" id="ov-users-title"><?= App\View\Ui::icon('users') ?><span>Users</span></h2>
        </header>
        <?php if ($overviewUsers === null): ?>
            <p class="field-hint">Users can't be counted right now.</p>
        <?php else: $u = $overviewUsers; ?>
            <p class="ov-big"><strong><?= e($count($u['total'])) ?></strong> <span>total users</span></p>
            <dl class="ov-stats">
                <div><dt><span class="ov-dot ov-dot--blue"></span>Host users</dt><dd><?= e($count($u['hosts'])) ?></dd></div>
                <div><dt><span class="ov-dot ov-dot--green"></span>Team users</dt><dd><?= e($count($u['team'])) ?></dd></div>
                <div><dt><span class="ov-dot ov-dot--gray"></span>Free users</dt><dd><?= e($count($u['free'])) ?></dd></div>
                <div><dt><span class="ov-dot ov-dot--orange"></span>Admins</dt><dd><?= e($count($u['admins'])) ?></dd></div>
            </dl>
            <p class="field-hint"><?= e($count($u['new_week'])) ?> new in the past 7 days<?= $u['demo'] > 0 ? ' · ' . e($count($u['demo'])) . ' demo accounts not counted' : '' ?></p>
        <?php endif; ?>
        <footer class="ov-widget__foot"><a class="button button-small" href="/admin?section=members">Users</a></footer>
    </section>

    <section class="ui-card ov-widget" aria-labelledby="ov-pay-title">
        <header class="ov-widget__head">
            <h2 class="ov-widget__title" id="ov-pay-title"><?= App\View\Ui::icon('billing') ?><span>Payments</span></h2>
        </header>
        <?php if ($overviewPayments === null || !$overviewPayments['ready']): ?>
            <p class="field-hint">Payments can't be shown yet. Run <code>migrate</code> in Terminal, then come back.</p>
        <?php else: $pay = $overviewPayments; ?>
            <p class="ov-big"><strong><?= e($money($pay['ytd'])) ?></strong> <span>total YTD (since Jan 1)</span></p>
            <dl class="ov-stats">
                <div><dt>Today</dt><dd><?= e($money($pay['today'])) ?></dd></div>
                <div><dt>Past week</dt><dd><?= e($money($pay['week'])) ?></dd></div>
                <div><dt>Past month</dt><dd><?= e($money($pay['month'])) ?></dd></div>
                <div><dt>Past year</dt><dd><?= e($money($pay['year'])) ?></dd></div>
                <div><dt>All time</dt><dd><?= e($money($pay['all'])) ?></dd></div>
            </dl>
            <p class="field-hint">Payments received, before fees<?= $pay['demo'] > 0 ? ' · demo payments not counted' : '' ?>.</p>
        <?php endif; ?>
        <footer class="ov-widget__foot">
            <a class="button button-small" href="/admin/settings?tab=plans">Payment Settings</a>
            <a class="button button-small button-secondary" href="/admin?section=financial">Financial</a>
        </footer>
    </section>

    <section class="ui-card ov-widget" aria-labelledby="ov-inbox-title">
        <header class="ov-widget__head">
            <h2 class="ov-widget__title" id="ov-inbox-title"><?= App\View\Ui::icon('bell') ?><span>Support &amp; messages</span></h2>
        </header>
        <?php if ($overviewInbox === null): ?>
            <p class="field-hint">Support tickets and messages can't be shown right now.</p>
        <?php else: $inbox = $overviewInbox; ?>
            <div class="ov-inbox">
                <a class="ov-inbox__count<?= $inbox['tickets_waiting'] > 0 ? ' has-items' : '' ?>" href="/admin?section=tickets&amp;filter=waiting">
                    <strong><?= e($count($inbox['tickets_waiting'])) ?></strong>
                    <span>support ticket<?= $inbox['tickets_waiting'] === 1 ? '' : 's' ?> waiting<?= $inbox['tickets_new'] > 0 ? ' · ' . e($count($inbox['tickets_new'])) . ' new' : '' ?></span>
                </a>
                <a class="ov-inbox__count<?= $inbox['messages_unread'] > 0 ? ' has-items' : '' ?>" href="/messenger?view=new">
                    <strong><?= e($count($inbox['messages_unread'])) ?></strong>
                    <span>unread message<?= $inbox['messages_unread'] === 1 ? '' : 's' ?></span>
                </a>
            </div>
            <?php if ($inbox['tickets'] !== [] || $inbox['messages'] !== []): ?>
                <ul class="ov-feed">
                    <?php foreach ($inbox['tickets'] as $ticket): ?>
                        <li><a href="/admin?section=tickets&amp;id=<?= e((string) $ticket['id']) ?>">
                            <span class="ov-feed__kind ov-feed__kind--ticket">Ticket</span>
                            <span class="ov-feed__text"><strong><?= e((string) $ticket['subject']) ?></strong> <small><?= e($who($ticket)) ?> · <?= e(App\View\Ui::ago((string) $ticket['updated_at'])) ?></small></span>
                        </a></li>
                    <?php endforeach; ?>
                    <?php foreach ($inbox['messages'] as $message): ?>
                        <li><a href="/messenger/message?id=<?= e((string) $message['id']) ?>">
                            <span class="ov-feed__kind ov-feed__kind--message"><?= (int) $message['is_priority'] === 1 ? 'Priority' : 'Message' ?></span>
                            <span class="ov-feed__text"><strong><?= e((string) $message['subject']) ?></strong> <small><?= e($who($message)) ?> · <?= e(App\View\Ui::ago((string) $message['created_at'])) ?></small></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="field-hint">All caught up: no tickets waiting and no unread messages.</p>
            <?php endif; ?>
        <?php endif; ?>
        <footer class="ov-widget__foot">
            <a class="button button-small" href="/admin?section=tickets">Support tickets</a>
            <a class="button button-small button-secondary" href="/messenger">Messages</a>
        </footer>
    </section>
</div>
