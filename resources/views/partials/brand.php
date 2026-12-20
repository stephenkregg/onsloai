<?php
/**
 * The ONSLO AI logo with its character, "Onsi": the logo's own first O, with a face and an AI spark.
 * $brandSize: 'sm' (sidebar), 'md' (public pages), 'lg' (home page hero header).
 * The wordmark has a light and a dark version; CSS shows the one for the current theme.
 */
$brandSize = $brandSize ?? 'md';
$brandRoot = dirname(__DIR__, 3) . '/public/assets/images/';
$brandV = static fn (string $file): int => (int) @filemtime($brandRoot . $file);
static $onsiCount = 0;
$onsiId = 'onsi-' . (++$onsiCount);
?>
<span class="onslo-brand onslo-brand--<?= e($brandSize) ?>">
    <svg class="onsi" viewBox="0 0 64 64" aria-hidden="true" focusable="false">
        <defs>
            <linearGradient id="<?= $onsiId ?>-body" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" stop-color="#3d8bff"/>
                <stop offset="1" stop-color="#0b4fe0"/>
            </linearGradient>
        </defs>
        <g class="onsi-spark">
            <path class="onsi-antenna" d="M32 15.5V9"/>
            <path class="onsi-star" d="M32 1.6l1.5 3.9 3.9 1.5-3.9 1.5L32 12.4l-1.5-3.9-3.9-1.5 3.9-1.5z"/>
        </g>
        <g class="onsi-body">
            <rect x="5" y="15" width="54" height="45" rx="15" fill="url(#<?= $onsiId ?>-body)"/>
            <rect class="onsi-face" x="15" y="25" width="34" height="25" rx="7.5"/>
            <g class="onsi-eyes">
                <ellipse cx="26" cy="36" rx="3.3" ry="4.2"/>
                <ellipse cx="38" cy="36" rx="3.3" ry="4.2"/>
                <circle class="onsi-glint" cx="27.2" cy="34.4" r="1.1"/>
                <circle class="onsi-glint" cx="39.2" cy="34.4" r="1.1"/>
            </g>
            <path class="onsi-smile" d="M28.5 43.2q3.5 2.8 7 0"/>
        </g>
    </svg>
    <img class="onslo-wordmark onslo-wordmark--light" src="/assets/images/logo.png?v=<?= $brandV('logo.png') ?>" alt="ONSLO AI">
    <img class="onslo-wordmark onslo-wordmark--dark" src="/assets/images/logo-dark.png?v=<?= $brandV('logo-dark.png') ?>" alt="">
</span>
