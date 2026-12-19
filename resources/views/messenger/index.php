<section class="page-heading">
    <div>
        <p class="eyebrow">MESSENGER</p>
        <h1><?= e($viewLabel) ?> messages</h1>
        <p class="page-subtitle">Messages from other ONSLO AI members.</p>
    </div>
    <a class="button button-small" href="/messenger/compose">Compose New Message</a>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<nav class="messenger-tabs" aria-label="Message folders">
    <?php foreach (['new' => ['Unread', 'mail-new'], 'read' => ['Read', 'mail-read'], 'priority' => ['Important', 'priority'], 'sent' => ['Sent', 'mail-read'], 'trash' => ['Trash', 'trash']] as $viewKey => [$label, $viewIcon]): ?>
        <a class="<?= $view === $viewKey ? 'active' : '' ?>" href="/messenger?view=<?= e($viewKey) ?>" <?= $view === $viewKey ? 'aria-current="page"' : '' ?>>
            <?= icon_tile($viewIcon, 'xs') ?><?= e($label) ?> <span class="nav-count"><?= (int) $messageCounts[$viewKey === 'priority' ? 'priority' : $viewKey] ?></span>
        </a>
    <?php endforeach; ?>
</nav>

<?php if ($view === 'trash' && $messages !== []): ?>
    <form class="messenger-empty-trash" method="post" action="/messenger/empty-trash" data-confirm="Permanently empty Trash?">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <button class="button button-small button-secondary" type="submit">Empty trash</button>
    </form>
<?php endif; ?>

<section class="settings-card messenger-list">
    <?php if ($messages === []): ?>
        <p class="page-subtitle">No <?= e(strtolower($viewLabel)) ?> messages.</p>
    <?php else: ?>
        <?php foreach ($messages as $message): ?>
            <div class="messenger-row <?= $message['read_at'] === null ? 'unread' : '' ?>">
                <a class="messenger-row-main" href="/messenger/message?id=<?= e((string) $message['id']) ?>">
                <?php $senderName = trim($message['sender_first_name'] . ' ' . $message['sender_last_name']); ?>
                <?php $displayName = $view === 'sent' ? trim($message['recipient_first_name'] . ' ' . $message['recipient_last_name']) : $senderName; ?>
                <span class="messenger-from"><?= user_avatar($view === 'sent' ? (int) $message['recipient_id'] : (int) $message['sender_id'], $displayName, 'sm') ?><span><?= $view === 'sent' ? 'To ' : '' ?><?= e($displayName) ?></span></span>
                <span class="messenger-subject">
                    <?php if ((int) $message['is_priority'] === 1): ?><span class="messenger-priority">Priority</span><?php endif; ?>
                    <?= e($message['subject']) ?>
                </span>
                <time class="messenger-date" datetime="<?= e($message['created_at']) ?>"><?= e(gmdate('M j, Y', strtotime($message['created_at'] . ' UTC'))) ?></time>
                </a>
                <?php if ($view !== 'trash'): ?>
                    <form class="messenger-row-action" method="post" action="/messenger/trash">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="message_id" value="<?= e((string) $message['id']) ?>">
                        <button class="icon-button" type="submit" aria-label="Move <?= e($message['subject']) ?> to Trash" title="Move to Trash"><?= icon_tile('trash', 'xs') ?></button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>

<?php if ($teamMembers !== []): ?>
    <section class="settings-card messenger-contacts">
        <h2>Team members</h2>
        <div class="team-member-list">
            <?php foreach ($teamMembers as $member): ?>
                <?php $memberName = trim($member['first_name'] . ' ' . $member['last_name']); ?>
                <a class="team-member-row" href="/messenger/compose?to=<?= rawurlencode($member['email']) ?>">
                    <?= user_avatar((int) $member['id'], $memberName, 'sm') ?>
                    <span class="team-member-details"><strong><?= e($memberName) ?></strong><span><?= e($member['email']) ?></span></span>
                    <?= icon_tile('compose', 'xs') ?>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
