<?php
/** @var array{type: string, key: string} $part */
$builderRows = app_db()->prepare('SELECT * FROM ai_builder_drafts WHERE draft_key = :key AND user_id = :user_id ORDER BY path');
$builderRows->execute(['key' => $part['key'], 'user_id' => (int) (current_user()['id'] ?? 0)]);
$builderFiles = $builderRows->fetchAll(PDO::FETCH_ASSOC);
$pendingFiles = array_values(array_filter($builderFiles, static fn (array $f): bool => $f['saved_branch'] === null));
$savedBranch = $pendingFiles === [] && $builderFiles !== [] ? (string) $builderFiles[0]['saved_branch'] : null;
?>
<section class="ai-card ai-builder">
    <header>
        <span class="ai-card-kind"><?= icon_svg('terminal', 'ai-card-icon') ?> Website builder</span>
        <strong><?= $pendingFiles !== [] ? count($pendingFiles) . ' file' . (count($pendingFiles) === 1 ? '' : 's') . ' ready to review' : ($savedBranch !== null ? 'Saved to GitHub' : 'No changes') ?></strong>
    </header>
    <?php if ($pendingFiles !== []): ?>
        <?php foreach ($pendingFiles as $file): ?>
            <?php $diff = \App\Services\BuilderToolbox::diff($file['original'] ?? null, (int) $file['is_delete'] === 1 ? null : ($file['content'] ?? '')); ?>
            <details class="ai-builder-file">
                <summary>
                    <span class="ai-builder-tag ai-builder-<?= (int) $file['is_delete'] === 1 ? 'delete' : ($file['original'] === null ? 'new' : 'edit') ?>"><?= (int) $file['is_delete'] === 1 ? 'Delete' : ($file['original'] === null ? 'New' : 'Changed') ?></span>
                    <code><?= e((string) $file['path']) ?></code>
                    <small>+<?= count(array_filter($diff, static fn (array $l): bool => $l[0] === '+')) ?> −<?= count(array_filter($diff, static fn (array $l): bool => $l[0] === '-')) ?></small>
                </summary>
                <pre class="ai-diff"><?php foreach ($diff as [$sign, $line]): ?><span class="ai-diff-<?= $sign === '+' ? 'add' : ($sign === '-' ? 'del' : 'same') ?>"><?= e($sign . ' ' . $line) ?></span><?php endforeach; ?></pre>
            </details>
        <?php endforeach; ?>
        <footer class="ai-action-bar">
            <form method="post" action="/assistant/builder" data-pin data-confirm="Save these <?= count($pendingFiles) ?> file changes to a new claude/ branch on GitHub? They go live only when you press Receive Claude.">
                <input type="hidden" name="_token" value="<?= e($csrfToken ?? \App\Support\Csrf::token()) ?>">
                <input type="hidden" name="draft_key" value="<?= e($part['key']) ?>">
                <input type="hidden" name="decision" value="save">
                <input type="text" name="summary" maxlength="120" placeholder="Short description (optional)" class="ai-builder-summary">
                <button class="button" type="submit">Save to GitHub</button>
            </form>
            <form method="post" action="/assistant/builder" data-confirm="Throw away these drafted changes?">
                <input type="hidden" name="_token" value="<?= e($csrfToken ?? \App\Support\Csrf::token()) ?>">
                <input type="hidden" name="draft_key" value="<?= e($part['key']) ?>">
                <input type="hidden" name="decision" value="discard">
                <button class="button button-secondary" type="submit">Discard</button>
            </form>
            <span class="ai-action-note">Nothing changes on the site until you save and press Receive Claude.</span>
        </footer>
    <?php elseif ($savedBranch !== null): ?>
        <footer class="ai-action-bar"><span class="ai-action-result">✓ Saved as <code><?= e($savedBranch) ?></code>. Press <a href="/admin">Receive Claude</a> in Admin to put it live.</span></footer>
    <?php endif; ?>
</section>
