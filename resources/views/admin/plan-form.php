<?php
/**
 * One plan's form: used for "Create New Plan" and for editing each existing plan.
 * Expects $planForm (array|null, null = new plan), $csrfToken.
 */
$isNew = $planForm === null;
$p = $planForm ?? [
    'plan_key' => '', 'display_name' => '', 'description' => '', 'is_free' => false,
    'price_cents' => 0, 'yearly_price_cents' => null, 'ai_budget_tokens' => 6000,
    'storage_quota_bytes' => 30 * 1073741824, 'team_seats' => 10, 'free_app_downloads' => true,
    'paid_app_downloads' => true, 'support_level' => 'limited', 'team_messaging' => true, 'enabled' => false,
];
$isDefaultFree = $p['plan_key'] === 'free';
$fid = $isNew ? 'new-plan' : 'plan-' . $p['plan_key'];
$price = static fn (?int $cents): string => $cents === null || $cents === 0 ? '' : number_format($cents / 100, 2, '.', '');
$yesNo = static function (string $name, bool $value) use ($fid): string {
    return '<select name="' . $name . '" id="' . $fid . '-' . $name . '">'
        . '<option value="1"' . ($value ? ' selected' : '') . '>Yes</option>'
        . '<option value="0"' . (!$value ? ' selected' : '') . '>No</option></select>';
};
?>
<form method="post" action="<?= $isNew ? '/admin/membership-plans/create' : '/admin/membership-plans' ?>" class="plan-editor" data-pin data-plan-form
      data-confirm="<?= $isNew ? 'Create this plan?' : 'Save the ' . e($p['display_name']) . ' plan? Current members get the new storage and token limits.' ?>">
    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
    <?php if (!$isNew): ?><input type="hidden" name="plan_key" value="<?= e($p['plan_key']) ?>"><?php endif; ?>

    <div class="plan-editor-grid">
        <label class="plan-field-wide"><span>Plan Title</span>
            <input type="text" name="display_name" maxlength="60" required value="<?= e($p['display_name']) ?>" placeholder="e.g. Standard Member">
        </label>
        <label class="plan-field-wide"><span>Description</span>
            <textarea name="description" rows="2" maxlength="1000" placeholder="What this plan is for"><?= e($p['description']) ?></textarea>
        </label>

        <fieldset class="plan-field-wide plan-price">
            <legend>Price</legend>
            <label class="confirm-label"><input type="radio" name="is_free" value="1" data-plan-free <?= $p['is_free'] ? 'checked' : '' ?>> FREE</label>
            <label class="confirm-label"><input type="radio" name="is_free" value="0" data-plan-free <?= !$p['is_free'] ? 'checked' : '' ?> <?= $isDefaultFree ? 'disabled' : '' ?>> Paid</label>
            <label data-plan-paid><span>Monthly Price (USD)</span>
                <input type="number" name="monthly_price" min="1" max="999999.99" step="0.01" value="<?= e($price($p['price_cents'])) ?>" data-plan-monthly placeholder="49.99">
            </label>
            <label data-plan-paid><span>Yearly Price (USD)</span>
                <input type="number" name="yearly_price" min="1" max="9999999.99" step="0.01" value="<?= e($price($p['yearly_price_cents'])) ?>" data-plan-yearly placeholder="Fills in as 12 × monthly">
            </label>
        </fieldset>

        <label><span>Tokens available for Assistant usage (per month)</span>
            <input type="number" name="ai_tokens" min="0" max="100000000" step="1" required value="<?= e((string) $p['ai_budget_tokens']) ?>">
        </label>
        <label><span>GB of Storage drive available</span>
            <input type="number" name="storage_gb" min="1" max="100000" required value="<?= e((string) (int) round($p['storage_quota_bytes'] / 1073741824)) ?>">
        </label>
        <label><span>Team Member seats available</span>
            <input type="number" name="team_seats" min="0" max="10000" required value="<?= e((string) $p['team_seats']) ?>">
        </label>
        <label><span>Free App Downloads</span><?= $yesNo('free_app_downloads', (bool) $p['free_app_downloads']) ?></label>
        <label><span>Paid App Downloads</span><?= $yesNo('paid_app_downloads', (bool) $p['paid_app_downloads']) ?></label>

        <fieldset class="plan-field-wide">
            <legend>Support</legend>
            <?php foreach (App\Services\MembershipPlanService::SUPPORT_LEVELS as $level => $label): ?>
                <label class="confirm-label"><input type="radio" name="support_level" value="<?= e($level) ?>" <?= $p['support_level'] === $level ? 'checked' : '' ?>> <?= e($label) ?></label>
            <?php endforeach; ?>
        </fieldset>

        <label class="confirm-label plan-field-wide">
            <input type="checkbox" name="team_messaging" value="1" <?= $p['team_messaging'] ? 'checked' : '' ?>> Messaging available between Host &amp; Team Members
        </label>

        <label class="confirm-label plan-field-wide">
            <?php if ($isDefaultFree): ?>
                <input type="hidden" name="enabled" value="1"><input type="checkbox" checked disabled> Available to members (new members always join this plan)
            <?php else: ?>
                <input type="checkbox" name="enabled" value="1" <?= $p['enabled'] ? 'checked' : '' ?>> Available to members (shown on the Billing page and purchasable through Stripe)
            <?php endif; ?>
        </label>
    </div>
    <?php if ($isDefaultFree): ?><input type="hidden" name="is_free" value="1"><?php endif; ?>
    <button class="button" type="submit"><?= $isNew ? 'Create plan' : 'Save ' . e($p['display_name']) ?></button>
</form>
