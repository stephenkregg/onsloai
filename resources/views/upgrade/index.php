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
<?php if ($checkoutState === 'addon-success'): ?>
    <div class="admin-alert success" role="status">Payment complete or processing. Your pack is added as soon as Stripe confirms it, usually within a minute.</div>
<?php endif; ?>

<?php if ($plans === []): ?>
    <section class="admin-panel plan-panel">
        <h2>You're on our biggest plan</h2>
        <p>Need more? Add team seats or Assistant tokens below, or extra storage on the Billing page.</p>
        <a class="button" href="/billing#storage-packages">Add storage</a>
    </section>
<?php else: ?>
    <section class="admin-summary-grid billing-plans">
        <?php foreach ($plans as $plan): ?>
            <?php require dirname(__DIR__) . '/billing/plan-card.php'; ?>
        <?php endforeach; ?>
    </section>
    <p class="field-hint">Just need a bit more? Add seats or Assistant tokens below, or <a href="/billing#storage-packages">add storage</a>, without changing plans.</p>
<?php endif; ?>

<?php
$packKind = App\Services\AddonPackService::SEATS;
$packs = $seatPacks;
$packSubscriptions = $seatSubscriptions;
$packAllowed = $isPaidHost;
$packBlockedMessage = 'Seat packs add seats to a paid Host plan. Choose a plan above first.';
require dirname(__DIR__) . '/billing/pack-cards.php';
$packKind = App\Services\AddonPackService::AI_CREDITS;
$packs = $aiCreditPacks;
$packSubscriptions = $aiCreditSubscriptions;
$packAllowed = true;
$packBlockedMessage = '';
require dirname(__DIR__) . '/billing/pack-cards.php';
?>
