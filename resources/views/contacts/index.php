<?php
/**
 * @var list<array<string, mixed>> $contacts
 * @var bool $ready
 */
$initials = static function (string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];

    return mb_strtoupper(mb_substr($parts[0] ?? '?', 0, 1) . (count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : ''));
};
$fields = [
    'name' => ['Name', 'text', 'Full name', true],
    'email' => ['Email', 'email', 'name@example.com', false],
    'phone' => ['Phone', 'tel', '+1 555 123 4567', false],
    'company' => ['Company', 'text', '', false],
    'title' => ['Job title', 'text', '', false],
    'address' => ['Address', 'text', '', false],
];
$form = static function (?array $contact) use ($fields, $csrfToken): void { ?>
    <form class="contact-form" method="post" action="/contacts/save">
        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
        <?php if ($contact !== null): ?><input type="hidden" name="contact_id" value="<?= (int) $contact['id'] ?>"><?php endif; ?>
        <?php foreach ($fields as $field => [$label, $type, $placeholder, $required]): ?>
            <label class="field"><span><?= e($label) ?></span>
                <input type="<?= e($type) ?>" name="<?= e($field) ?>" value="<?= e((string) ($contact[$field] ?? '')) ?>" maxlength="200" placeholder="<?= e($placeholder) ?>"<?= $required ? ' required' : '' ?><?= $field === 'name' && $contact === null ? ' autofocus' : '' ?>>
            </label>
        <?php endforeach; ?>
        <label class="field contact-notes"><span>Notes</span><textarea name="notes" rows="2" maxlength="2000"><?= e((string) ($contact['notes'] ?? '')) ?></textarea></label>
        <div class="contact-form-actions"><button class="button" type="submit"><?= $contact === null ? 'Add contact' : 'Save' ?></button></div>
    </form>
<?php };
?>
<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type'] ?? 'error') ?>" role="status"><?= e($flashMessage['message'] ?? '') ?></div>
<?php endif; ?>

<section class="contacts-page">
    <header class="contacts-head">
        <div>
            <h1>Contacts</h1>
            <p><?= e(number_format(count($contacts))) ?> <?= $favorites ? 'favorites' : (count($contacts) === 1 ? 'contact' : 'contacts') ?>. Only you can see your contacts. The Assistant can use them to find people.</p>
        </div>
        <div class="contacts-tools">
            <form class="contacts-search" method="get" action="/contacts" role="search">
                <?= icon_svg('search', 'nav-icon') ?>
                <?php if ($favorites): ?><input type="hidden" name="view" value="favorites"><?php endif; ?>
                <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search contacts" aria-label="Search contacts">
            </form>
            <nav class="contacts-filter" aria-label="Show">
                <a href="/contacts" class="<?= !$favorites ? 'active' : '' ?>">All</a>
                <a href="/contacts?view=favorites" class="<?= $favorites ? 'active' : '' ?>">★ Favorites</a>
            </nav>
        </div>
    </header>

    <?php if (!$ready): ?>
        <p class="admin-alert error">Contacts are being set up. An admin needs to press Fix in Admin → System Overview.</p>
    <?php else: ?>
        <details class="contacts-new" id="new-contact"<?= $contacts === [] && $search === '' && !$favorites ? ' open' : '' ?>>
            <summary class="button"><span aria-hidden="true">+</span> New contact</summary>
            <?php $form(null); ?>
        </details>
        <div class="contacts-actions">
            <form method="post" action="/contacts/team">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="button button-secondary" type="submit">Add my team</button>
            </form>
            <form method="post" action="/contacts/import" enctype="multipart/form-data" class="contacts-import">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <label class="button button-secondary">Import .vcf<input type="file" name="vcard" accept=".vcf,text/vcard,text/x-vcard" hidden data-submit-on-change></label>
            </form>
            <a class="button button-secondary" href="/contacts/export">Export .vcf</a>
        </div>

        <?php if ($contacts === []): ?>
            <p class="contacts-empty"><?= $search !== '' ? 'No contacts match "' . e($search) . '".' : ($favorites ? 'Star a contact to see it here.' : 'No contacts yet. Add one, add your team, or import a .vcf file from your phone or email.') ?></p>
        <?php else: ?>
            <ul class="contacts-list">
                <?php foreach ($contacts as $contact): ?>
                    <li class="contact-card" id="contact-<?= (int) $contact['id'] ?>">
                        <div class="contact-main">
                            <span class="contact-avatar" aria-hidden="true"><?= e($initials((string) $contact['name'])) ?></span>
                            <div class="contact-info">
                                <strong><?= e((string) $contact['name']) ?><?= $contact['member_user_id'] !== null ? ' <span class="contact-badge">Team</span>' : '' ?></strong>
                                <?php if ($contact['title'] !== null || $contact['company'] !== null): ?>
                                    <span class="contact-sub"><?= e(implode(' · ', array_filter([(string) $contact['title'], (string) $contact['company']]))) ?></span>
                                <?php endif; ?>
                                <span class="contact-lines">
                                    <?php if ($contact['email'] !== null): ?><a href="mailto:<?= e((string) $contact['email']) ?>"><?= e((string) $contact['email']) ?></a><?php endif; ?>
                                    <?php if ($contact['phone'] !== null): ?><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', (string) $contact['phone']) ?? '') ?>"><?= e((string) $contact['phone']) ?></a><?php endif; ?>
                                </span>
                            </div>
                            <div class="contact-buttons">
                                <?php if ($contact['member_user_id'] !== null): ?>
                                    <a class="ai-chip-button" href="/messenger/compose?to=<?= rawurlencode((string) $contact['email']) ?>">Message</a>
                                <?php endif; ?>
                                <form method="post" action="/contacts/favorite">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="contact_id" value="<?= (int) $contact['id'] ?>">
                                    <input type="hidden" name="favorite" value="<?= (int) $contact['favorite'] === 1 ? '0' : '1' ?>">
                                    <?php if ($favorites): ?><input type="hidden" name="view" value="favorites"><?php endif; ?>
                                    <button class="contact-star<?= (int) $contact['favorite'] === 1 ? ' is-on' : '' ?>" type="submit" aria-label="<?= (int) $contact['favorite'] === 1 ? 'Remove from favorites' : 'Add to favorites' ?>" title="Favorite">★</button>
                                </form>
                            </div>
                        </div>
                        <?php if ($contact['notes'] !== null): ?><p class="contact-notes-text"><?= nl2br(e((string) $contact['notes']), false) ?></p><?php endif; ?>
                        <details class="contact-edit"<?= $editId === (int) $contact['id'] ? ' open' : '' ?>>
                            <summary>Edit</summary>
                            <?php $form($contact); ?>
                            <form method="post" action="/contacts/delete" data-confirm="Delete <?= e((string) $contact['name']) ?>?">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="contact_id" value="<?= (int) $contact['id'] ?>">
                                <button class="button button-secondary contact-delete" type="submit">Delete contact</button>
                            </form>
                        </details>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php endif; ?>
</section>
