<?php

declare(strict_types=1);

// Tests for the ONSLO design system: theme preference, dashboard statistics and UI components.
// Run with: php tests/design-system.php   (or composer test:design)

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Database\Migrator;
use App\Services\DashboardStatsService;
use App\Services\RegistrationService;
use App\Services\StorageProvisioner;
use App\Services\ThemeService;
use App\Services\UserIdGenerator;
use App\View\Ui;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "ok - {$message}\n";
}

function app_db(): PDO
{
    global $pdo;

    return $pdo;
}

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');
(new Migrator($pdo))->migrate(dirname(__DIR__) . '/database/migrations');

$storageRoot = sys_get_temp_dir() . '/onslo-ds-test-' . bin2hex(random_bytes(4));
putenv('GARWIN_STORAGE_PATH=' . $storageRoot);
putenv('APP_STORAGE_DRIVER');
$registration = new RegistrationService($pdo, new UserIdGenerator($pdo), new StorageProvisioner(dirname(__DIR__)));
$member = $registration->register('member@example.test', 'Sample-Passw0rd-2026!', 'Sam', 'Rivera', true);
$other = $registration->register('other@example.test', 'Sample-Passw0rd-2026!', 'Alex', 'Kim', true);
$memberId = (int) $member['id'];

/* Theme preference */
$themes = new ThemeService($pdo);
check($themes->forUser($memberId) === 'dark', 'New members default to the dark theme');
$pdo->prepare("UPDATE user_preferences SET preferences_json = '{\"time_format\":\"24\"}' WHERE user_id = ?")->execute([$memberId]);
App\Services\PreferenceService::flush();
$themes->save($memberId, 'light');
check($themes->forUser($memberId) === 'light', 'A saved light theme is remembered');
$prefs = json_decode((string) $pdo->query('SELECT preferences_json FROM user_preferences WHERE user_id = ' . $memberId)->fetchColumn(), true);
check(is_array($prefs) && $prefs['theme'] === 'light' && $prefs['time_format'] === '24', 'Saving the theme keeps the other preferences');
$themes->save($memberId, 'dark');
check($themes->forUser($memberId) === 'dark', 'Switching back to dark is remembered');
$pdo->prepare('DELETE FROM user_preferences WHERE user_id = ?')->execute([(int) $other['id']]);
App\Services\PreferenceService::flush();
$themes->save((int) $other['id'], 'light');
check($themes->forUser((int) $other['id']) === 'light', 'A theme can be saved when the member has no preferences row yet');
$threw = false;
try {
    $themes->save($memberId, 'purple');
} catch (InvalidArgumentException) {
    $threw = true;
}
check($threw && $themes->forUser($memberId) === 'dark', 'Unknown themes are rejected');
$pdo->prepare("UPDATE user_preferences SET preferences_json = '{\"theme\":\"neon\"}' WHERE user_id = ?")->execute([$memberId]);
App\Services\PreferenceService::flush();
check($themes->forUser($memberId) === 'dark', 'A corrupt stored theme falls back to dark');

/* Dashboard statistics on a brand-new account: nothing is invented */
$now = strtotime('2026-12-17 12:00:00 UTC');
$stats = new DashboardStatsService($pdo, $now);
$user = ['id' => $memberId, 'is_admin' => false];
check($stats->recentActivity($memberId) === [], 'A new account has no recent activity');
check($stats->upcomingEvents($memberId)['count'] === 0, 'A new account has no upcoming events');
check($stats->projects($memberId) === ['active' => 0, 'total' => 0], 'A new account has no projects');
$emptyAnalytics = $stats->analytics($memberId, 14);
check($emptyAnalytics['total'] === 0 && count($emptyAnalytics['labels']) === 14, 'Empty analytics have 14 zero days');
check($stats->members($user)['value'] === 1 && $stats->members($user)['scope'] === 'solo', 'A member without a team counts only themselves');
$storage = $stats->storage($memberId);
check($storage['quota'] > 0 && $storage['percent'] >= 0 && $storage['percent'] <= 100, 'Storage comes from the storage account');
check($stats->apps($memberId)['installed'] > 0 && $stats->apps($memberId)['recent'] === [], 'Apps count active apps; none used yet');

