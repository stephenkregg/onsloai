<section class="page-heading">
    <div>
        <p class="eyebrow">MESSENGER<?= (int) $message['is_priority'] === 1 ? ' · PRIORITY' : '' ?></p>
        <h1><?= e($message['subject']) ?></h1>
        <?php $senderName = trim($message['sender_first_name'] . ' ' . $message['sender_last_name']); ?>
        <?php $isSender = (int) $message['sender_id'] === (int) $user['id']; ?>
        <?php $counterpartyName = $isSender ? trim($message['recipient_first_name'] . ' ' . $message['recipient_last_name']) : $senderName; ?>
        <?php $counterpartyEmail = $isSender ? $message['recipient_email'] : $message['sender_email']; ?>
        <p class="page-subtitle message-sender"><?= user_avatar($isSender ? (int) $message['recipient_id'] : (int) $message['sender_id'], $counterpartyName, 'sm') ?> <span><?= $isSender ? 'To ' : 'From ' ?><?= e($counterpartyName) ?> (<?= e($counterpartyEmail) ?>) · <?= e(gmdate('M j, Y g:i A', strtotime($message['created_at'] . ' UTC'))) ?> UTC</span></p>
    </div>
    <?php if (!$isSender): ?><a class="button button-small" href="/messenger/compose?to=<?= rawurlencode($message['sender_email']) ?>&amp;subject=<?= rawurlencode('Re: ' . $message['subject']) ?>">Reply</a><?php endif; ?>
</section>

<section class="settings-card messenger-body"><?= nl2br(e($message['body'])) ?></section>
<p><a class="text-link" href="/messenger">← Back to messages</a></p>
