<?php

declare(strict_types=1);

// Tests for the ONSLO platform shell: app registry, access gate, preferences, notifications,
// activity log, search, file references and breadcrumbs.
// Run with: php tests/platform.php   (or composer test:platform)

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Database\Migrator;
use App\Platform\AppGate;
use App\Platform\AppRegistry;
use App\Platform\ShellContext;
use App\Services\ActivityLogService;
use App\Services\DashboardStatsService;
use App\Services\FileReferenceService;
use App\Services\PreferenceService;
use App\Services\RegistrationService;
use App\Services\SearchService;
use App\Services\StorageDriveService;
use App\Services\StorageProvisioner;
use App\Services\TeamService;
use App\Services\UserIdGenerator;
use App\Services\UserNotificationService;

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
$root = dirname(__DIR__);
$storageRoot = sys_get_temp_dir() . '/onslo-platform-test-' . bin2hex(random_bytes(4));
putenv('GARWIN_STORAGE_PATH=' . $storageRoot);
putenv('APP_STORAGE_DRIVER=local');
$registration = new RegistrationService($pdo, new UserIdGenerator($pdo), new StorageProvisioner($root, $pdo));
$sam = $registration->register('sam@example.test', 'Sample-Passw0rd-2026!', 'Sam', 'Rivera', true);
$alex = $registration->register('alex@example.test', 'Sample-Passw0rd-2026!', 'Alex', 'Kim', true);
$admin = $registration->register('admin@example.test', 'Sample-Passw0rd-2026!', 'Ada', 'Admin', true);
$pdo->prepare("INSERT INTO admin_users (user_id, role_key, created_at) VALUES (?, 'super_admin', ?)")->execute([(int) $admin['id'], gmdate('Y-m-d H:i:s')]);
$samUser = ['id' => (int) $sam['id'], 'is_admin' => false];
$alexUser = ['id' => (int) $alex['id'], 'is_admin' => false];
$adminUser = ['id' => (int) $admin['id'], 'is_admin' => true];

/* App registry ----------------------------------------------------------------------- */
$registry = new AppRegistry($pdo);
$apps = $registry->all();
$required = ['id', 'key', 'name', 'description', 'icon', 'version', 'route', 'paths', 'status', 'install', 'permissions', 'nav', 'module', 'settings'];
$complete = true;
foreach ($apps as $id => $app) {
    $complete = $complete && $id === $app['id'] && array_diff($required, array_keys($app)) === [] && str_starts_with($id, 'onslo.');
}
check($complete, 'Every app has a permanent id, name, description, icon, version, route, status, install, permissions and navigation');
check(count(array_unique(array_column($apps, 'key'))) === count($apps), 'App keys are unique');
$navOrder = array_column($registry->sidebar($adminUser), 'name');
check($navOrder === ['Dashboard', 'Assistant', 'Messenger', 'Calendar', 'Apps', 'AppZone', 'Storage', 'Team', 'Help', 'Settings', 'Admin'], 'Admins see the sidebar in the agreed order (Developer only once installed)');
check(!in_array('Admin', array_column($registry->sidebar($samUser), 'name'), true), 'Members do not see Admin in the sidebar');
check($registry->forPath('/messenger/compose')['id'] === 'onslo.messenger' && $registry->forPath('/billing')['id'] === 'onslo.settings', 'URLs map to the app that owns them');
check($registry->forPath('/appzone/app')['id'] === 'onslo.appzone' && $registry->forPath('/apps/settings')['id'] === 'onslo.apps', 'The longest matching path wins');
check($registry->forPath('/messengerx') === null && $registry->forPath('/search') === null, 'Similar-looking or shared URLs belong to no app');
check($registry->byKey('calendar')['id'] === 'onslo.calendar' && $registry->get('onslo.calendar')['name'] === 'Calendar', 'Apps are found by permanent id or key, not by display name');

