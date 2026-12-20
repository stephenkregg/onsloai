<?php $isStorage = $area === 'storage'; ?>
<section class="usage-blocked">
    <div class="storage-alert-icon" aria-hidden="true">!</div>
    <h1><?= $isStorage ? 'Your storage is full' : 'You\'ve used all your Assistant tokens' ?></h1>
    <div class="storage-alert-meter" aria-hidden="true"><progress max="100" value="100"></progress><span>100%</span></div>
    <p><?= $isStorage
        ? 'Storage is paused until you upgrade or add more space. Your files are safe for now, but if the account stays full for 30 days it is flagged for deletion.'
        : 'You\'ve run out of Assistant tokens. Upgrade your Membership Plan or add an AI Credit Pack to keep using the Assistant. If the account stays at its limit for 30 days it is flagged for deletion.' ?></p>
    <div class="storage-alert-actions">
        <a class="button storage-alert-buy" href="/upgrade">Upgrade Plan</a>
        <a class="button button-secondary" href="<?= $isStorage ? '/billing#storage-packages' : '/upgrade#ai-credit-packs' ?>"><?= $isStorage ? 'Add storage' : 'Buy AI Credits' ?></a>
    </div>
</section>
