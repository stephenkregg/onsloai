<?php
/**
 * The ONSLO AI logo. $brandSize: 'sm' (sidebar), 'md' (public pages), 'lg' (home page header).
 * The wordmark has a light and a dark version; CSS shows the one for the current theme.
 */
$brandSize = $brandSize ?? 'md';
$brandRoot = dirname(__DIR__, 3) . '/public/assets/images/';
$brandV = static fn (string $file): int => (int) @filemtime($brandRoot . $file);
?>
<span class="onslo-brand onslo-brand--<?= e($brandSize) ?>">
    <img class="onslo-wordmark onslo-wordmark--light" src="/assets/images/logo.png?v=<?= $brandV('logo.png') ?>" alt="ONSLO AI">
    <img class="onslo-wordmark onslo-wordmark--dark" src="/assets/images/logo-dark.png?v=<?= $brandV('logo-dark.png') ?>" alt="">
</span>