/* Access gate (server side) ------------------------------------------------------------ */
$gate = new AppGate($registry);
check($gate->check($samUser, '/admin')['allowed'] === false, 'A member cannot open Admin URLs, whatever the navigation shows');
check($gate->check($samUser, '/admin/publish')['allowed'] === false && $gate->check($samUser, '/design-system')['allowed'] === false, 'Every Admin URL is protected, including actions');
check($gate->check($adminUser, '/admin')['allowed'] === true, 'Admins can open Admin');
$developer = $gate->check($samUser, '/developer/apps/create');
check($developer['allowed'] === false && $developer['redirect'] === '/appzone', 'Developer is closed until installed, and points to AppZone');
check($gate->check(null, '/admin')['allowed'] === true, 'Signed-out visitors are left to the controller (which sends them to sign in)');
check($gate->check($samUser, '/dashboard')['allowed'] && $gate->check($samUser, '/search')['allowed'], 'Members can open member apps and shared pages');
$pdo->exec("INSERT INTO appzone_items (name, description, launch_url, is_published, created_at, updated_at) VALUES ('ONSLO Developer', 'Build apps', '/developer', 1, '2026-01-01', '2026-01-01')");
$pdo->prepare('INSERT INTO appzone_installs (app_id, user_id, installed_at) VALUES (?, ?, ?)')->execute([(int) $pdo->lastInsertId(), (int) $sam['id'], gmdate('Y-m-d H:i:s')]);
$registry = new AppRegistry($pdo);
$gate = new AppGate($registry);
check($gate->check($samUser, '/developer')['allowed'] && in_array('Developer', array_column($registry->sidebar($samUser), 'name'), true), 'After installing Developer it opens and appears in the sidebar');

/* Preferences -------------------------------------------------------------------------- */
$preferences = new PreferenceService($pdo);
$preferences->set((int) $sam['id'], ['shell.sidebar_collapsed' => true, 'theme' => 'light']);
$preferences->set((int) $sam['id'], ['notifications.calendar' => false]);
PreferenceService::flush();
check($preferences->get((int) $sam['id'], 'shell.sidebar_collapsed') === true && $preferences->get((int) $sam['id'], 'theme') === 'light', 'Preferences are saved per member and read back');
check($preferences->get((int) $sam['id'], 'notifications.calendar') === false && $preferences->get((int) $sam['id'], 'missing.key', 'default') === 'default', 'Writing one key keeps the others; missing keys use the default');
$preferences->set((int) $sam['id'], ['theme' => null]);
check($preferences->get((int) $sam['id'], 'theme') === null && $preferences->get((int) $alex['id'], 'shell.sidebar_collapsed') === null, 'Keys can be removed, and members never see each other\'s preferences');

/* Notifications ------------------------------------------------------------------------ */
$notifications = new UserNotificationService($pdo);
$first = $notifications->notify((int) $sam['id'], 'team', 'Alex joined your team', 'They accepted.', '/team', (int) $alex['id']);
check($first !== null && $notifications->unreadCount((int) $sam['id']) === 1, 'Apps send notifications and the unread count goes up');
check($notifications->notify((int) $sam['id'], 'calendar', 'Event soon', '', '/calendar') === null, 'A category the member turned off is not sent');
$notifications->notify((int) $sam['id'], 'billing', 'Payment received', '', '/billing');
check($notifications->unreadCount((int) $sam['id']) === 2, 'Required categories (billing, security...) are always sent');
$threw = false;
try {
    $notifications->notify((int) $sam['id'], 'nonsense', 'x');
} catch (InvalidArgumentException) {
    $threw = true;
}
check($threw, 'Unknown categories are refused');
$external = $notifications->notify((int) $sam['id'], 'messages', 'Phish', '', 'https://evil.example/');
check($notifications->page((int) $sam['id'])['items'][0]['link'] === null && $external !== null, 'Links outside ONSLO are dropped');
$page = $notifications->page((int) $sam['id'], 1, 2);
check(count($page['items']) === 2 && $page['has_more'] === true && $page['items'][0]['title'] === 'Phish', 'Notifications are paginated, newest first');
check(count($notifications->page((int) $sam['id'], 1, 20, 'team')['items']) === 1, 'Notifications filter by category');
$notifications->markRead((int) $alex['id'], (int) $first);
check($notifications->unreadCount((int) $sam['id']) === 3, 'Nobody can mark someone else\'s notification as read');
$notifications->markRead((int) $sam['id'], (int) $first);
check($notifications->unreadCount((int) $sam['id']) === 2, 'Mark as read');
check($notifications->markAllRead((int) $sam['id']) === 2 && $notifications->unreadCount((int) $sam['id']) === 0, 'Mark all as read');
$notifications->send((int) $sam['id'], (int) $admin['id'], 'admin_message', 'From support', 'Hello');
$legacy = $notifications->page((int) $sam['id'])['items'][0];
check($legacy['category'] === 'system' && count($notifications->popups((int) $sam['id'])) === 1, 'Older notices get a category and still pop up');
$notifications->notify((int) $sam['id'], 'team', 'Not a popup');
check(count($notifications->popups((int) $sam['id'])) === 1, 'Ordinary notifications stay under the bell, not as pop-ups');
$notifications->savePreferences((int) $sam['id'], ['messages' => false, 'security' => false]);
$prefs = $notifications->preferences((int) $sam['id']);
check($prefs['messages'] === false && $prefs['security'] === true && $prefs['team'] === false, 'Preferences save; required categories stay on');

