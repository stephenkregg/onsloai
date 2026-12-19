<section class="page-heading">
    <div>
        <p class="eyebrow">HELP</p>
        <h1>Contact support</h1>
        <p class="page-subtitle">Ask a question or report a problem. We reply here, and you'll get a notice when we do.</p>
    </div>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<?php if (!$ready): ?>
    <section class="settings-card"><h2>Support tickets are being set up</h2><p>Please email <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> for now.</p></section>
<?php elseif ($ticket !== null): ?>
    <a class="text-link member-back" href="/help/tickets">← My tickets</a>
    <section class="settings-card ticket-thread">
        <div class="ticket-thread-head">
            <h2><?= e((string) $ticket['subject']) ?></h2>
            <span class="ticket-status ticket-status-<?= e((string) $ticket['status']) ?>"><?= e($ticket['status'] === 'replied' ? 'Support replied' : ($ticket['status'] === 'closed' ? 'Closed' : 'Waiting for support')) ?></span>
        </div>
        <p class="field-hint"><?= e($categories[$ticket['category']] ?? 'General question') ?> · Ticket #<?= e((string) $ticket['id']) ?> · opened <?= e(substr((string) $ticket['created_at'], 0, 16)) ?> UTC</p>
        <ol class="ticket-messages">
            <?php foreach ($ticket['messages'] as $message): ?>
                <li class="ticket-message <?= (int) $message['is_admin'] === 1 ? 'from-support' : 'from-member' ?>">
                    <strong><?= (int) $message['is_admin'] === 1 ? ((int) $message['is_auto'] === 1 ? 'ONSLO AI Support (automatic reply)' : 'ONSLO AI Support') : 'You' ?></strong>
                    <small><?= e(substr((string) $message['created_at'], 0, 16)) ?> UTC</small>
                    <p><?= e((string) $message['body']) ?></p>
                </li>
            <?php endforeach; ?>
        </ol>
        <form class="ticket-reply" method="post" action="/help/tickets/reply">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="id" value="<?= e((string) $ticket['id']) ?>">
            <label for="ticket-reply-body"><?= $ticket['status'] === 'closed' ? 'Need more help? Replying reopens this ticket.' : 'Add a reply' ?></label>
            <textarea id="ticket-reply-body" name="body" rows="4" maxlength="10000" required></textarea>
            <button class="button" type="submit">Send reply</button>
        </form>
    </section>
<?php else: ?>
    <section class="settings-card" id="new">
        <h2>Open a new ticket</h2>
        <form class="ticket-new" method="post" action="/help/tickets">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <label>Subject <input name="subject" maxlength="200" required placeholder="e.g. I can't upload a file"></label>
            <label>Topic
                <select name="category">
                    <?php foreach ($categories as $key => $label): ?>
                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="ticket-new-wide">How can we help? <textarea name="body" rows="6" maxlength="10000" required></textarea></label>
            <div><button class="button" type="submit">Send to support</button></div>
        </form>
    </section>

    <section class="settings-card" id="my-tickets">
        <h2>My tickets</h2>
        <?php if ($tickets === []): ?>
            <p>You haven't opened any tickets yet.</p>
        <?php else: ?>
            <ul class="ticket-list">
                <?php foreach ($tickets as $item): ?>
                    <li>
                        <a href="/help/tickets?id=<?= e((string) $item['id']) ?>"><?= e((string) $item['subject']) ?></a>
                        <?php if ($item['status'] === 'replied' && $item['member_read_at'] === null): ?><span class="ticket-new-reply">New reply</span><?php endif; ?>
                        <span class="ticket-status ticket-status-<?= e((string) $item['status']) ?>"><?= e($item['status'] === 'replied' ? 'Support replied' : ($item['status'] === 'closed' ? 'Closed' : 'Waiting for support')) ?></span>
                        <small><?= e(substr((string) $item['updated_at'], 0, 10)) ?></small>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>
