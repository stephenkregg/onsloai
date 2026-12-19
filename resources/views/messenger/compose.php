<section class="page-heading">
    <div>
        <p class="eyebrow">MESSENGER</p>
        <h1>Compose New Message</h1>
        <p class="page-subtitle">Send a message to a member of your team.</p>
    </div>
</section>

<?php if ($error !== null): ?>
    <div class="alert" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<section class="settings-card">
    <form class="settings-form" method="post" action="/messenger/send">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <label>
            To
            <input type="email" name="to" maxlength="255" required autocomplete="off" value="<?= e($old['to']) ?>" placeholder="name@example.com">
        </label>
        <label>
            Subject
            <input type="text" name="subject" maxlength="200" required value="<?= e($old['subject']) ?>">
        </label>
        <label>
            Message
            <textarea name="body" rows="8" maxlength="10000" required><?= e($old['body']) ?></textarea>
        </label>
        <label class="checkbox-label">
            <input type="checkbox" name="priority" value="1" <?= $old['priority'] ? 'checked' : '' ?>>
            Mark as priority
        </label>
        <div class="calendar-form-actions">
            <button class="button" type="submit">Send message</button>
            <a class="text-link" href="/messenger">Cancel</a>
        </div>
    </form>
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
<?php else: ?>
    <p class="page-subtitle messenger-team-hint">You can only message people on your team. <a href="/team">Manage your team</a>.</p>
<?php endif; ?>