/* Activity log ------------------------------------------------------------------------- */
$activity = new ActivityLogService($pdo);
$activity->record((int) $sam['id'], 'onslo.storage', 'storage.folder.created', 'Created folder Invoices', '/storage?folder=Invoices');
$activity->record((int) $sam['id'], 'onslo.storage', 'storage.bad', 'Bad link', 'https://evil.example');
$recent = $activity->recent((int) $sam['id']);
check(count($recent) === 2 && $recent[1]['subject'] === 'Created folder Invoices' && $recent[0]['link'] === null, 'Apps log activity; outside links are dropped');
check($activity->recent((int) $alex['id']) === [], 'Activity is private to each member');
$dashboard = (new DashboardStatsService($pdo))->recentActivity((int) $sam['id']);
check(in_array('Created folder Invoices', array_column($dashboard, 'text'), true) && in_array('Storage', array_column($dashboard, 'meta'), true), 'Logged activity shows on the dashboard with the app\'s current name');

/* Search ------------------------------------------------------------------------------- */
$now = gmdate('Y-m-d H:i:s');
$pdo->prepare('INSERT INTO workspace_pages (user_id, page_type, title, content, position, created_at, updated_at) VALUES (?, ?, ?, ?, 0, ?, ?)')->execute([(int) $sam['id'], 'doc', 'Quarterly plan', 'Budget 100% approved', $now, $now]);
$pdo->prepare('INSERT INTO workspace_pages (user_id, page_type, title, content, position, created_at, updated_at) VALUES (?, ?, ?, ?, 0, ?, ?)')->execute([(int) $alex['id'], 'doc', 'Alex secret plan', '', $now, $now]);
$pdo->prepare('INSERT INTO calendar_events (user_id, title, description, starts_at, ends_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([(int) $sam['id'], 'Plan review', '', '2026-12-20 10:00:00', '2026-12-20 11:00:00', $now, $now]);
$pdo->prepare('INSERT INTO calendar_events (user_id, title, description, starts_at, ends_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([(int) $alex['id'], 'Alex plan meeting', '', '2026-12-20 10:00:00', '2026-12-20 11:00:00', $now, $now]);
$pdo->prepare('INSERT INTO ai_conversations (user_id, title, created_at, updated_at) VALUES (?, ?, ?, ?)')->execute([(int) $sam['id'], 'Plan the launch', $now, $now]);
$search = new SearchService($pdo, $root);
$result = $search->search($samUser, 'plan');
$titles = [];
foreach ($result['groups'] as $group) {
    foreach ($group['items'] as $item) {
        $titles[$group['type']][] = $item['title'];
    }
}
check(in_array('Quarterly plan', $titles['projects'] ?? [], true) && in_array('Plan review', $titles['events'] ?? [], true) && in_array('Plan the launch', $titles['conversations'] ?? [], true), 'Search finds the member\'s docs, events and conversations');
check(!in_array('Alex secret plan', $titles['projects'] ?? [], true) && !in_array('Alex plan meeting', $titles['events'] ?? [], true), 'Search never returns other members\' records');
check($search->search($samUser, 'p')['groups'] === [], 'Searches shorter than 2 letters return nothing');
check(in_array('Calendar', array_column($search->search($samUser, 'calen', 'apps')['groups'][0]['items'] ?? [], 'title'), true), 'Search finds applications');
check(!in_array('Admin', array_column($search->search($samUser, 'admin', 'apps')['groups'][0]['items'] ?? [], 'title'), true), 'Members cannot find apps they may not open');
$percent = $search->search($samUser, '100%');
check(($percent['groups'][0]['items'][0]['title'] ?? '') === 'Quarterly plan' && count($percent['groups']) === 1, 'Special characters (%, _) are searched literally');
$adminMembers = $search->search($adminUser, 'alex', 'members');
check(($adminMembers['groups'][0]['items'][0]['title'] ?? '') === 'Alex Kim', 'Admins can find any member');
check($search->search($samUser, 'alex', 'members')['groups'] === [], 'Members only find people in their own team');
for ($i = 0; $i < 7; $i++) {
    $pdo->prepare('INSERT INTO workspace_pages (user_id, page_type, title, content, position, created_at, updated_at) VALUES (?, ?, ?, ?, 0, ?, ?)')->execute([(int) $sam['id'], 'sheet', 'Plan sheet ' . $i, '', $now, $now]);
}
$first = $search->search($samUser, 'plan', 'projects', 1, 5);
$second = $search->search($samUser, 'plan', 'projects', 2, 5);
check($first['groups'][0]['has_more'] === true && count($second['groups'][0]['items']) === 3 && $second['groups'][0]['has_more'] === false, 'Search results are paginated');

/* Files: search + references ------------------------------------------------------------ */
$drives = new StorageDriveService($pdo, new StorageProvisioner($root, $pdo));
$samDrive = $drives->drivesForUser((int) $sam['id'])[0] ?? null;
check($samDrive !== null, 'Each member has a storage drive');
$pdo->prepare('INSERT INTO storage_drive_folders (drive_id, folder_name, created_at) VALUES (?, ?, ?)')->execute([(int) $samDrive['id'], 'Invoices', $now]);
(new StorageProvisioner($root, $pdo))->createFolderForUser((string) $samDrive['storage_key'], 'Invoices');
(new StorageProvisioner($root, $pdo))->writeFileForUser((string) $samDrive['storage_key'], 'Invoices', 'invoice-2026.pdf', 'pdf');
$files = $search->search($samUser, 'invoice', 'files');
$fileTitles = array_column($files['groups'][0]['items'] ?? [], 'title');
check(in_array('Invoices', $fileTitles, true) && in_array('invoice-2026.pdf', $fileTitles, true), 'Search finds the member\'s folders and files');
check($search->search($alexUser, 'invoice', 'files')['groups'] === [], 'Search never finds files in other members\' drives');
$reference = FileReferenceService::make((int) $samDrive['id'], 'Invoices', 'invoice-2026.pdf');
check(FileReferenceService::parse($reference) === ['drive_id' => (int) $samDrive['id'], 'folder' => 'Invoices', 'file' => 'invoice-2026.pdf'], 'File references round-trip');
$resolved = (new FileReferenceService($pdo, $drives))->resolve((int) $sam['id'], $reference);
check(str_starts_with($resolved['view_url'], '/storage/view?') && $resolved['can_download'], 'File references resolve to view and download links for the owner');
$threw = false;
try {
    (new FileReferenceService($pdo, $drives))->resolve((int) $alex['id'], $reference);
} catch (InvalidArgumentException) {
    $threw = true;
}
check($threw, 'File references refuse members without access');
$threw = false;
try {
    FileReferenceService::parse('file:1/../etc/passwd');
} catch (InvalidArgumentException) {
    $threw = true;
}
check($threw, 'File references reject path tricks');

/* Breadcrumbs ------------------------------------------------------------------------- */
$crumbs = ShellContext::breadcrumbs($registry->get('onslo.messenger'), 'Compose message');
check(array_column($crumbs, 'label') === ['Home', 'Messenger', 'Compose message'] && $crumbs[2]['href'] === null && $crumbs[1]['href'] === '/messenger', 'Breadcrumbs show Home › App › Page');
check(array_column(ShellContext::breadcrumbs($registry->get('onslo.dashboard'), 'Dashboard'), 'label') === ['Home', 'Dashboard'], 'Breadcrumbs skip a page title that repeats the app name');

/* Admin accounts are paying accounts that can host a team ----------------------------- */
$planOf = static fn (int $id): string => (string) $pdo->query('SELECT plan_key FROM memberships WHERE user_id = ' . $id)->fetchColumn();
$adminId = (int) $admin['id'];
$pdo->prepare("UPDATE memberships SET plan_key = 'free' WHERE user_id = ?")->execute([$adminId]);
$teams = new App\Services\TeamService($pdo);
check(!$teams->isPaidHost($adminId), 'An admin made from an ordinary sign-up starts on Free (as on the live site)');
$migration = require dirname(__DIR__) . '/database/migrations/036_admin_accounts_paid.php';
$migration($pdo);
check($planOf($adminId) === 'admin' && $teams->isPaidHost($adminId), 'The database update puts every admin on the paid admin plan');
check($teams->seatLimit($adminId) === 15 && (int) $pdo->query('SELECT quota_bytes FROM storage_accounts WHERE user_id = ' . $adminId)->fetchColumn() === 107374182400, 'Admins get 15 team seats and 100 GB');
check((new App\Services\AdminAccountService($pdo))->ensureAdminPlan($adminId) === false, 'Checking again changes nothing');
$memberId = (int) $registration->register('plain@example.test', 'Sample-Passw0rd-2026!', 'Pat', 'Plain', true)['id'];
check($planOf($memberId) === 'free', 'Ordinary members are not moved onto the admin plan');
$teams->ensurePaidTeam($adminId);
$summary = $teams->summaryForUser($adminId);
check($summary['canHost'] && $summary['teamActive'] && $summary['seatLimit'] === 15, 'The admin can host an active team');
check((int) $pdo->query("SELECT COUNT(*) FROM memberships m JOIN membership_plans p ON p.plan_key = m.plan_key WHERE m.user_id = $adminId AND p.price_cents > 0")->fetchColumn() === 0, 'The admin plan never counts as revenue');

/* Team invitations are emailed ------------------------------------------------------------ */
$sentMail = [];
$fakeSend = static function (string $to, string $subject, string $text) use (&$sentMail): string {
    $sentMail[] = compact('to', 'subject', 'text');

    return 'sent';
};
$inviteMailer = new App\Services\TeamInviteMailer($pdo, $fakeSend);
$newInviteId = $teams->invite($adminId, 'brand.new@example.com');
check($newInviteId > 0, 'Inviting returns the new invitation');
check($inviteMailer->send($newInviteId) === 'sent' && count($sentMail) === 1, 'The invitation is emailed');
check($sentMail[0]['to'] === 'brand.new@example.com' && str_contains($sentMail[0]['subject'], 'invited you to their ONSLO AI team'), 'The email goes to the invitee and names the host');
check(str_contains($sentMail[0]['text'], '/register?email=brand.new%40example.com'), 'Someone new gets a sign-up link for that email');
check($inviteMailer->waitSeconds($newInviteId) > 0, 'It can\'t be resent straight away (no flooding)');
$existingInviteId = $teams->invite($adminId, 'plain@example.test');
$inviteMailer->send($existingInviteId);
check(str_contains($sentMail[1]['text'], '/login?email=plain%40example.test') && !str_contains($sentMail[1]['text'], '/register'), 'Someone with an account gets a sign-in link');
$row = $pdo->query('SELECT email_status, emailed_at FROM team_invitations WHERE id = ' . $newInviteId)->fetch(PDO::FETCH_ASSOC);
check($row['email_status'] === 'sent' && $row['emailed_at'] !== null, 'The invitation remembers it was emailed');
$failing = new App\Services\TeamInviteMailer($pdo, static fn (): string => 'email not set up');
check($failing->send($newInviteId) === 'email not set up' && $failing->waitSeconds($newInviteId) === 0, 'Without email set up, the host is told and can send it later');
check(App\Services\TeamInviteMailer::hostMessage('a@b.co', 'email not set up')[0] === 'warning', 'The host sees a warning, not a success, when it was not emailed');
check($teams->hasPendingInvitation('BRAND.NEW@example.com'), 'A new sign-up with an invited email is sent to Team');
try {
    $teams->hostInvitation($memberId, $newInviteId);
    check(false, 'Only the host can resend their invitation');
} catch (InvalidArgumentException) {
    check(true, 'Only the host can resend their invitation');
}
check((new App\Services\MailService($pdo))->send('x@example.com', 's', 't') === 'email not set up', 'Real sending reports "email not set up" until Resend is added');

/* System Overview: page views and widgets -------------------------------------------- */
$views = new App\Services\PageViewService($pdo);
$browser = ['HTTP_USER_AGENT' => 'Mozilla/5.0', 'HTTP_ACCEPT' => 'text/html'];
check(App\Services\PageViewService::shouldCount('GET', '/', 200, $browser), 'A normal page visit is counted');
check(!App\Services\PageViewService::shouldCount('GET', '/admin', 200, $browser), 'Admin pages are not counted');
check(!App\Services\PageViewService::shouldCount('GET', '/assets/css/app.css', 200, $browser), 'Files are not counted');
check(!App\Services\PageViewService::shouldCount('GET', '/', 302, $browser), 'Redirects are not counted');
check(!App\Services\PageViewService::shouldCount('POST', '/login', 200, $browser), 'Form posts are not counted');
check(!App\Services\PageViewService::shouldCount('GET', '/', 200, ['HTTP_USER_AGENT' => 'Googlebot/2.1', 'HTTP_ACCEPT' => 'text/html']), 'Bots are not counted');
check(App\Services\PageViewService::normalize('/storage/123/edit?x=1') === '/storage/:id/edit', 'Page addresses with ids are grouped');
$now = time();
$views->record('/', $now);
$views->record('/', $now);
$views->record('/login', $now - 3 * 86400);
$views->record('/pricing', $now - 400 * 86400);
$overview = $views->overview($now);
check($overview['hour']['total'] === 2 && count($overview['hour']['data']) === 24, 'By hour: the last 24 hours');
check($overview['day']['total'] === 3 && count($overview['day']['data']) === 30, 'By day: the last 30 days');
check(count($overview['week']['data']) === 12 && count($overview['month']['data']) === 12 && count($overview['year']['data']) === 5, 'By week, month and year');
check($overview['year']['total'] === 4, 'By year includes last year');
check($overview['day']['top'][0] === ['path' => '/', 'views' => 2], 'Top pages are ordered by views');
$stats = new App\Services\AdminOverviewService($pdo);
$users = $stats->users();
check($users['total'] >= 2 && $users['admins'] >= 1 && $users['team'] === (int) $pdo->query("SELECT COUNT(*) FROM team_members WHERE role_key = 'member'")->fetchColumn(), 'Users widget counts users, admins and team members');
check($users['hosts'] + $users['team'] + $users['free'] + $users['admins'] === $users['total'], 'Host, team, free and admin users add up to the total');
check($users['total'] === (int) $pdo->query('SELECT COUNT(*) FROM users WHERE is_demo = 0')->fetchColumn(), 'Demo accounts are not counted');
$payments = $stats->payments();
check(isset($payments['ytd'], $payments['week'], $payments['month'], $payments['year'], $payments['all']), 'Payments widget has YTD, week, month, year and all time');
$inbox = $stats->inbox($adminId);
check(isset($inbox['tickets_waiting'], $inbox['messages_unread']), 'Support & messages widget has tickets and unread messages');

/* Storage: folders inside folders ---------------------------------------------------------- */
check(App\Support\FolderPath::isValid('Projects/2027/Designs') && !App\Support\FolderPath::isValid('Projects//2027') && !App\Support\FolderPath::isValid('../etc') && !App\Support\FolderPath::isValid('a/'), 'Folder paths are checked segment by segment');
check(!App\Support\FolderPath::isValid(implode('/', array_fill(0, 9, 'a'))) && App\Support\FolderPath::isValid(implode('/', array_fill(0, 8, 'a'))), 'Folders go up to 8 levels deep');
check(App\Support\FolderPath::parent('A/B/C') === 'A/B' && App\Support\FolderPath::name('A/B/C') === 'C' && App\Support\FolderPath::root('A/B/C') === 'A' && App\Support\FolderPath::parent('A') === '', 'Parent, name and top folder of a path');
check(App\Support\FolderPath::isWithin('A/B', 'A') && !App\Support\FolderPath::isWithin('AB', 'A') && App\Support\FolderPath::isWithin('A', 'A'), 'Inside-a-folder check does not confuse "AB" with "A"');
$sample = ['A', 'A/B', 'A/B/C', 'AB', 'D'];
check(App\Support\FolderPath::tree($sample, 'A') === ['A', 'A/B', 'A/B/C'] && App\Support\FolderPath::children($sample, '') === ['A', 'AB', 'D'] && App\Support\FolderPath::children($sample, 'A') === ['A/B'], 'A folder\'s tree and its direct children');
check(App\Support\FolderPath::rebase('A/B/C', 'A/B', 'X/B') === 'X/B/C' && App\Support\FolderPath::rebase('A/B', 'A/B', 'Z') === 'Z', 'Moving a folder moves everything inside it');

exec('rm -rf ' . escapeshellarg($storageRoot));
echo "All platform tests passed.\n";
