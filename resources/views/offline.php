<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Back soon · ONSLO AI</title>
<?php require __DIR__ . '/partials/brand-head.php'; ?>
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/css/app.css') ?>">
</head>
<body class="offline-page">
    <main class="offline-card">
        <?= brand_logo('onslo-logo-badge offline-logo') ?>
        <h1>We'll be back soon</h1>
        <p>ONSLO AI is offline for a short while for updates. Your files and account are safe. Please check back shortly.</p>
        <a class="offline-admin-link" href="/login">Admin sign in</a>
    </main>
</body>
</html>
