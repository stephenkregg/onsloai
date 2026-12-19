<?php /** Integration setup cards for the providers listed in $cardKeys. */ ?>
<div class="provider-grid">
    <?php foreach ($cardKeys as $providerKey): ?>
        <?php $definition = $providerDefinitions[$providerKey]; ?>
        <?php $status = $providerStatuses[$providerKey]; ?>
        <article class="provider-card">
            <div class="provider-card-heading">
                <div><p class="eyebrow">API INTEGRATION</p><h3><?= e($definition['label']) ?></h3></div>
                <span class="provider-badge <?= $status['verified_at'] !== null ? 'verified' : '' ?>">
                    <?= $status['verified_at'] !== null ? 'Verified' : ($status['configured'] ? 'Test required' : 'Not configured') ?>
                </span>
            </div>
            <?php if ($providerKey === 'stripe'): ?>
                <p class="provider-saved">Configure Stripe webhooks to send <code>customer.subscription.created</code>, <code>customer.subscription.updated</code>, <code>customer.subscription.deleted</code>, <code>checkout.session.completed</code>, <code>checkout.session.async_payment_succeeded</code>, and <code>checkout.session.expired</code>, and <code>invoice.paid</code> (records every payment and renewal in Financial) to <code><?= e(rtrim((string) \App\Support\Env::get('APP_URL', ''), '/') . '/webhooks/stripe') ?></code>. These credentials enable membership and monthly storage-package billing.</p>
            <?php endif; ?>
            <?php if ($providerKey === 'cloudflare_r2'): ?>
                <p class="provider-saved">Enter the R2 account ID, bucket name, and S3 API token access-key pair. The live test verifies read access to the selected bucket; grant object read and write permissions for User Storage Drives. This check does not switch the storage backend or migrate existing files.</p>
            <?php endif; ?>
            <?php if ($providerKey === 'claude'): ?>
                <p class="provider-saved">The Assistant runs on Claude (model <code><?= e(\App\Services\ClaudeChatService::model()) ?></code>; set <code>CLAUDE_MODEL</code> in .env to change it). Enter an Anthropic API key from the Claude Console and select Save &amp; verify.</p>
            <?php endif; ?>
            <?php if ($providerKey === 'openai'): ?>
                <p class="provider-saved">Optional backup: the Assistant only uses OpenAI while no Claude key is saved.</p>
            <?php endif; ?>
            <?php if ($providerKey === 'twilio'): ?>
                <p class="provider-saved">Create a Twilio Messaging Service, add a sender, and use its Account SID, Auth Token, and Messaging Service SID for verified team phone invitations.</p>
            <?php endif; ?>
            <?php if (!empty($status['from_environment'])): ?>
                <p class="provider-saved">Using keys from the server's environment (.env). They override anything saved here. Select Save &amp; verify with the fields blank to test them.</p>
            <?php endif; ?>
            <?php if ($status['configured_fields'] !== []): ?>
                <p class="provider-saved">Stored fields: <?= e((string) count($status['configured_fields'])) ?> of <?= e((string) count($definition['fields'])) ?>. Secret values are hidden.</p>
            <?php endif; ?>
            <?php if ($status['last_test_message'] !== null): ?>
                <p class="provider-test-note <?= $status['verified_at'] !== null ? 'success' : 'error' ?>"><?= e($status['last_test_message']) ?></p>
            <?php endif; ?>
            <form method="post" action="/admin/integrations/save" class="provider-form">
                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="provider" value="<?= e($providerKey) ?>">
                <?php foreach ($definition['fields'] as $field => $metadata): ?>
                    <label for="<?= e($providerKey . '-' . $field) ?>"><?= e($metadata['label']) ?>
                        <input
                            id="<?= e($providerKey . '-' . $field) ?>"
                            name="<?= e($field) ?>"
                            type="<?= e($metadata['type']) ?>"
                            maxlength="4096"
                            autocomplete="<?= $metadata['type'] === 'password' ? 'new-password' : 'off' ?>"
                            placeholder="<?= isset($status['configured_fields']) && in_array($field, $status['configured_fields'], true) ? 'Leave blank to keep the stored value' : 'Enter ' . strtolower($metadata['label']) ?>"
                        >
                    </label>
                <?php endforeach; ?>
                <small class="field-hint">Blank fields keep existing credentials. Tests make a live, read-only request to <?= e($definition['label']) ?>.</small>
                <div class="provider-actions">
                    <button class="button button-secondary" type="submit" name="action" value="save">Save credentials</button>
                    <button class="button" type="submit" name="action" value="test">Save &amp; verify</button>
                </div>
            </form>
        </article>
    <?php endforeach; ?>
</div>
