<?php $appId = (int) $package['app_id']; ?>
<section class="appdoc">
    <p class="eyebrow"><?= e($packageAppName) ?></p>
    <h1><?= e($docTitle) ?></h1>
    <nav class="appdoc-tabs" aria-label="App documents">
        <a href="/appzone/document?app=<?= $appId ?>&amp;doc=readme"<?= $docTitle === 'Documentation' ? ' aria-current="page"' : '' ?>>Documentation</a>
        <a href="/appzone/document?app=<?= $appId ?>&amp;doc=terms"<?= $docTitle === 'Terms of Service' ? ' aria-current="page"' : '' ?>>Terms of Service</a>
        <a href="/appzone/document?app=<?= $appId ?>&amp;doc=privacy"<?= $docTitle === 'Privacy Policy' ? ' aria-current="page"' : '' ?>>Privacy Policy</a>
    </nav>
    <article class="developer-guide appdoc-body"><?= $bodyHtml ?></article>
    <p class="appdoc-footer">© <?= e((string) $package['copyright_text']) ?> · <?= e((string) $package['developer_name']) ?> ·
        <a href="<?= e((string) $package['developer_website']) ?>" target="_blank" rel="noopener noreferrer">Website</a> ·
        <a href="mailto:<?= e((string) $package['developer_email']) ?>"><?= e((string) $package['developer_email']) ?></a></p>
    <p class="appdoc-note">This document was written by the app's developer, not by ONSLO AI.</p>
</section>
