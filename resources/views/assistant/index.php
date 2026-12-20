<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type'] ?? 'error') ?>" role="status"><?= e($flashMessage['message'] ?? '') ?></div>
<?php endif; ?>

<section class="assistant-shell" aria-label="Assistant" data-assistant>
    <div class="assistant-conversation">
        <div class="assistant-welcome" data-assistant-welcome<?= $conversation === null && $messages === [] ? '' : ' hidden' ?>>
            <?= icon_tile('robot', 'lg') ?>
            <?php if (($currentProject ?? null) !== null && $conversation === null): ?>
                <p class="ai-project-badge"><?= icon_svg('folder', 'ai-card-icon') ?> <?= e($currentProject['name']) ?></p>
            <?php endif; ?>
            <h1>What can I help with?</h1>
            <p>Ask a question, attach a photo or document, or tap the mic and talk.</p>
            <div class="ai-suggestions">
                <button type="button" data-suggest="Write a friendly email to my team about ">✉️ Write an email</button>
                <button type="button" data-suggest="Summarize this document: ">📄 Summarize a document</button>
                <button type="button" data-suggest="Create a picture of ">🎨 Create a picture</button>
                <button type="button" data-suggest="Write a social media post about ">📣 Write a post</button>
            </div>
        </div>
        <div class="assistant-messages" aria-live="polite" data-assistant-messages>
            <?php if ($messages !== []): ?>
                <?php require __DIR__ . '/messages.php'; ?>
            <?php endif; ?>
        </div>

        <div class="ai-thinking" data-assistant-thinking hidden role="status" aria-live="polite">
            <span class="ai-thinking-orb" aria-hidden="true"><span></span><span></span><span></span></span>
            <span class="ai-thinking-text" data-thinking-text>Thinking…</span>
        </div>
        <div class="ai-error" data-assistant-error hidden role="alert"></div>

        <form class="assistant-composer ai-composer" method="post" action="/assistant/send" enctype="multipart/form-data" data-assistant-form>
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="conversation_id" value="<?= $conversation !== null ? (int) $conversation['id'] : '' ?>" data-conversation-id>
            <?php if (($currentProject ?? null) !== null): ?>
                <input type="hidden" name="project_id" value="<?= (int) $currentProject['id'] ?>">
            <?php endif; ?>
            <div class="ai-attachments" data-attachment-list hidden></div>
            <label class="sr-only" for="assistant-message">Your message</label>
            <textarea id="assistant-message" name="message" rows="1" maxlength="<?= !empty($user['is_admin']) ? \App\Http\Controllers\AssistantController::ADMIN_MAX_CHARACTERS : \App\Http\Controllers\AssistantController::MEMBER_MAX_CHARACTERS ?>" placeholder="Message Assistant…" data-assistant-input></textarea>
            <div class="ai-composer-bar">
                <div class="ai-plus">
                    <button class="ai-round" type="button" data-plus-toggle aria-expanded="false" aria-label="Add photos, videos and files" title="Add"><?= icon_svg('plus', 'ai-round-icon') ?></button>
                    <div class="ai-plus-menu" data-plus-menu hidden>
                        <button type="button" data-pick="image"><?= icon_svg('image', 'ai-tool-icon') ?> Image</button>
                        <button type="button" data-pick="video"><?= icon_svg('video', 'ai-tool-icon') ?> Video</button>
                        <button type="button" data-pick="camera"><?= icon_svg('camera', 'ai-tool-icon') ?> Camera</button>
                        <button type="button" data-pick="document"><?= icon_svg('note', 'ai-tool-icon') ?> Document</button>
                    </div>
                    <input type="file" accept="image/jpeg,image/png,image/gif,image/webp" multiple hidden data-file-input="image">
                    <input type="file" accept="video/mp4,video/webm,video/quicktime" hidden data-file-input="video">
                    <input type="file" accept="image/*" capture="environment" hidden data-file-input="camera">
                    <input type="file" accept=".pdf,.docx,.txt,.md,.csv,.json,.html,.xml,.js,.ts,.php,.py,.css,.sql,.yml,.yaml,.log" multiple hidden data-file-input="document">
                    <input type="file" name="attachments[]" multiple hidden data-file-carrier>
                </div>
                <?php if (!empty($user['is_admin'])): ?>
                    <label class="ai-builder-toggle" title="Admins only: let the Assistant change ONSLO's code. Changes wait for your review.">
                        <input type="checkbox" name="builder" value="1" data-builder-toggle>
                        <span><?= icon_svg('terminal', 'ai-tool-icon') ?> Website builder</span>
                    </label>
                <?php endif; ?>
                <span class="ai-composer-hint" data-composer-hint>Enter to send · Shift+Enter for a new line</span>
                <button class="ai-round ai-mic" type="button" data-mic aria-pressed="false" aria-label="Talk to type" title="Talk to type"><?= icon_svg('mic', 'ai-round-icon') ?></button>
                <button class="ai-round ai-send" type="submit" aria-label="Send" title="Send" data-send><?= icon_svg('send', 'ai-round-icon') ?></button>
            </div>
        </form>
    </div>
</section>

<dialog class="ai-camera" data-camera-dialog aria-label="Take a photo">
    <video data-camera-video autoplay playsinline muted></video>
    <canvas data-camera-canvas hidden></canvas>
    <div class="ai-camera-bar">
        <button class="button button-secondary" type="button" data-camera-cancel>Cancel</button>
        <button class="button" type="button" data-camera-shoot>Take photo</button>
    </div>
</dialog>
<div class="ai-toast" data-assistant-toast hidden role="status"></div>
<script src="/assets/js/assistant.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/assets/js/assistant.js') ?>" defer></script>
