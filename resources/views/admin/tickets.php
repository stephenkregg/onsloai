<?php
/** @var array<string, mixed> $tickets */
$filters = App\Services\SupportTicketService::FILTERS;
$categories = App\Services\SupportTicketService::CATEGORIES;
$ticketLink = static fn (array $query): string => '/admin?' . http_build_query(['section' => 'tickets'] + $query);
$statusLabel = static fn (string $status): string => App\Services\SupportTicketService::STATUSES[$status] ?? $status;
$waited = static function (string $time): string {
    $hours = (time() - (int) strtotime($time . ' UTC')) / 3600;
    return $hours < 1 ? 'under 1 hour' : ($hours < 48 ? (int) $hours . ' hours' : (int) ($hours / 24) . ' days');
};
?>
<?php if (!$tickets['ready']): ?>
    <section class="admin-panel">
        <div>
            <p class="eyebrow">SUPPORT TICKETS</p>
            <h2>One database update needed</h2>
            <p>Open <a href="/admin?section=terminal">Terminal</a>, type <code>migrate</code>, enter your PIN, and click Run. Then come back here.</p>
        </div>
    </section>
<?php else: ?>
    <?php $autopilot = $tickets['autopilot']; ?>
    <?php if (!isset($tickets['ticket'])): ?>
    <section class="admin-panel autopilot-panel<?= $autopilot['active'] ? ' is-on' : '' ?>">
        <div class="autopilot-head">
            <div>
                <p class="eyebrow">AUTO PILOT</p>
                <h2><?= $autopilot['active'] ? 'On' : 'Off' ?>
                    <?php if ($autopilot['active']): ?><small>until <time data-local-time="<?= e((string) $autopilot['until']) ?>"><?= e((string) $autopilot['until']) ?> UTC</time></small><?php endif; ?>
                </h2>
                <p>While Auto Pilot is on, every new ticket gets the automatic reply below straight away. Tickets stay in <strong>New</strong>, so you still answer them yourself when you're back.</p>
            </div>
        </div>
        <form class="autopilot-form" method="post" action="/admin/tickets/autopilot">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="tz_offset" value="0" data-tz-offset>
            <label class="autopilot-wide">Automatic reply
                <textarea name="message" rows="3" maxlength="2000"><?= e($autopilot['message']) ?></textarea>
            </label>
            <label>Run until (your time)
                <input type="datetime-local" name="until" data-autopilot-until>
            </label>
            <div class="autopilot-buttons">
                <button class="button" type="submit" name="action" value="on"><?= $autopilot['active'] ? 'Update Auto Pilot' : 'Turn on Auto Pilot' ?></button>
                <?php if ($autopilot['active']): ?>
                    <button class="button button-secondary" type="submit" name="action" value="off" formnovalidate>Turn off</button>
                <?php endif; ?>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <?php if (isset($tickets['ticket'])): ?>
        <?php $ticket = $tickets['ticket']; ?>
        <a class="text-link member-back" href="<?= e($ticketLink([])) ?>">← All tickets</a>
        <?php if ($ticket === null): ?>
            <section class="admin-panel"><div><h2>Ticket not found</h2></div></section>
        <?php else: ?>
            <section class="admin-panel ticket-admin">
                <div class="ticket-thread-head">
                    <div>
                        <p class="eyebrow">TICKET #<?= e((string) $ticket['id']) ?> · <?= e($categories[$ticket['category']] ?? 'General') ?></p>
                        <h2><?= e((string) $ticket['subject']) ?></h2>
                        <p>From <a href="/admin?section=members&amp;id=<?= e((string) $ticket['user_id']) ?>"><?= e($ticket['first_name'] . ' ' . $ticket['last_name']) ?></a>
                            <code><?= e((string) $ticket['member_user_id']) ?></code> · <?= e((string) $ticket['email']) ?></p>
                    </div>
                    <span class="ticket-status ticket-status-<?= e((string) $ticket['status']) ?>"><?= e($statusLabel((string) $ticket['status'])) ?></span>
                </div>
                <ol class="ticket-messages">
                    <?php foreach ($ticket['messages'] as $message): ?>
                        <li class="ticket-message <?= (int) $message['is_admin'] === 1 ? 'from-support' : 'from-member' ?>">
                            <strong><?= (int) $message['is_admin'] === 1 ? ((int) $message['is_auto'] === 1 ? 'Auto Pilot' : 'Support (' . e(trim(($message['first_name'] ?? '') . ' ' . ($message['last_name'] ?? ''))) . ')') : e($ticket['first_name'] . ' ' . $ticket['last_name']) ?></strong>
                            <small><?= e(substr((string) $message['created_at'], 0, 16)) ?> UTC</small>
                            <p><?= e((string) $message['body']) ?></p>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <form class="ticket-reply" method="post" action="/admin/tickets/reply">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="id" value="<?= e((string) $ticket['id']) ?>">
                    <label for="admin-reply-body">Reply to <?= e((string) $ticket['first_name']) ?></label>
                    <textarea id="admin-reply-body" name="body" rows="5" maxlength="10000" required></textarea>
                    <div class="ticket-reply-buttons">
                        <button class="button" type="submit">Send reply</button>
                        <button class="button button-secondary" type="submit" name="and_close" value="1">Send &amp; close</button>
                    </div>
                </form>
                <form class="ticket-status-form" method="post" action="/admin/tickets/status">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="id" value="<?= e((string) $ticket['id']) ?>">
                    <?php if ($ticket['status'] === 'closed'): ?>
                        <button class="button button-secondary" type="submit" name="status" value="open">Reopen ticket</button>
                    <?php else: ?>
                        <button class="button button-secondary" type="submit" name="status" value="closed">Close without replying</button>
                    <?php endif; ?>
                </form>
            </section>
        <?php endif; ?>
    <?php else: ?>
        <?php $list = $tickets['list']; ?>
        <section class="admin-panel members-panel">
            <form class="members-search" method="get" action="/admin">
                <input type="hidden" name="section" value="tickets">
                <input type="hidden" name="filter" value="<?= e($tickets['filter']) ?>">
                <?= icon_svg('search', 'nav-icon') ?>
                <input type="search" name="q" value="<?= e($tickets['query']) ?>" placeholder="Search by subject, name, email, or User ID" aria-label="Search tickets">
                <button class="button" type="submit">Search</button>
            </form>
            <nav class="members-filters" aria-label="Ticket status">
                <?php foreach ($filters as $filterKey => $filterLabel): ?>
                    <a href="<?= e($ticketLink(['filter' => $filterKey, 'q' => $tickets['query']])) ?>" class="<?= $tickets['filter'] === $filterKey ? 'active' : '' ?>">
                        <?= e($filterLabel) ?> <span class="tab-count"><?= e((string) ($tickets['counts'][$filterKey] ?? 0)) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
            <?php if ($list['rows'] === []): ?>
                <div class="empty-state"><strong>No tickets here</strong><span><?= $tickets['filter'] === 'waiting' ? 'Nobody is waiting for a reply. 🎉' : 'Try a different filter.' ?></span></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="admin-table members-table">
                        <thead><tr><th>#</th><th>Subject</th><th>Member</th><th>Topic</th><th>Status</th><th>Waiting</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($list['rows'] as $row): ?>
                            <?php $viewUrl = $ticketLink(['id' => $row['id']]); ?>
                            <tr class="member-row<?= $row['status'] === 'new' ? ' ticket-unread' : '' ?>">
                                <td><?= e((string) $row['id']) ?></td>
                                <td><a href="<?= e($viewUrl) ?>"><?= e((string) $row['subject']) ?></a><?= (int) $row['auto_replied'] === 1 ? ' <span class="demo-tag">auto-replied</span>' : '' ?></td>
                                <td><?= e($row['first_name'] . ' ' . $row['last_name']) ?> <code><?= e((string) $row['user_id']) ?></code></td>
                                <td><?= e($categories[$row['category']] ?? 'General') ?></td>
                                <td><span class="ticket-status ticket-status-<?= e((string) $row['status']) ?>"><?= e($statusLabel((string) $row['status'])) ?></span></td>
                                <td><?= in_array($row['status'], ['new', 'open'], true) ? e($waited((string) $row['last_member_message_at'])) : '—' ?></td>
                                <td class="member-actions"><a href="<?= e($viewUrl) ?>" title="Open" aria-label="Open ticket <?= e((string) $row['id']) ?>"><?= icon_svg('eye', 'nav-icon') ?></a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php if ($list['pages'] > 1): ?>
                <nav class="members-pages" aria-label="Pages">
                    <?php if ($list['page'] > 1): ?><a href="<?= e($ticketLink(['filter' => $tickets['filter'], 'q' => $tickets['query'], 'page' => $list['page'] - 1])) ?>">← Previous</a><?php endif; ?>
                    <span>Page <?= e((string) $list['page']) ?> of <?= e((string) $list['pages']) ?></span>
                    <?php if ($list['page'] < $list['pages']): ?><a href="<?= e($ticketLink(['filter' => $tickets['filter'], 'q' => $tickets['query'], 'page' => $list['page'] + 1])) ?>">Next →</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    <?php endif; ?>
<?php endif; ?>
