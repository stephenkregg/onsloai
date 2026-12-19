<section class="page-heading">
    <div>
        <p class="eyebrow">TEAM INVITATION</p>
        <h1>Join a team</h1>
        <p class="page-subtitle">Accept this invitation to join the Host Member’s team. Team access requires an active monthly plan.</p>
    </div>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<section class="settings-card team-empty">
    <span class="icon-tile tile-purple icon-tile-lg" aria-hidden="true"><?= icon_svg('users', 'icon-tile-svg') ?></span>
    <h2>Confirm your team invitation</h2>
    <p class="page-subtitle">This is a single-use invitation link. Accept it to share the host’s team storage and messaging.</p>
    <form method="post" action="/team/invitations/phone/accept">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <button class="button button-small" type="submit">Accept invitation</button>
        <a class="button button-small button-ghost" href="/team">Not now</a>
    </form>
</section>
