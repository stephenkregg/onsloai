<?php
/**
 * @var list<array<string, mixed>> $messages
 * @var array<int, list<array<string, mixed>>> $attachments
 */
$fileUrl = static fn (int $id): string => '/assistant/file?id=' . $id;
$feedback = [];
try {
    $ids = array_map(static fn (array $m): int => (int) $m['id'], $messages);
    if ($ids !== []) {
        $feedbackRows = app_db()->prepare('SELECT message_id, rating FROM ai_feedback WHERE user_id = :user_id AND message_id IN (' . implode(',', $ids) . ')');
        $feedbackRows->execute(['user_id' => (int) (current_user()['id'] ?? 0)]);
        foreach ($feedbackRows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $feedback[(int) $row['message_id']] = $row['rating'];
        }
    }
} catch (\PDOException) {
}
$publicView = false;
?>
<?php foreach ($messages as $message): ?>
    <?php $messageAttachments = $attachments[(int) $message['id']] ?? []; ?>
    <?php if ($message['role'] === 'user'): ?>
        <article class="assistant-message from-user">
            <?php if ($messageAttachments !== []): ?>
                <div class="ai-attached">
                    <?php foreach ($messageAttachments as $file): ?>
                        <?php if ($file['kind'] === 'image'): ?>
                            <a class="ai-attached-image" href="<?= e($fileUrl((int) $file['id'])) ?>" target="_blank" rel="noopener"><img src="<?= e($fileUrl((int) $file['id'])) ?>" alt="<?= e($file['file_name']) ?>" loading="lazy"></a>
                        <?php elseif ($file['kind'] === 'video'): ?>
                            <video class="ai-attached-video" src="<?= e($fileUrl((int) $file['id'])) ?>" controls preload="metadata"></video>
                        <?php else: ?>
                            <a class="ai-file-chip" href="<?= e($fileUrl((int) $file['id']) . '&download=1') ?>"><?= icon_svg('note', 'ai-card-icon') ?> <?= e($file['file_name']) ?></a>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <p><?= nl2br(e((string) $message['content']), false) ?></p>
        </article>
    <?php else: ?>
        <article class="assistant-message from-assistant">
            <span class="assistant-message-label"><?= icon_svg('robot', 'ai-label-icon') ?> Assistant</span>
            <?php require __DIR__ . '/answer.php'; ?>
            <div class="ai-answer-tools">
                <button class="ai-tool" type="button" data-copy-answer title="Copy"><?= icon_svg('copy', 'ai-tool-icon') ?><span>Copy</span></button>
                <button class="ai-tool" type="button" data-read-aloud title="Read aloud" aria-pressed="false"><?= icon_svg('speaker', 'ai-tool-icon') ?><span>Listen</span></button>
                <?php $rating = $feedback[(int) $message['id']] ?? ''; ?>
                <button class="ai-tool ai-thumb<?= $rating === 'up' ? ' is-on' : '' ?>" type="button" data-feedback="up" title="Good answer" aria-pressed="<?= $rating === 'up' ? 'true' : 'false' ?>"><?= icon_svg('thumb-up', 'ai-tool-icon') ?></button>
                <button class="ai-tool ai-thumb<?= $rating === 'down' ? ' is-on' : '' ?>" type="button" data-feedback="down" title="Bad answer" aria-pressed="<?= $rating === 'down' ? 'true' : 'false' ?>"><?= icon_svg('thumb-down', 'ai-tool-icon') ?></button>
                <a class="ai-tool" href="/assistant/download?message=<?= (int) $message['id'] ?>&amp;format=txt" title="Download"><?= icon_svg('download', 'ai-tool-icon') ?><span>Download</span></a>
                <div class="ai-share">
                    <button class="ai-tool" type="button" data-share-toggle aria-expanded="false" title="Share"><?= icon_svg('share', 'ai-tool-icon') ?><span>Share</span></button>
                    <div class="ai-share-menu" data-share-menu hidden>
                        <button type="button" data-share="download"><?= icon_svg('download', 'ai-tool-icon') ?> Download</button>
                        <button type="button" data-share="email"><?= icon_svg('mail-new', 'ai-tool-icon') ?> Email link</button>
                        <button type="button" data-share="copy-link"><?= icon_svg('link', 'ai-tool-icon') ?> Copy link</button>
                        <button type="button" data-share="facebook"><span class="ai-brand ai-brand-facebook">f</span> Facebook</button>
                        <button type="button" data-share="x"><span class="ai-brand ai-brand-x">X</span> X</button>
                        <button type="button" data-share="instagram"><span class="ai-brand ai-brand-instagram">◎</span> Instagram</button>
                        <button type="button" data-share="tiktok"><span class="ai-brand ai-brand-tiktok">♪</span> TikTok</button>
                        <button type="button" data-share="more" data-share-native hidden><?= icon_svg('more', 'ai-tool-icon') ?> More…</button>
                        <button type="button" data-share="stop" class="ai-share-stop">Stop sharing link</button>
                    </div>
                </div>
            </div>
        </article>
    <?php endif; ?>
<?php endforeach; ?>
