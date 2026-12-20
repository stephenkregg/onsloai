<section class="usage-blocked">
    <span class="icon-tile tile-blue icon-tile-lg" aria-hidden="true"><?= icon_svg('storage', 'icon-tile-svg') ?></span>
    <?php if ($suspended): ?>
        <h1>Your team access is paused</h1>
        <p>Your Host has suspended your access, so shared drives are hidden for now. Ask them to resume it on their Team page.</p>
    <?php elseif ($teamMember): ?>
        <h1>No drives shared with you yet</h1>
        <p>Your Host chooses which drives you can use. Ask them to share one with you from Storage → Manage access.</p>
    <?php else: ?>
        <h1>No storage drives yet</h1>
        <p>Your storage isn't set up. Please contact support so we can fix it.</p>
    <?php endif; ?>
    <div class="storage-alert-actions"><a class="button button-secondary" href="/team">Go to Team</a></div>
</section>
