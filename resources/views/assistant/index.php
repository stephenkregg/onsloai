<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type'] ?? 'error') ?>" role="status"><?= e($flashMessage['message'] ?? '') ?></div>
<?php endif; ?>

<section class="assistant-shell" aria-label="Assistant">
    <div class="assistant-conversation">
        <?php if ($conversation === null && $messages === []): ?>
            <div class="assistant-welcome">
                <?= icon_tile('robot', 'lg') ?>
                <h1>What can I help with?</h1>
                <p>Ask a question, explore an idea, or start a project.</p>
            </div>
        <?php else: ?>
            <div class="assistant-messages" aria-live="polite">
                <?php foreach ($messages as $message): ?>
                    <article class="assistant-message <?= $message['role'] === 'user' ? 'from-user' : 'from-assistant' ?>">
                        <span class="assistant-message-label"><?= $message['role'] === 'user' ? 'You' : 'Assistant' ?></span>
                        <p><?= nl2br(e($message['content']), false) ?></p>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form class="assistant-composer" method="post" action="/assistant/send">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <?php if ($conversation !== null): ?>
                <input type="hidden" name="conversation_id" value="<?= (int) $conversation['id'] ?>">
            <?php endif; ?>
            <label class="sr-only" for="assistant-message">Your message</label>
            <textarea id="assistant-message" name="message" rows="3" maxlength="4000"
                      placeholder="Message Assistant…" required></textarea>
            <div class="assistant-composer-footer">
                <span>Up to 4,000 characters</span>
                <button class="button button-small" type="submit">Send</button>
            </div>
        </form>
    </div>
</section>

<!-- Social Intents chat widget (Claude) for the Assistant page -->
<script src="https://chat.socialintents.com/api/chat/socialintents.1.5.js#2c9fa8e7a271280401a27ac3b662116f" async="async"></script>
