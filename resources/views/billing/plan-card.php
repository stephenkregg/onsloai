<?php
/** One plan on the Billing and Upgrade pages. Expects $plan, $currentPlan, $membership, $hasActiveSubscription, $csrfToken. */
$money = static fn (int $cents): string => '$' . number_format($cents / 100, 2);
?>
<?php $isCurrent = $membership['plan_key'] === $plan['plan_key']; $isPaidPlan = App\Services\MembershipPlanService::isPaid($plan); ?>
<article class="admin-summary-card billing-plan-card<?= !empty($plan['best_value']) ? ' is-best-value' : '' ?>">
    <?php if (!empty($plan['best_value'])): ?><span class="best-value-badge"><?= icon_svg('check') ?> Best Value</span><?php endif; ?>
    <span class="detail-label"><?= e($plan['display_name']) ?></span>
    <strong><?= $isPaidPlan ? e($money($plan['price_cents'])) . ' / month' : 'Free' ?></strong>
    <?php if ($isPaidPlan && $plan['yearly_price_cents'] !== null): ?>
        <span>or <?= e($money($plan['yearly_price_cents'])) ?> / year</span>
    <?php endif; ?>
    <?php if ($plan['description'] !== ''): ?><p><?= e($plan['description']) ?></p><?php endif; ?>
    <ul class="plan-features">
        <li><?= e(number_format($plan['ai_budget_tokens'])) ?> Assistant tokens / month</li>
        <li><?= e(number_format($plan['storage_quota_bytes'] / 1073741824, 0)) ?> GB storage</li>
        <li><?= e((string) $plan['team_seats']) ?> team member seat<?= $plan['team_seats'] === 1 ? '' : 's' ?></li>
        <li><?= $plan['free_app_downloads'] ? 'Free app downloads' : 'No free app downloads' ?></li>
        <li><?= $plan['paid_app_downloads'] ? 'Paid app downloads' : 'No paid app downloads' ?></li>
        <li><?= e(App\Services\MembershipPlanService::SUPPORT_LEVELS[$plan['support_level']] ?? 'Limited Customer Support') ?></li>
        <li><?= $plan['team_messaging'] ? 'Messaging available between Host &amp; Team Members' : 'No Host &amp; Team messaging' ?></li>
    </ul>
    <?php if ($isCurrent): ?>
        <span class="provider-badge verified">Current plan</span>
    <?php elseif ($hasActiveSubscription && $isPaidPlan && $plan['price_cents'] > ($currentPlan['price_cents'] ?? PHP_INT_MAX)): ?>
        <form method="post" action="/billing/change-plan" data-confirm-submit="Upgrade to <?= e($plan['display_name']) ?>? Stripe charges the prorated difference today.">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="plan_key" value="<?= e($plan['plan_key']) ?>">
            <button class="button" type="submit">Upgrade now</button>
        </form>
    <?php elseif ($hasActiveSubscription): ?>
        <span class="field-hint">To move to a smaller plan, cancel your current plan under Manage subscription.</span>
    <?php elseif ($isPaidPlan): ?>
        <div class="settings-actions">
            <form method="post" action="/billing/checkout">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="plan_key" value="<?= e($plan['plan_key']) ?>">
                <input type="hidden" name="period" value="month">
                <button class="button" type="submit">Upgrade monthly</button>
            </form>
            <?php if ($plan['yearly_price_cents'] !== null): ?>
                <form method="post" action="/billing/checkout">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="plan_key" value="<?= e($plan['plan_key']) ?>">
                    <input type="hidden" name="period" value="year">
                    <button class="button button-secondary" type="submit">Upgrade yearly</button>
                </form>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <form method="post" action="/billing/free-plan">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="plan_key" value="<?= e($plan['plan_key']) ?>">
            <button class="button button-secondary" type="submit">Switch to <?= e($plan['display_name']) ?></button>
        </form>
    <?php endif; ?>
</article>
