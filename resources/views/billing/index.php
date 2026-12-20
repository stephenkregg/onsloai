<section class="page-heading">
    <div>
        <p class="eyebrow">ACCOUNT</p>
        <h1>Billing &amp; membership</h1>
        <p class="page-subtitle">Review your plan, limits, and subscription status.</p>
    </div>
    <span class="plan-pill"><span class="status-dot"></span><?= e($currentPlan['display_name']) ?> plan</span>
</section>

<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<?php if ($checkoutState === 'success'): ?>
    <div class="admin-alert success" role="status">Checkout completed or is processing. Your plan updates after Stripe confirms the subscription.</div>
<?php elseif ($checkoutState === 'cancel'): ?>
    <div class="admin-alert" role="status">Checkout was canceled. Your membership has not changed.</div>
<?php elseif ($checkoutState === 'ai-success'): ?>
    <div class="admin-alert success" role="status">Payment completed or is processing. AI tokens are added after Stripe confirms the payment.</div>
<?php elseif ($checkoutState === 'ai-cancel'): ?>
    <div class="admin-alert" role="status">Token package checkout was canceled. No tokens were added.</div>
<?php elseif ($checkoutState === 'storage-success'): ?>
    <div class="admin-alert success" role="status">Storage checkout completed or is processing. Your quota updates after Stripe confirms the subscription.</div>
<?php elseif ($checkoutState === 'storage-cancel'): ?>
    <div class="admin-alert" role="status">Storage checkout was canceled. Your storage quota has not changed.</div>
<?php endif; ?>

<section class="admin-panel">
    <div>
        <p class="eyebrow">CURRENT MEMBERSHIP</p>
        <h2><?= e($currentPlan['display_name']) ?> plan</h2>
        <p>Status: <?= e(ucfirst(str_replace('_', ' ', $membership['status']))) ?>
            <?php if ($membership['current_period_end'] !== null): ?>
                · Current period ends <?= e(gmdate('M j, Y', strtotime($membership['current_period_end']))) ?>
            <?php endif; ?>
            <?php if ($membership['cancel_at_period_end']): ?>
                · Scheduled to cancel at period end
            <?php endif; ?>
        </p>
    </div>
    <?php if ($membership['stripe_customer_id'] !== null): ?>
        <form method="post" action="/billing/portal">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button class="button button-secondary" type="submit">Manage subscription</button>
        </form>
    <?php endif; ?>
</section>

<section class="admin-summary-grid billing-plans">
    <?php $money = static fn (int $cents): string => '$' . number_format($cents / 100, 2); ?>
    <?php foreach ($plans as $plan): ?>
        <?php $isCurrent = $membership['plan_key'] === $plan['plan_key']; $isPaidPlan = App\Services\MembershipPlanService::isPaid($plan); ?>
        <article class="admin-summary-card billing-plan-card">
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
                <li><?= $plan['team_messaging'] ? 'Messaging between Host &amp; Team Members' : 'No Host &amp; Team messaging' ?></li>
            </ul>
            <?php if ($isCurrent): ?>
                <span class="provider-badge verified">Current plan</span>
            <?php elseif ($hasActiveSubscription): ?>
                <span class="field-hint">To switch, cancel your current plan under Manage subscription.</span>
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
    <?php endforeach; ?>
</section>

<section class="admin-panel" id="storage-packages">
    <div>
        <p class="eyebrow">MONTHLY STORAGE ADD-ONS</p>
        <h2>More room for your files</h2>
        <p>Current total storage: <?= e(number_format($storageQuotaBytes / 1073741824, 0)) ?> GB. Add-on storage is billed monthly and shared across your drives.</p>
    </div>
    <?php if ($storageAddons !== []): ?>
        <div class="team-member-list">
            <?php foreach ($storageAddons as $storageAddon): ?>
                <div class="team-member-row">
                    <div class="team-member-details">
                        <strong><?= e(number_format((int) $storageAddon['storage_gigabytes'])) ?> GB storage add-on</strong>
                        <span>$<?= e(number_format((int) $storageAddon['amount_cents'] / 100, 2)) ?> / month · <?= e(ucfirst(str_replace('_', ' ', (string) $storageAddon['status']))) ?></span>
                    </div>
                    <?php if ($storageAddon['current_period_end'] !== null): ?>
                        <span>Renews/ends <?= e(gmdate('M j, Y', strtotime((string) $storageAddon['current_period_end']))) ?></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($canPurchaseStorage): ?>
        <div class="admin-summary-grid billing-plans">
            <?php foreach ($storagePackages as $storagePackage): ?>
                <article class="admin-summary-card billing-plan-card">
                    <span class="detail-label"><?= e($storagePackage['label']) ?> storage</span>
                    <strong>$<?= e(number_format($storagePackage['price_cents'] / 100, 2)) ?> / month</strong>
                    <form method="post" action="/billing/storage/checkout">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="package_key" value="<?= e($storagePackage['package_key']) ?>">
                        <button class="button" type="submit">Add storage</button>
                    </form>
                </article>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="field-hint">Upgrade to an active Host Member subscription to purchase additional storage.</p>
    <?php endif; ?>
    <p class="field-hint">Manage or cancel storage subscriptions in the Stripe billing portal.</p>
</section>

<section class="admin-panel" aria-label="AI token balance">
    <div>
        <p class="eyebrow">AI TOKENS</p>
        <h2><?= e(number_format($tokenStatus['available_tokens'])) ?> tokens available</h2>
        <p><?= e(number_format($tokenStatus['spent_tokens'])) ?> of <?= e(number_format($tokenStatus['budget_tokens'])) ?> monthly tokens used · <?= e(number_format($tokenStatus['purchased_tokens'])) ?> purchased tokens available</p>
        <p class="field-hint">AI allowance conversion: $1 = 1,000 tokens. Purchased tokens do not expire.</p>
    </div>
</section>

<section class="admin-panel" id="ai-token-packages">
    <div>
        <p class="eyebrow">ONE-TIME PURCHASE</p>
        <h2>Buy additional AI tokens</h2>
        <p>Choose a token package. Your payment is processed securely by Stripe.</p>
    </div>
    <div class="admin-summary-grid billing-plans">
        <?php foreach ($tokenPackages as $package): ?>
            <article class="admin-summary-card billing-plan-card">
                <span class="detail-label"><?= e($package['label']) ?></span>
                <strong>$<?= e(number_format($package['price_cents'] / 100, 2)) ?></strong>
                <form method="post" action="/billing/ai-tokens/checkout">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="package_key" value="<?= e($package['package_key']) ?>">
                    <button class="button" type="submit">Purchase tokens</button>
                </form>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<p class="field-hint">Payments are handled by Stripe. Card details are never stored by ONSLO AI. Membership access is updated only after a verified Stripe webhook.</p>
