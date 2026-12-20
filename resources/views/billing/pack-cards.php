<?php
/**
 * Seat Packs or AI Credit Packs a member can subscribe to.
 * Expects $packKind, $packs, $packSubscriptions, $packAllowed, $packBlockedMessage, $csrfToken; optional $packId (anchor).
 */
$money = static fn (int $cents): string => '$' . number_format($cents / 100, 2);
$isSeats = $packKind === App\Services\AddonPackService::SEATS;
?>
<section class="admin-panel plan-panel" id="<?= e($packId ?? ($isSeats ? 'seat-packs' : 'ai-credit-packs')) ?>">
    <p class="eyebrow"><?= $isSeats ? 'TEAM MEMBER SEAT PACKS' : 'AI CREDIT PACKS' ?></p>
    <h2><?= $isSeats ? 'Add more team seats' : 'Add more Assistant tokens' ?></h2>
    <p><?= $isSeats
        ? 'Add seats to your current plan without changing it. Billed monthly or yearly; cancel any time under Manage subscription.'
        : 'Get extra Assistant tokens every month on top of your plan. Billed monthly or yearly; cancel any time under Manage subscription.' ?></p>
    <?php if ($packSubscriptions !== []): ?>
        <div class="team-member-list">
            <?php foreach ($packSubscriptions as $owned): ?>
                <div class="team-member-row">
                    <div class="team-member-details">
                        <strong><?= e(App\Services\AddonPackService::label($packKind, (int) $owned['quantity'])) ?></strong>
                        <span><?= e($money((int) $owned['amount_cents'])) ?> / <?= $owned['billing_period'] === 'year' ? 'year' : 'month' ?> · <?= e(ucfirst(str_replace('_', ' ', (string) $owned['status']))) ?><?= $owned['current_period_end'] !== null ? ' · renews/ends ' . e(substr((string) $owned['current_period_end'], 0, 10)) : '' ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($packs === []): ?>
        <p class="field-hint">No packs are available right now.</p>
    <?php elseif (!$packAllowed): ?>
        <p class="field-hint"><?= e($packBlockedMessage) ?></p>
    <?php else: ?>
        <div class="admin-summary-grid billing-plans">
            <?php foreach ($packs as $pack): ?>
                <article class="admin-summary-card billing-plan-card">
                    <span class="detail-label"><?= e($isSeats ? number_format($pack['quantity']) . ' seats' : number_format($pack['quantity']) . ' tokens') ?></span>
                    <strong><?= e($money($pack['price_cents'])) ?> / month</strong>
                    <span>or <?= e($money($pack['yearly_price_cents'] ?? App\Services\AddonPackService::yearlyFor($pack['price_cents']))) ?> / year</span>
                    <div class="settings-actions">
                        <?php foreach (['month' => 'Monthly', 'year' => 'Yearly'] as $period => $periodLabel): ?>
                            <form method="post" action="/billing/packs/checkout">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="pack_id" value="<?= e((string) $pack['id']) ?>">
                                <input type="hidden" name="period" value="<?= $period ?>">
                                <button class="button<?= $period === 'year' ? ' button-secondary' : '' ?>" type="submit"><?= $periodLabel ?></button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
