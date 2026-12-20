<?php
/**
 * Admin → Settings → Plans: one add-on pack section (Team Member Seat Packs or AI Credit Packs).
 * Expects $sectionKind, $sectionPacks, $editPack, $csrfToken.
 */
$isSeats = $sectionKind === App\Services\AddonPackService::SEATS;
$money = static fn (?int $cents): string => $cents === null ? '—' : '$' . number_format($cents / 100, 2);
$unit = $isSeats ? 'Number of Seats' : 'Assistant Tokens / month';
$editingPack = null;
foreach ($sectionPacks as $candidate) {
    if ((string) $candidate['id'] === $editPack) {
        $editingPack = $candidate;
    }
}
$creating = $editPack === 'new-' . $sectionKind;
?>
<section class="admin-panel plan-panel" id="<?= $isSeats ? 'seat-packs' : 'ai-credit-packs' ?>">
    <div class="plan-editor-head">
        <div>
            <p class="eyebrow"><?= $isSeats ? 'TEAM MEMBER SEAT PACKS' : 'AI CREDIT PACKS' ?></p>
            <h2><?= $isSeats ? 'Extra team seats' : 'Extra Assistant tokens' ?></h2>
        </div>
        <a class="button plan-create-button" href="/admin/settings?tab=plans&amp;pack=new-<?= e($sectionKind) ?>#<?= $isSeats ? 'seat-packs' : 'ai-credit-packs' ?>">Add <?= $isSeats ? 'Seat Pack' : 'AI Credit Pack' ?></a>
    </div>
    <p class="field-hint"><?= $isSeats
        ? 'Hosts add these to their plan when they run out of team seats. Billed monthly or yearly through Stripe.'
        : 'Members add these for more Assistant tokens every month. Running out of tokens offers these alongside a plan upgrade.' ?> Members who already bought a pack keep its seats/tokens and price if you edit or delete it.</p>

    <div class="plan-table-wrap">
    <table class="plan-table">
        <thead><tr><th><?= e($unit) ?></th><th>Monthly Price</th><th>Yearly Price</th><th>Available</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
            <?php foreach ($sectionPacks as $pack): ?>
                <tr class="<?= $editingPack !== null && $editingPack['id'] === $pack['id'] ? 'is-editing' : '' ?>">
                    <td><strong><?= e(number_format($pack['quantity'])) ?></strong></td>
                    <td><?= e($money($pack['price_cents'])) ?></td>
                    <td><?= e($money($pack['yearly_price_cents'])) ?></td>
                    <td>
                        <form method="post" action="/admin/addon-packs/availability" data-pin data-confirm="<?= $pack['enabled'] ? 'Hide this pack from members?' : 'Make this pack available to members?' ?>">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="pack_id" value="<?= e((string) $pack['id']) ?>">
                            <input type="hidden" name="enabled" value="<?= $pack['enabled'] ? '0' : '1' ?>">
                            <input type="checkbox" aria-label="<?= e(number_format($pack['quantity'])) ?> pack available" <?= $pack['enabled'] ? 'checked' : '' ?> data-submit-on-change data-revert-on-cancel>
                        </form>
                    </td>
                    <td class="plan-table-actions">
                        <a class="icon-button" href="/admin/settings?tab=plans&amp;pack=<?= e((string) $pack['id']) ?>#<?= $isSeats ? 'seat-packs' : 'ai-credit-packs' ?>" title="Edit" aria-label="Edit <?= e(number_format($pack['quantity'])) ?> pack"><?= icon_svg('pencil') ?></a>
                        <form method="post" action="/admin/addon-packs/delete" data-pin data-confirm="Delete the <?= e(number_format($pack['quantity'])) ?> pack? Members who already bought it keep it.">
                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="pack_id" value="<?= e((string) $pack['id']) ?>">
                            <button class="icon-button icon-button-danger" type="submit" title="Delete" aria-label="Delete <?= e(number_format($pack['quantity'])) ?> pack"><?= icon_svg('trash') ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($sectionPacks === []): ?>
                <tr><td colspan="5" class="field-hint">No packs yet.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>

    <?php if ($creating || $editingPack !== null): ?>
        <form method="post" action="/admin/addon-packs/save" class="plan-editor" data-pin data-plan-form data-confirm="Save this pack?">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="kind" value="<?= e($sectionKind) ?>">
            <?php if ($editingPack !== null): ?><input type="hidden" name="pack_id" value="<?= e((string) $editingPack['id']) ?>"><?php endif; ?>
            <h3><?= $editingPack === null ? 'New ' . ($isSeats ? 'Seat Pack' : 'AI Credit Pack') : 'Edit pack' ?></h3>
            <div class="plan-editor-grid">
                <label><span><?= e($unit) ?></span>
                    <input type="number" name="quantity" min="1" max="<?= $isSeats ? '10000' : '100000000' ?>" required value="<?= e((string) ($editingPack['quantity'] ?? '')) ?>">
                </label>
                <label><span>Monthly Price (USD)</span>
                    <input type="number" name="monthly_price" min="1" step="0.01" required data-plan-monthly data-yearly-discount="0.9" value="<?= e($editingPack !== null ? number_format($editingPack['price_cents'] / 100, 2, '.', '') : '') ?>">
                </label>
                <label><span>Yearly Price (USD) · fills in at 10% off</span>
                    <input type="number" name="yearly_price" min="1" step="0.01" data-plan-yearly value="<?= e($editingPack !== null && $editingPack['yearly_price_cents'] !== null ? number_format($editingPack['yearly_price_cents'] / 100, 2, '.', '') : '') ?>">
                </label>
                <label class="confirm-label plan-field-wide"><input type="checkbox" name="enabled" value="1" <?= ($editingPack['enabled'] ?? true) ? 'checked' : '' ?>> Available to members</label>
            </div>
            <div class="settings-actions">
                <button class="button" type="submit">Save pack</button>
                <a class="text-link" href="/admin/settings?tab=plans#<?= $isSeats ? 'seat-packs' : 'ai-credit-packs' ?>">Cancel</a>
            </div>
        </form>
    <?php endif; ?>
</section>
