<section class="page-heading">
    <div>
        <p class="eyebrow">UPGRADE</p>
        <h1>Get more room</h1>
        <p class="page-subtitle">You're on <strong><?= e($currentPlan['display_name']) ?></strong>. Storage <?= e((string) $usage['storage']) ?>% used · Assistant tokens <?= e((string) $usage['tokens']) ?>% used.</p>
    </div>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<?php if ($plans === []): ?>
    <section class="admin-panel plan-panel">
        <h2>You're on our biggest plan</h2>
        <p>Need more? Add storage or buy extra Assistant tokens on the Billing page.</p>
        <a class="button" href="/billing#storage-packages">Add storage or tokens</a>
    </section>
<?php else: ?>
    <section class="admin-summary-grid billing-plans">
        <?php foreach ($plans as $plan): ?>
            <?php require dirname(__DIR__) . '/billing/plan-card.php'; ?>
        <?php endforeach; ?>
    </section>
    <p class="field-hint">Just need a bit more? <a href="/billing#storage-packages">Add storage or buy Assistant tokens</a> without changing plans.</p>
<?php endif; ?>