/* Dashboard statistics with real records */
$at = static fn (float $days): string => gmdate('Y-m-d H:i:s', (int) ($now - $days * 86400));
$pdo->prepare('INSERT INTO workspace_pages (user_id, page_type, title, content, position, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
    ->execute([$memberId, 'doc', 'Plan', '', 0, $at(10), $at(1)]);
$pdo->prepare('INSERT INTO workspace_pages (user_id, page_type, title, content, position, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
    ->execute([$memberId, 'sheet', 'Old budget', '', 1, $at(90), $at(60)]);
$pdo->prepare('INSERT INTO calendar_events (user_id, title, description, starts_at, ends_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
    ->execute([$memberId, 'Review', '', $at(-2), $at(-2.1), $at(3), $at(3)]);
$pdo->prepare('INSERT INTO calendar_events (user_id, title, description, starts_at, ends_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
    ->execute([$memberId, 'Past meeting', '', $at(5), $at(4.9), $at(6), $at(6)]);
$pdo->prepare('INSERT INTO calendar_events (user_id, title, description, starts_at, ends_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
    ->execute([(int) $other['id'], 'Someone else\'s event', '', $at(-1), $at(-1.1), $at(1), $at(1)]);
$pdo->prepare('INSERT INTO messages (sender_user_id, recipient_user_id, subject, body, created_at) VALUES (?,?,?,?,?)')
    ->execute([$memberId, (int) $other['id'], 'Hello', 'Hi', $at(0.5)]);
$pdo->prepare('INSERT INTO ai_conversations (user_id, title, created_at, updated_at) VALUES (?,?,?,?)')
    ->execute([$memberId, 'Ideas', $at(20), $at(20)]);

$projects = $stats->projects($memberId);
check($projects === ['active' => 1, 'total' => 2], 'Active projects are those edited in the last 30 days');
$events = $stats->upcomingEvents($memberId);
check($events['count'] === 1 && $events['items'][0]['title'] === 'Review', 'Upcoming events exclude past events and other people\'s calendars');
$activity = $stats->recentActivity($memberId);
check(count($activity) === 6 && $activity[0]['text'] === 'Sent “Hello”', 'Recent activity merges sources, newest first');
check(!in_array('Scheduled Someone else\'s event', array_column($activity, 'text'), true), 'Recent activity only shows the member\'s own records');
$analytics = $stats->analytics($memberId, 7);
check($analytics['days'] === 7 && $analytics['total'] === 4, 'Analytics count actions inside the range');
check(array_sum($analytics['series']['messages']) === 1 && array_sum($analytics['series']['events']) === 2 && array_sum($analytics['series']['projects']) === 1, 'Analytics split actions by type');
check($analytics['previous'] === 0 && $stats->analytics($memberId, 14)['previous'] === 1, 'Analytics count the previous period for comparison');
check($stats->analytics($memberId, 999)['days'] === 14, 'An unknown range falls back to 14 days');
$recentApps = array_column($stats->apps($memberId)['recent'], 'key');
check($recentApps[0] === 'messenger' && in_array('wordbase', $recentApps, true), 'Recently used apps are ordered by last activity');

/* UI components */
$button = Ui::button('Save <draft>', ['variant' => 'primary', 'icon' => 'plus']);
check(str_contains($button, 'ui-btn--primary') && str_contains($button, 'Save &lt;draft&gt;'), 'Buttons escape labels');
check(str_contains(Ui::button('Settings', ['iconOnly' => true, 'icon' => 'settings']), 'aria-label="Settings"'), 'Icon-only buttons have an accessible name');
check(str_starts_with(Ui::button('Go', ['href' => '/dashboard']), '<a '), 'Buttons with href render as links');
check(str_contains(Ui::metric('Users', null), '—'), 'Metrics without data show a dash, not a number');
check(str_contains(Ui::progress(150, 100), 'value="100"'), 'Progress is clamped to its maximum');
$ring = Ui::ring(0, '0%');
check(!str_contains($ring, 'ui-ring__value'), 'An empty ring draws no arc');
check(!str_contains(Ui::card(['title' => 'X'], 'y') . Ui::chart(['type' => 'bar', 'labels' => ['a'], 'datasets' => [['label' => 'L', 'data' => [1]]]], ['label' => 'Chart']), 'style='), 'Components never write inline styles (CSP)');
check(str_contains(Ui::chart(['type' => 'bar', 'labels' => ['a'], 'datasets' => [['label' => 'L', 'data' => [2, 3]]]], ['label' => 'Chart']), 'L: 5 total'), 'Charts describe their data for screen readers');
$tabs = Ui::tabs('t', ['a' => ['A', 'one'], 'b' => ['B', 'two']]);
check(substr_count($tabs, 'role="tab"') === 2 && substr_count($tabs, ' hidden') === 1, 'Tabs show one panel at a time');
$field = Ui::field('email', 'Email', ['error' => 'Bad']);
check(str_contains($field, 'aria-invalid="true"') && str_contains($field, 'aria-describedby="field-email-error"'), 'Fields link their error message');
check(Ui::ago('2026-12-17 11:58:00', $now) === '2 min ago' && Ui::ago('2026-12-16 10:00:00', $now) === 'Yesterday', 'Relative times read naturally');
check(Ui::bytes(1610612736) === '1.5 GB' && Ui::bytes(0) === '0 B', 'Byte sizes are formatted');
$icons = require dirname(__DIR__) . '/resources/views/partials/icons.php';
foreach (['dashboard', 'sun', 'moon', 'users', 'database', 'folder-kanban', 'calendar-clock', 'line-chart', 'activity', 'apps'] as $name) {
    if (!isset($icons[$name])) {
        check(false, "Icon {$name} exists");
    }
}
check(true, 'Every dashboard icon exists in the Lucide map');

/* Settings → Update on builder.onsloai.com: copy code to the live folder, back up, roll back */
use App\Services\SitePublishService;

$sandbox = sys_get_temp_dir() . '/onslo-publish-' . bin2hex(random_bytes(4));
$builderDir = $sandbox . '/builder';
$liveDir = $sandbox . '/public_html';
$put = static function (string $file, string $content): void {
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, $content);
};
$put($builderDir . '/index.php', 'new index');
$put($builderDir . '/app/Feature.php', 'new feature');
$put($builderDir . '/public/assets/app.css', 'new css');
$put($builderDir . '/.env', 'BUILDER_SECRET=1');
$put($builderDir . '/var/garwin.sqlite', 'builder database');
$put($builderDir . '/public/uploads/a.png', 'builder upload');
$put($builderDir . '/public/.well-known/acme', 'builder ssl');
$put($builderDir . '/tests/run.php', 'tests');
$put($liveDir . '/index.php', 'old index');
$put($liveDir . '/public/assets/app.css', 'new css');
$put($liveDir . '/.env', 'LIVE_SECRET=1');
$put($liveDir . '/var/garwin.sqlite', 'live database');
$put($liveDir . '/public/uploads/b.png', 'live upload');
$put($liveDir . '/public/.well-known/acme', 'live ssl');

putenv('LIVE_SITE_PATH');
unset($_ENV['LIVE_SITE_PATH'], $_SERVER['LIVE_SITE_PATH']);
check(!SitePublishService::fromEnv($builderDir)->configuration()['enabled'], 'Update stays off until LIVE_SITE_PATH is set');
check(!(new SitePublishService($liveDir, $liveDir))->configuration()['enabled'], 'Update refuses to publish a site onto itself');
check(!(new SitePublishService($builderDir, $sandbox . '/missing'))->configuration()['enabled'], 'Update refuses a live folder that does not exist');

$publisher = new SitePublishService($builderDir, $liveDir);
$status = $publisher->status();
check($status['enabled'] && $status['changed'] === 1 && $status['added'] === 1, 'Status counts changed and new code files only');
check($status['files'] === ['app/Feature.php', 'index.php'], 'Secrets, databases, uploads, SSL files and tests are never listed');

$result = $publisher->publish('Sam Rivera');
check($result['copied'] === 2 && $result['backup'] !== null, 'Update copies the changed files');
check(file_get_contents($liveDir . '/index.php') === 'new index' && file_get_contents($liveDir . '/app/Feature.php') === 'new feature', 'The live site gets the builder code');
check(file_get_contents($liveDir . '/.env') === 'LIVE_SECRET=1', 'The live .env is untouched');
check(file_get_contents($liveDir . '/var/garwin.sqlite') === 'live database', 'The live database is untouched');
check(file_get_contents($liveDir . '/public/uploads/b.png') === 'live upload' && !is_file($liveDir . '/public/uploads/a.png'), 'Live uploads are untouched and builder uploads are not copied');
check(file_get_contents($liveDir . '/public/.well-known/acme') === 'live ssl' && !is_dir($liveDir . '/tests'), 'SSL files stay; tests are not copied');
check(str_contains((string) file_get_contents($liveDir . '/deploy-info.json'), 'Sam Rivera'), 'The live site records who updated it and when');
check($publisher->status()['changed'] + $publisher->status()['added'] === 0, 'After Update the two sites match');
check($publisher->publish('Sam')['copied'] === 0, 'Pressing Update again copies nothing');
check(count($publisher->backups()) === 1, 'One saved version is kept for rollback');

$rollback = $publisher->rollBack();
check($rollback['restored'] === 1 && $rollback['removed'] === 1, 'Roll back restores replaced files and removes added ones');
check(file_get_contents($liveDir . '/index.php') === 'old index' && !is_file($liveDir . '/app/Feature.php'), 'After Roll back the live site is as before');
check(file_get_contents($liveDir . '/.env') === 'LIVE_SECRET=1' && file_get_contents($liveDir . '/var/garwin.sqlite') === 'live database', 'Roll back leaves settings and data alone too');
check($publisher->backups() === [], 'A used saved version is removed');
$threw = false;
try {
    $publisher->rollBack();
} catch (RuntimeException) {
    $threw = true;
}
check($threw, 'Roll back with nothing saved explains itself');

$publisher->publish('Sam');
file_put_contents($liveDir . '/app/Feature.php', 'hotfix made on live');
$publisher->rollBack();
check(file_get_contents($liveDir . '/app/Feature.php') === 'hotfix made on live', 'Roll back keeps a new file someone changed on live since');

for ($i = 0; $i < 7; $i++) {
    file_put_contents($builderDir . '/index.php', 'version ' . $i);
    $publisher->publish('Sam');
    usleep(1100000);
}
check(count($publisher->backups()) === 5, 'Only the 5 newest saved versions are kept');
exec('rm -rf ' . escapeshellarg($sandbox));

/* Update also brings the live database up to date (migrations run before any file is copied) */
$sandbox = sys_get_temp_dir() . '/onslo-migrate-' . bin2hex(random_bytes(4));
$builderDir = $sandbox . '/builder';
$liveDir = $sandbox . '/public_html';
$put($builderDir . '/index.php', 'new index');
$put($builderDir . '/database/migrations/001_first.php', '<?php return static function (PDO $pdo): void { $pdo->exec("CREATE TABLE things (id INTEGER PRIMARY KEY)"); };');
$put($builderDir . '/database/migrations/002_second.php', '<?php return static function (PDO $pdo): void { $pdo->exec("ALTER TABLE things ADD COLUMN name TEXT NULL"); };');
$put($liveDir . '/index.php', 'old index');
$put($liveDir . '/.env', "APP_URL=https://www.example.test\nDB_CONNECTION=sqlite\nDB_DATABASE=var/live.sqlite\n");
mkdir($liveDir . '/var', 0777, true);
$liveDb = new PDO('sqlite:' . $liveDir . '/var/live.sqlite');
$liveDb->exec('CREATE TABLE members (id INTEGER PRIMARY KEY, name TEXT)');
$liveDb->exec("INSERT INTO members (name) VALUES ('Existing member')");
$liveDb = null;

$publisher = new SitePublishService($builderDir, $liveDir);
$status = $publisher->status();
check($status['migrations'] === ['001_first.php', '002_second.php'] && $status['database_error'] === null, 'Status lists the live site\'s pending database updates');
$result = $publisher->publish('Sam');
check($result['migrated'] === ['001_first.php', '002_second.php'] && $result['copied'] >= 1, 'Update runs the live database updates, then copies the code');
$liveDb = new PDO('sqlite:' . $liveDir . '/var/live.sqlite');
$columns = array_column($liveDb->query('PRAGMA table_info(things)')->fetchAll(PDO::FETCH_ASSOC), 'name');
check($columns === ['id', 'name'], 'The live database now has the new tables and columns');
check($liveDb->query('SELECT name FROM members')->fetchColumn() === 'Existing member', 'Existing live data is kept');
$liveDb = null;
$backupDir = $builderDir . '/var/publish-backups/' . $result['backup'];
check(is_file($backupDir . '/database/live.sqlite'), 'A copy of the SQLite database is saved before updating it');
check($publisher->status()['migrations'] === [] && $publisher->publish('Sam')['migrated'] === [], 'Database updates run only once');

$put($builderDir . '/index.php', 'newer index');
$put($builderDir . '/database/migrations/003_broken.php', '<?php return static function (PDO $pdo): void { $pdo->exec("CREATE TABLE half_done (id INTEGER)"); $pdo->exec("THIS IS NOT SQL"); };');
$message = '';
try {
    $publisher->publish('Sam');
} catch (RuntimeException $exception) {
    $message = $exception->getMessage();
}
check(str_contains($message, 'no files were copied') && file_get_contents($liveDir . '/index.php') === 'new index', 'A failing database update stops Update before any file is copied');
$liveDb = new PDO('sqlite:' . $liveDir . '/var/live.sqlite');
check($liveDb->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'half_done'")->fetchColumn() === 0, 'The failed database update is undone');
$liveDb = null;
unlink($builderDir . '/database/migrations/003_broken.php');

$rollback = $publisher->rollBack();
check(file_get_contents($liveDir . '/index.php') === 'old index' && is_file($builderDir . '/var/publish-backups/' . $result['backup'] . '/database/live.sqlite'), 'Roll back restores the code and keeps the database copy');

unlink($liveDir . '/.env');
$message = '';
try {
    $publisher->publish('Sam');
} catch (RuntimeException $exception) {
    $message = $exception->getMessage();
}
check(str_contains($message, 'no .env') && file_get_contents($liveDir . '/index.php') === 'old index', 'Without the live .env, Update explains and copies nothing');
exec('rm -rf ' . escapeshellarg($sandbox));

echo "All design system tests passed.\n";
