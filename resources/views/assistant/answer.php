<?php
/**
 * One Assistant answer, split into its parts.
 * @var array<string, mixed> $message
 * @var callable(int): string $fileUrl
 * @var bool $publicView
 */
use App\Services\AssistantFormatter;

$parts = AssistantFormatter::parts((string) $message['content']);
$downloadBase = $publicView ? '/shared?t=' . rawurlencode((string) ($shareToken ?? '')) . '&' : '/assistant/download?message=' . (int) $message['id'] . '&';
?>
<div class="ai-answer" data-answer data-message-id="<?= (int) $message['id'] ?>">
    <?php foreach ($parts as $index => $part): ?>
        <?php if ($part['type'] === 'text'): ?>
            <div class="ai-text"><?= AssistantFormatter::markdown($part['body']) ?></div>
        <?php elseif ($part['type'] === 'paste'): ?>
            <section class="ai-card ai-paste">
                <header>
                    <span class="ai-card-kind"><?= icon_svg('copy', 'ai-card-icon') ?> Ready to paste</span>
                    <strong><?= e($part['title']) ?></strong>
                    <button class="ai-chip-button" type="button" data-copy-target>Copy</button>
                </header>
                <div class="ai-paste-body" data-copy-source><?= e($part['body']) ?></div>
            </section>
        <?php elseif ($part['type'] === 'document'): ?>
            <section class="ai-card ai-document" data-document>
                <header>
                    <span class="ai-card-kind"><?= icon_svg('note', 'ai-card-icon') ?> Document</span>
                    <strong><?= e($part['title']) ?></strong>
                    <span class="ai-card-actions">
                        <button class="ai-chip-button" type="button" data-copy-target>Copy</button>
                        <a class="ai-chip-button" href="<?= e($downloadBase . 'part=' . $index . '&format=doc') ?>">Word</a>
                        <a class="ai-chip-button" href="<?= e($downloadBase . 'part=' . $index . '&format=md') ?>">.md</a>
                    </span>
                </header>
                <div class="ai-document-body"><?= AssistantFormatter::markdown($part['body']) ?></div>
                <div class="ai-copy-plain" data-copy-source hidden><?= e($part['body']) ?></div>
                <button class="ai-document-more" type="button" data-document-toggle>Show all</button>
            </section>
        <?php elseif ($part['type'] === 'builder' && !$publicView && !empty(current_user()['is_admin'])): ?>
            <?php require __DIR__ . '/builder.php'; ?>
        <?php elseif ($part['type'] === 'action' && !$publicView): ?>
            <?php
            $actionRow = app_db()->prepare('SELECT * FROM ai_pending_actions WHERE id = :id AND user_id = :user_id');
            $actionRow->execute(['id' => $part['id'], 'user_id' => (int) (current_user()['id'] ?? 0)]);
            $action = $actionRow->fetch(PDO::FETCH_ASSOC);
            if (is_array($action)) {
                require __DIR__ . '/action.php';
            }
            ?>
        <?php elseif ($part['type'] === 'image' && ($part['id'] ?? 0) > 0): ?>
            <figure class="ai-card ai-image">
                <img src="<?= e($fileUrl((int) $part['id'])) ?>" alt="<?= e($part['prompt']) ?>" loading="lazy">
                <figcaption>
                    <span><?= e($part['prompt']) ?></span>
                    <a class="ai-chip-button" href="<?= e($fileUrl((int) $part['id']) . '&download=1') ?>" download>Download</a>
                </figcaption>
            </figure>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
