<?php

declare(strict_types=1);

// Admin Terminal commands. Included from tests/run.php.
$terminal = new App\Services\AdminTerminalService($pdo, dirname(__DIR__));
$someone = $pdo->query('SELECT email FROM users ORDER BY id DESC LIMIT 1')->fetchColumn();
foreach (['users:verify-email', 'users:reset-2fa', 'users:sign-out', 'users:developer', 'site:offline', 'site:online', 'mail:test', 'storage:start-fresh', 'migrate'] as $big) {
    assertTrue($terminal->needsPin([$big]), $big . ' must need the Admin PIN.');
}
foreach (['help', 'status', 'db:tables', 'users:list', 'users:find', 'security:events', 'logs:errors', 'assistant:usage', 'storage:usage', 'migrate:status'] as $look) {
    assertTrue(!$terminal->needsPin([$look]), $look . ' only looks, so it needs no PIN.');
}
$tables = $terminal->run($terminal->parse('db:tables'));
assertTrue($tables['code'] === 0 && str_contains($tables['output'], 'users') && str_contains($tables['output'], 'Rows'), 'db:tables must list tables with row counts.');
$found = $terminal->run($terminal->parse('users:find ' . $someone));
assertTrue($found['code'] === 0 && str_contains($found['output'], (string) $someone) && str_contains($found['output'], 'Plan'), 'users:find must show a member.');
$listed = $terminal->run($terminal->parse('users:list'));
assertTrue(str_contains($listed['output'], 'User ID') && str_contains($listed['output'], (string) $someone), 'users:list must list members.');
$pdo->prepare('UPDATE users SET email_verified_at = NULL WHERE email = :email')->execute(['email' => $someone]);
$terminal->run($terminal->parse('users:verify-email ' . $someone));
assertTrue((new App\Services\AccountEmailService($pdo))->isVerified((int) $pdo->query("SELECT id FROM users WHERE email = " . $pdo->quote((string) $someone))->fetchColumn()), 'users:verify-email must confirm the email.');
$missing = false;
try {
    $terminal->run($terminal->parse('users:find nobody@nowhere.example'));
} catch (InvalidArgumentException) {
    $missing = true;
}
assertTrue($missing, 'Unknown members must be reported.');
$shell = false;
try {
    $terminal->parse('rm -rf /');
} catch (InvalidArgumentException) {
    $shell = true;
}
assertTrue($shell, 'The Terminal must never run server commands.');
$terminal->run($terminal->parse('site:offline'));
assertTrue((new App\Services\SiteStatusService($pdo, dirname(__DIR__)))->isOffline(), 'site:offline must close the site to visitors.');
$terminal->run($terminal->parse('site:online'));
assertTrue(!(new App\Services\SiteStatusService($pdo, dirname(__DIR__)))->isOffline(), 'site:online must open it again.');
