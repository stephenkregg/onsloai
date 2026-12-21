<?php
/**
 * Public read-only page for one shared Assistant answer.
 * @var array<string, mixed> $message
 * @var array<string, mixed> $share
 */
use App\Services\AssistantFormatter;

$shareToken = (string) $share['token'];
$fileUrl = static fn (int $id): string => '/shared/file?t=' . rawurlencode($shareToken) . '&id=' . $id;
$publicView = true;
$title = 'Shared from ONSLO';
foreach (AssistantFormatter::parts((string) $message['content']) as $part) {
    if (isset($part['title'])) {
        $title = (string) $part['title'];
        break;
    }
}
$cssVersion = (int) @filemtime(dirname(__DIR__, 3) . '/public/assets/css/app.css');
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= e($title) ?> · ONSLO AI</title>
    <meta property="og:title" content="<?= e($title) ?>">
    <meta property="og:description" content="<?= e(mb_substr(AssistantFormatter::plainText((string) $message['content']), 0, 200)) ?>">
<?php require dirname(__DIR__) . '/partials/brand-head.php'; ?>
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= $cssVersion ?>">
</head>
<body class="ai-shared-page">
    <main class="ai-shared">
        <header class="ai-shared-head">
            <a class="ai-shared-brand" href="/" aria-label="ONSLO AI home"><?= brand_logo('onslo-logo-badge') ?></a>
            <span>Shared answer · <?= e(substr((string) $message['created_at'], 0, 10)) ?></span>
        </header>
        <article class="assistant-message from-assistant">
            <?php require __DIR__ . '/answer.php'; ?>
        </article>
        <p class="ai-shared-foot"><a href="/shared?t=<?= e(rawurlencode($shareToken)) ?>&amp;format=txt">Download as text</a> · Made with the ONSLO Assistant</p>
    </main>
    <script src="/assets/js/assistant.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/assets/js/assistant.js') ?>" defer></script>
</body>
</html>
