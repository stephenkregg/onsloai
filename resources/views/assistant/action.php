<?php
/** @var array<string, mixed> $action  a row of ai_pending_actions */
$payload = json_decode((string) $action['payload'], true) ?: [];
$isMessage = $action['kind'] === 'messenger_send';
$status = (string) $action['status'];
?>
<section class="ai-card ai-action ai-action-<?= e($status) ?>" data-action-card data-action-id="<?= (int) $action['id'] ?>">
    <header>
        <span class="ai-card-kind"><?= icon_svg($isMessage ? 'mail-new' : 'calendar', 'ai-card-icon') ?> <?= $isMessage ? 'Message' : 'Calendar' ?></span>
        <strong><?= e((string) ($payload['summary'] ?? 'Action')) ?></strong>
    </header>
    <?php if ($isMessage): ?>
        <dl class="ai-action-details">
            <dt>To</dt><dd><?= e((string) ($payload['to_name'] ?? '')) ?> <small><?= e((string) ($payload['to_email'] ?? '')) ?></small></dd>
            <dt>Subject</dt><dd><?= e((string) ($payload['subject'] ?? '')) ?></dd>
        </dl>
        <div class="ai-paste-body"><?= e((string) ($payload['body'] ?? '')) ?></div>
    <?php endif; ?>
    <footer class="ai-action-bar">
        <?php if ($status === 'pending'): ?>
            <button class="button" type="button" data-action-decision="confirm"><?= $isMessage ? 'Send' : 'Confirm' ?></button>
            <button class="button button-secondary" type="button" data-action-decision="cancel">Cancel</button>
            <span class="ai-action-note">Nothing happens until you press <?= $isMessage ? 'Send' : 'Confirm' ?>.</span>
        <?php else: ?>
            <span class="ai-action-result"><?= $status === 'done' ? '✓ ' : '' ?><?= e((string) ($action['result'] ?? ucfirst($status))) ?></span>
        <?php endif; ?>
    </footer>
</section>
