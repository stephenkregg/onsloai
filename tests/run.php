<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Database\Migrator;
use App\Services\AdminBootstrapService;
use App\Services\ApiSecretCipher;
use App\Services\AuthenticationService;
use App\Services\CalendarService;
use App\Services\DemoUserService;
use App\Services\IntegrationConfigService;
use App\Services\MembershipPlanService;
use App\Services\PlatformLaunchService;
use App\Services\RegistrationService;
use App\Services\StorageProvisioner;
use App\Services\StripeBillingService;
use App\Services\TeamService;
use App\Services\UserIdGenerator;
use App\Support\Env;

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function hasBalancedUserIdCharacters(string $userId): bool
{
    return preg_match('/\A[A-Za-z0-9]{12}\z/', $userId) === 1
        && preg_match_all('/[0-9]/', $userId) === 4
        && preg_match_all('/[A-Z]/', $userId) === 4
        && preg_match_all('/[a-z]/', $userId) === 4;
}

function app_db(): PDO
{
    global $pdo;

    return $pdo;
}

$envTestSuffix = strtoupper(bin2hex(random_bytes(6)));
$envTestKeys = [
    'exported' => 'GARWIN_TEST_EXPORTED_' . $envTestSuffix,
    'inline_comment' => 'GARWIN_TEST_INLINE_COMMENT_' . $envTestSuffix,
    'quoted_value' => 'GARWIN_TEST_QUOTED_VALUE_' . $envTestSuffix,
    'quoted_comment_value' => 'GARWIN_TEST_QUOTED_COMMENT_VALUE_' . $envTestSuffix,
    'empty_value' => 'GARWIN_TEST_EMPTY_VALUE_' . $envTestSuffix,
    'existing_value' => 'GARWIN_TEST_EXISTING_VALUE_' . $envTestSuffix,
];
$previousEnvironment = [];
$previousEnv = [];
foreach ($envTestKeys as $key) {
    $previousEnvironment[$key] = getenv($key);
    $previousEnv[$key] = array_key_exists($key, $_ENV) ? $_ENV[$key] : null;
}
$envFixture = tempnam(sys_get_temp_dir(), 'garwinai-env-test-');
if ($envFixture === false) {
    throw new RuntimeException('Unable to create the environment test fixture.');
}

try {
    $envContents = implode("\n", [
        '# ignored comment',
        'export ' . $envTestKeys['exported'] . '=exported-value',
        $envTestKeys['inline_comment'] . '=plain-value # ignored suffix',
        $envTestKeys['quoted_value'] . '="quoted # value"',
        $envTestKeys['quoted_comment_value'] . '="quoted # value" # trailing comment',
        $envTestKeys['empty_value'] . '=',
        $envTestKeys['existing_value'] . '=file-value',
        'INVALID_ENV_LINE',
        '',
    ]);
    if (file_put_contents($envFixture, $envContents) === false) {
        throw new RuntimeException('Unable to write the environment test fixture.');
    }
    putenv($envTestKeys['existing_value'] . '=process-value');
    Env::load($envFixture);

    assertTrue(Env::get($envTestKeys['exported']) === 'exported-value', 'The env loader must support export-prefixed assignments.');
    assertTrue(Env::get($envTestKeys['inline_comment']) === 'plain-value', 'The env loader must strip unquoted inline comments.');
    assertTrue(Env::get($envTestKeys['quoted_value']) === 'quoted # value', 'The env loader must preserve comment characters in quoted values.');
    assertTrue(Env::get($envTestKeys['quoted_comment_value']) === 'quoted # value', 'The env loader must ignore inline comments after quoted values.');
    assertTrue(Env::get($envTestKeys['empty_value']) === '', 'The env loader must preserve empty values.');
    assertTrue(Env::get($envTestKeys['existing_value']) === 'process-value', 'The env loader must not override existing process values.');
} finally {
    unlink($envFixture);
    foreach ($envTestKeys as $key) {
        if ($previousEnvironment[$key] === false) {
            putenv($key);
        } else {
            putenv($key . '=' . $previousEnvironment[$key]);
        }
        if ($previousEnv[$key] === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $previousEnv[$key];
        }
    }
}

putenv('MAIL_DRIVER=log'); // never send real email from the test run
$pdo = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
$migrations = (new Migrator($pdo))->migrate(dirname(__DIR__) . '/database/migrations');
assertTrue(
    $migrations === [
        '001_create_platform_foundation.php',
        '002_add_admin_launch_and_demo_users.php',
        '003_create_workspace_features.php',
        '004_create_calendar_events.php',
        '005_create_ai_assistant.php',
        '007_create_billing.php',
        '008_create_appzone_checkout.php',
        '009_seed_developer_app.php',
        '010_create_messages.php',
        '011_create_workspace_pages.php',
        '012_create_teams.php',
        '013_add_ai_token_credits.php',
        '014_seed_appzone_apps.php',
        '015_reserve_system_files_storage.php',
        '016_message_mailboxes.php',
        '017_extend_public_user_ids.php',
        '018_shared_storage_drives.php',
        '019_pro_plan_one_team_seat.php',
        '020_create_named_calendars.php',
        '021_calendar_team_access.php',
        '022_storage_drive_access_and_host_quota.php',
        '023_create_storage_addon_subscriptions.php',
        '024_add_appzone_images.php',
        '025_appzone_monthly_subscriptions.php',
        '026_seed_premium_appzone_demos.php',
        '027_appzone_developer_premium.php',
        '028_admin_host_plan.php',
        '029_admin_members.php',
        '030_support_tickets.php',
        '031_remote_view.php',
        '032_financial_ledger.php',
        '033_storage_folder_permissions.php',
        '034_appzone_packages.php',
        '035_plan_builder.php',
        '036_account_security.php',
        '037_permissions_and_team_roles.php',
        '038_usage_limits.php',
        '039_addon_packs.php',
        '040_account_profile.php',
        '041_r2_storage_and_apps.php',
        '042_assistant_attachments.php',
        '043_assistant_projects.php',
        '044_assistant_actions.php',
        '045_contacts.php',
        '046_builder_drafts.php',
        '047_team_invitation_links.php',
    ],
    'Foundation, admin, and workspace migrations must apply.'
);
assertTrue(
    (new Migrator($pdo))->migrate(dirname(__DIR__) . '/database/migrations') === [],
    'Applied migrations must be idempotent.'
);
$legacyStoreItems = (int) $pdo->query(
    "SELECT COUNT(*) FROM appzone_items WHERE is_published = 1 AND launch_url IN ('/dashboard', '/settings')"
)->fetchColumn();
assertTrue($legacyStoreItems === 0, 'Legacy widget and theme listings must be unpublished from AppZone.');

$storageRoot = sys_get_temp_dir() . '/garwinai-test-' . bin2hex(random_bytes(8));
putenv('GARWIN_STORAGE_PATH=' . $storageRoot);
$storage = new StorageProvisioner(dirname(__DIR__));
putenv('APP_STORAGE_DRIVER=webdav');
putenv('APP_STORAGE_WEBDAV_URL=http://files.example.test/');
putenv('APP_STORAGE_WEBDAV_USERNAME=webdisk-test');
putenv('APP_STORAGE_WEBDAV_PASSWORD=not-a-real-password');
$webdavReadiness = (new StorageProvisioner(dirname(__DIR__)))->readiness($pdo);
assertTrue(
    !$webdavReadiness['ready'] && str_contains($webdavReadiness['detail'], 'HTTPS WebDAV endpoint'),
    'WebDAV must be selected explicitly and reject insecure or incomplete endpoint configuration.'
);
putenv('APP_STORAGE_DRIVER=r2');
putenv('R2_ACCOUNT_ID=not-an-account');
putenv('R2_ACCESS_KEY_ID=r2-test');
putenv('R2_SECRET_ACCESS_KEY=not-a-real-secret');
putenv('R2_BUCKET=onsloai-test');
$r2Readiness = (new StorageProvisioner(dirname(__DIR__)))->readiness($pdo);
assertTrue(
    !$r2Readiness['ready'] && str_contains($r2Readiness['detail'], 'Cloudflare R2'),
    'R2 storage must be selected explicitly and reject an incomplete account configuration.'
);
putenv('R2_ENDPOINT=http://r2.example.test');
assertTrue(
    !(new StorageProvisioner(dirname(__DIR__)))->readiness($pdo)['ready'],
    'R2 storage must refuse an insecure http endpoint.'
);
putenv('R2_ENDPOINT');
putenv('R2_ACCOUNT_ID');
putenv('R2_ACCESS_KEY_ID');
putenv('R2_SECRET_ACCESS_KEY');
putenv('R2_BUCKET');
putenv('APP_STORAGE_DRIVER');
putenv('APP_STORAGE_WEBDAV_URL');
putenv('APP_STORAGE_WEBDAV_USERNAME');
putenv('APP_STORAGE_WEBDAV_PASSWORD');
$registration = new RegistrationService($pdo, new UserIdGenerator($pdo), $storage);
$user = $registration->register(
    'Test.User@example.com',
    'correct horse battery staple',
    'Test',
    'User',
    true
);

assertTrue(hasBalancedUserIdCharacters($user['user_id']), 'Public user IDs must contain exactly four digits, uppercase letters, and lowercase letters.');
assertTrue($user['email'] === 'test.user@example.com', 'Emails must be normalized before storage.');
$userRow = $pdo->query('SELECT password_hash FROM users WHERE id = ' . (int) $user['id'])->fetch();
assertTrue(password_verify('correct horse battery staple', $userRow['password_hash']), 'Passwords must be hashed with a supported secure algorithm.');
assertTrue($userRow['password_hash'] !== 'correct horse battery staple', 'Passwords must never be stored in plaintext.');

$relatedRecords = [
    'memberships' => 'free',
    'user_preferences' => '{}',
    'dashboard_layouts' => '{"widgets":[]}',
    'ai_budgets' => '300',
    'storage_accounts' => '1073741824',
];
foreach ($relatedRecords as $table => $expected) {
    $statement = $pdo->prepare("SELECT * FROM {$table} WHERE user_id = :user_id");
    $statement->execute(['user_id' => $user['id']]);
    $record = $statement->fetch();
    assertTrue($record !== false, "Registration must initialize {$table}.");
    if ($table === 'memberships') {
        assertTrue($record['plan_key'] === $expected, 'New accounts must start on the Free plan.');
    } elseif ($table === 'user_preferences') {
        assertTrue($record['preferences_json'] === $expected, 'New accounts must start with default preferences.');
    } elseif ($table === 'dashboard_layouts') {
        assertTrue($record['layout_json'] === $expected, 'New accounts must start with a dashboard layout.');
    } elseif ($table === 'ai_budgets') {
        assertTrue(
            (int) $record['budget_tokens'] === 3000 && (int) $record['purchased_tokens'] === 0,
            'Free accounts must initialize with 3,000 monthly AI tokens and no purchased credits.'
        );
    } else {
        assertTrue((string) $record['quota_bytes'] === $expected, 'Free accounts must initialize 1 GB of storage.');
        assertTrue(
            (int) $record['used_bytes'] === StorageProvisioner::SYSTEM_FILES_BYTES,
            'New accounts must reserve 0.6 GB for System Files.'
        );
    }
}

$folderNames = $pdo->query(
    'SELECT folder_name FROM storage_folders WHERE user_id = ' . (int) $user['id'] . ' ORDER BY folder_name'
)->fetchAll(PDO::FETCH_COLUMN);
$expectedFolders = ['Audio', 'Documents', 'Images', 'System', 'Trash Bin', 'Videos'];
assertTrue($folderNames === $expectedFolders, 'Registration must initialize the six private storage folders.');
$storagePath = $storageRoot . '/ACSD-73h5ZXp1Q/UCSD-' . $user['user_id'] . '-001';
assertTrue(is_dir($storagePath . '/Documents') && (fileperms($storagePath) & 0077) === 0, 'Private storage must be provisioned with restrictive permissions.');
$documentContents = $storage->listContents('UCSD-' . $user['user_id'] . '-001', 'Documents');
assertTrue($documentContents === [], 'Storage browsing must list an empty provisioned folder.');
file_put_contents($storagePath . '/Documents/notes.txt', 'fixture');
$documentContents = $storage->listContents('UCSD-' . $user['user_id'] . '-001', 'Documents');
assertTrue(
    count($documentContents) === 1 && $documentContents[0]['name'] === 'notes.txt' && $documentContents[0]['size'] === 7,
    'Storage browsing must return private file metadata.'
);
$privateFilePath = $storage->filePathForUser('UCSD-' . $user['user_id'] . '-001', 'Documents', 'notes.txt');
assertTrue($privateFilePath === $storagePath . '/Documents/notes.txt', 'Storage file lookup must stay inside the user folder.');
$deletedBytes = $storage->deleteFileForUser('UCSD-' . $user['user_id'] . '-001', 'Documents', 'notes.txt');
assertTrue($deletedBytes === 7 && !file_exists($privateFilePath), 'Storage files must be deletable with their byte size reported.');
$storage->createFolderForUser('UCSD-' . $user['user_id'] . '-001', 'Personal Files');
assertTrue(
    $storage->listContents('UCSD-' . $user['user_id'] . '-001', 'Personal Files') === [],
    'Users must be able to create private folders.'
);
$traversalRejected = false;
try {
    $storage->createFolderForUser('UCSD-' . $user['user_id'] . '-001', '../outside');
} catch (RuntimeException) {
    $traversalRejected = true;
}
assertTrue($traversalRejected, 'Storage must reject folder traversal attempts.');
$storage->removeEmptyFolderForUser('UCSD-' . $user['user_id'] . '-001', 'Personal Files');
$legacyFilePath = $storagePath . '/Documents/legacy.txt';
file_put_contents($legacyFilePath, 'old');
putenv('APP_STORAGE_DRIVER=database');
$databaseStorage = new StorageProvisioner(dirname(__DIR__), $pdo);
$legacyListing = $databaseStorage->listContents('UCSD-' . $user['user_id'] . '-001', 'Documents');
$legacyStream = fopen('php://temp', 'w+b');
$databaseStorage->streamFileForUser('UCSD-' . $user['user_id'] . '-001', 'Documents', 'legacy.txt', $legacyStream);
rewind($legacyStream);
assertTrue(
    count($legacyListing) === 1 && $legacyListing[0]['name'] === 'legacy.txt'
        && stream_get_contents($legacyStream) === 'old',
    'Database-backed Storage must continue to list and read existing local files after switching drivers.'
);
fclose($legacyStream);
assertTrue(
    $databaseStorage->deleteFileForUser('UCSD-' . $user['user_id'] . '-001', 'Documents', 'legacy.txt') === 3
        && !file_exists($legacyFilePath),
    'Database-backed Storage must continue to delete legacy local files and report their size.'
);
putenv('APP_STORAGE_DRIVER');

$pdo->prepare(
    'INSERT INTO appzone_items (name, description, launch_url, price_cents, is_published, created_at, updated_at)
     VALUES (:name, :description, :launch_url, :price_cents, :is_published, :created_at, :updated_at)'
)->execute([
    'name' => 'Fixture app',
    'description' => 'Test listing',
    'launch_url' => 'https://example.test/app',
    'price_cents' => 0,
    'is_published' => 1,
    'created_at' => gmdate('Y-m-d H:i:s'),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
$appId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO appzone_ratings (app_id, user_id, rating, created_at, updated_at)
     VALUES (:app_id, :user_id, :rating, :created_at, :updated_at)'
)->execute([
    'app_id' => $appId,
    'user_id' => $user['id'],
    'rating' => 5,
    'created_at' => gmdate('Y-m-d H:i:s'),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
assertTrue((int) $pdo->query('SELECT rating FROM appzone_ratings WHERE app_id = ' . $appId)->fetchColumn() === 5, 'AppZone ratings must persist 1-to-5 star values.');
$installStatement = $pdo->prepare(
    'INSERT INTO appzone_installs (app_id, user_id, installed_at)
     VALUES (:app_id, :user_id, :installed_at) ON CONFLICT (app_id, user_id) DO NOTHING'
);
$installStatement->execute(['app_id' => $appId, 'user_id' => $user['id'], 'installed_at' => gmdate('Y-m-d H:i:s')]);
$installStatement->execute(['app_id' => $appId, 'user_id' => $user['id'], 'installed_at' => gmdate('Y-m-d H:i:s')]);
assertTrue(
    (int) $pdo->query('SELECT COUNT(*) FROM appzone_installs WHERE app_id = ' . $appId)->fetchColumn() === 1,
    'An AppZone app can only be installed once per user.'
);

$_SESSION = ['user_id' => $user['id']];
$_GET = [];
$originalCalendarRequestUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/calendar';
ob_start();
(new App\Http\Controllers\CalendarController())->index();
$firstCalendarSetupHtml = (string) ob_get_clean();
assertTrue(
    str_contains($firstCalendarSetupHtml, 'Name your first calendar')
        && str_contains($firstCalendarSetupHtml, 'name="name"'),
    'Accounts without a personal calendar must be prompted to name their first calendar.'
);
$calendarService = new CalendarService($pdo, $storage);
$personalCalendarId = $calendarService->createPersonalCalendar((int) $user['id'], 'Personal');
$calendarService->syncCalendar($personalCalendarId);
$calendarCopyPath = $storage->filePathForUser(
    'UCSD-' . $user['user_id'] . '-001',
    'System',
    'calendar-' . $personalCalendarId . '.json'
);
$calendarCopy = json_decode((string) file_get_contents($calendarCopyPath), true, 512, JSON_THROW_ON_ERROR);
assertTrue(
    $calendarCopy['calendar_id'] === $personalCalendarId && $calendarCopy['name'] === 'Personal',
    'Personal calendar metadata must be mirrored as JSON in the user Storage System folder.'
);
$freeCalendarLimitEnforced = false;
try {
    $calendarService->createPersonalCalendar((int) $user['id'], 'Second calendar');
} catch (InvalidArgumentException) {
    $freeCalendarLimitEnforced = true;
}
assertTrue($freeCalendarLimitEnforced, 'Free accounts must be limited to one personal calendar.');
$_GET = ['month' => gmdate('Y-m')];
$calendarStart = gmdate('Y-m-d') . ' 10:00:00';
$calendarEnd = gmdate('Y-m-d') . ' 11:00:00';
$calendarInsert = $pdo->prepare(
    'INSERT INTO calendar_events
     (user_id, calendar_id, title, description, starts_at, ends_at, created_at, updated_at)
     VALUES (:user_id, :calendar_id, :title, :description, :starts_at, :ends_at, :created_at, :updated_at)'
);
$calendarInsert->execute([
    'user_id' => $user['id'],
    'calendar_id' => $personalCalendarId,
    'title' => 'Workspace planning',
    'description' => 'Review the next milestone.',
    'starts_at' => $calendarStart,
    'ends_at' => $calendarEnd,
    'created_at' => gmdate('Y-m-d H:i:s'),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
$calendarViewRequestUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/calendar?month=' . gmdate('Y-m');
ob_start();
(new App\Http\Controllers\CalendarController())->index();
$calendarHtml = (string) ob_get_clean();
$calendarCopy = json_decode((string) file_get_contents($calendarCopyPath), true, 512, JSON_THROW_ON_ERROR);
assertTrue(
    str_contains($calendarHtml, 'Calendar') && str_contains($calendarHtml, 'Workspace planning')
        && str_contains($calendarHtml, 'has-module-pane') && !str_contains($calendarHtml, 'module-pane-right')
        && str_contains($calendarHtml, 'data-pane-side="left"') && str_contains($calendarHtml, 'Create an event')
        && str_contains($calendarHtml, 'Starts (UTC)')
        && str_contains($calendarHtml, 'data-calendar-context-menu')
        && str_contains($calendarHtml, 'Team Access')
        && str_contains($calendarHtml, '2027 All Rights Reserved.')
        && count($calendarCopy['events']) === 1 && $calendarCopy['events'][0]['title'] === 'Workspace planning',
    'The calendar must render its event form and context menu, and refresh the Storage snapshot from the database.'
);
if ($calendarViewRequestUri === null) {
    unset($_SERVER['REQUEST_URI']);
} else {
    $_SERVER['REQUEST_URI'] = $calendarViewRequestUri;
}
$_GET = [];
if ($originalCalendarRequestUri === null) {
    unset($_SERVER['REQUEST_URI']);
} else {
    $_SERVER['REQUEST_URI'] = $originalCalendarRequestUri;
}
$originalAssistantRequestUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/assistant';
ob_start();
(new App\Http\Controllers\AssistantController())->index();
$newAssistantHtml = (string) ob_get_clean();
assertTrue(
    str_contains($newAssistantHtml, 'What can I help with?')
        && str_contains($newAssistantHtml, 'title="Team"')
        && !str_contains($newAssistantHtml, 'Pin Team to the top bar')
        && !str_contains($newAssistantHtml, 'has-module-pane')
        && !str_contains($newAssistantHtml, 'class="module-pane"'),
    'A new Assistant session must show Team without unauthorized pin controls and keep the middle pane hidden.'
);
$originalTeamRequestUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/team';
ob_start();
(new App\Http\Controllers\TeamController())->index();
$freeTeamHtml = (string) ob_get_clean();
assertTrue(
    str_contains($freeTeamHtml, 'Team Members')
        && str_contains($freeTeamHtml, '<span class="module-pane-count">(0/0)</span>'),
    'Free Members must see a 0/0 Team Members seat count in the module pane.'
);
if ($originalTeamRequestUri === null) {
    unset($_SERVER['REQUEST_URI']);
} else {
    $_SERVER['REQUEST_URI'] = $originalTeamRequestUri;
}
$pdo->prepare(
    'INSERT INTO ai_conversations (user_id, title, created_at, updated_at)
     VALUES (:user_id, :title, :created_at, :updated_at)'
)->execute([
    'user_id' => $user['id'],
    'title' => 'Assistant pane fixture',
    'created_at' => gmdate('Y-m-d H:i:s'),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
$assistantPaneConversationId = (int) $pdo->lastInsertId();
$_GET = ['conversation' => (string) $assistantPaneConversationId];
ob_start();
(new App\Http\Controllers\AssistantController())->index();
$activeAssistantHtml = (string) ob_get_clean();
assertTrue(
    str_contains($activeAssistantHtml, 'has-module-pane')
        && str_contains($activeAssistantHtml, 'class="module-pane-assistant"'),
    'Selecting an Assistant conversation must open the middle history pane.'
);
if ($originalAssistantRequestUri === null) {
    unset($_SERVER['REQUEST_URI']);
} else {
    $_SERVER['REQUEST_URI'] = $originalAssistantRequestUri;
}
$_GET = [];
$originalAppZoneRequestUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/appzone';
ob_start();
(new App\Http\Controllers\AppZoneController())->index();
$appZoneHtml = (string) ob_get_clean();
if ($originalAppZoneRequestUri === null) {
    unset($_SERVER['REQUEST_URI']);
} else {
    $_SERVER['REQUEST_URI'] = $originalAppZoneRequestUri;
}
assertTrue(
    str_contains($appZoneHtml, 'Premium Apps') && str_contains($appZoneHtml, 'appzone-premium-section')
        && str_contains($appZoneHtml, 'Top Items') && str_contains($appZoneHtml, 'Most Viewed')
        && str_contains($appZoneHtml, 'Most purchased') && str_contains($appZoneHtml, 'Fixture app')
        && str_contains($appZoneHtml, 'ONSLO Developer') && str_contains($appZoneHtml, 'Research Desk')
        && str_contains($appZoneHtml, 'Design Studio') && str_contains($appZoneHtml, 'Project Flow')
        && str_contains($appZoneHtml, 'Insight Pro') && str_contains($appZoneHtml, 'Subscribe $9.99/mo')
        && str_contains($appZoneHtml, 'Subscribe $6.99/mo') && str_contains($appZoneHtml, 'Subscribe $14.99/mo')
        && str_contains($appZoneHtml, 'src="/assets/images/appzone/design-studio.svg"')
        && str_contains($appZoneHtml, 'appzone-store-header') && str_contains($appZoneHtml, 'appzone-search-form')
        && str_contains($appZoneHtml, 'module-pane-appzone') && str_contains($appZoneHtml, '>Top charts<')
        && !str_contains($appZoneHtml, 'appzone-category-tabs') && str_contains($appZoneHtml, '>AppZone</h1>')
        && str_contains($appZoneHtml, 'class="appzone-app-image"')
        && str_contains($appZoneHtml, 'alt="Preview image for ONSLO Developer"')
        && str_contains($appZoneHtml, 'src="/assets/images/appzone/developer.svg"')
        && str_contains($appZoneHtml, 'src="/assets/images/appzone/default.svg"')
        && !str_contains($appZoneHtml, 'Focus Timer') && !str_contains($appZoneHtml, 'Night Pulse')
        && !str_contains($appZoneHtml, '>Wordbase</h3>') && !str_contains($appZoneHtml, '>Spreadsheets</h3>'),
    'AppZone must show a modern app catalog while keeping workspace defaults and widgets out of the store.'
);
$premiumRowStart = strpos($appZoneHtml, 'appzone-premium-grid');
$topItemsStart = strpos($appZoneHtml, '<h2>Top Items</h2>');
$premiumRowHtml = $premiumRowStart !== false && $topItemsStart !== false
    ? substr($appZoneHtml, $premiumRowStart, $topItemsStart - $premiumRowStart)
    : '';
assertTrue(
    substr_count($premiumRowHtml, 'class="appzone-item appzone-item-feature') === 2,
    'The Premium Apps showcase must display exactly two randomly selected paid premium listings.'
);
$originalAppsRequestUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/apps';
ob_start();
(new App\Http\Controllers\AppZoneController())->myApps();
$myAppsHomeHtml = (string) ob_get_clean();
assertTrue(
    str_contains($myAppsHomeHtml, '>My Apps</h1>') && !str_contains($myAppsHomeHtml, '>AppZone</h1>')
        && str_contains($myAppsHomeHtml, 'id="app-module-pane"')
        && str_contains($myAppsHomeHtml, 'Browse Hundreds of Apps on AppZone') && str_contains($myAppsHomeHtml, 'href="/appzone"')
        && str_contains($myAppsHomeHtml, '/apps/settings?app=notes'),
    'Apps must open with My Apps in the big window and an AppZone banner that opens AppZone.'
);
$_SERVER['REQUEST_URI'] = '/appzone';
ob_start();
(new App\Http\Controllers\AppZoneController())->index();
$appsWorkspaceHtml = (string) ob_get_clean();
assertTrue(
    str_contains($appsWorkspaceHtml, '>AppZone</h1>') && str_contains($appsWorkspaceHtml, 'module-pane-appzone')
        && !str_contains($appsWorkspaceHtml, '>Installed</h2>')
        && str_contains($appsWorkspaceHtml, '>For you<') && str_contains($appsWorkspaceHtml, '>Top charts<')
        && str_contains($appsWorkspaceHtml, '>Free apps<') && str_contains($appsWorkspaceHtml, '>Paid apps<')
        && str_contains($appsWorkspaceHtml, 'href="/apps"') && !str_contains($appsWorkspaceHtml, 'module-pane-app-launch')
        && str_contains($appsWorkspaceHtml, 'Fixture app')
        && str_contains($appsWorkspaceHtml, 'Subscribe FREE')
        && str_contains($appsWorkspaceHtml, 'Subscribe $4.99/mo'),
    'AppZone must open with its own narrow category window beside the big store window, with free and paid demos.'
);
$appsNavPosition = strpos($appsWorkspaceHtml, '<span class="nav-text">Apps</span>');
$appZoneNavPosition = strpos($appsWorkspaceHtml, '<span class="nav-text">AppZone</span>');
$storageNavPosition = strpos($appsWorkspaceHtml, '<span class="nav-text">Storage</span>');
assertTrue(
    $appsNavPosition !== false && $appZoneNavPosition !== false && $storageNavPosition !== false
        && $appsNavPosition < $appZoneNavPosition && $appZoneNavPosition < $storageNavPosition,
    'The main menu must list AppZone right after Apps.'
);
$_SERVER['REQUEST_URI'] = '/wordbase?view=notes';
$_GET = ['view' => 'notes'];
ob_start();
(new App\Http\Controllers\WordbaseController())->index();
$openAppHtml = (string) ob_get_clean();
$_GET = [];
assertTrue(
    str_contains($openAppHtml, 'module-pane-apps') && str_contains($openAppHtml, 'data-pane-app-list')
        && preg_match('#module-pane-app-row is-open"[^>]*>\s*<a class="module-pane-link active" href="/wordbase\?view=notes"#', $openAppHtml) === 1
        && substr_count($openAppHtml, 'module-pane-app-row is-open') === 1,
    'Opening an app must keep the My Apps list in the narrow window and highlight only that app.'
);
$notesApp = (new App\Services\NavigationService($pdo))->findApp((int) $user['id'], 'notes');
assertTrue(
    $notesApp !== null && $notesApp['href'] === '/wordbase?view=notes',
    'Notes must be a first-class default app with its own settings entry.'
);
if ($originalAppsRequestUri === null) {
    unset($_SERVER['REQUEST_URI']);
} else {
    $_SERVER['REQUEST_URI'] = $originalAppsRequestUri;
}
$appZonePriceFilter = App\Http\Controllers\AppZoneController::class;
$_GET = ['q' => 'Research', 'price' => 'paid'];
ob_start();
(new $appZonePriceFilter())->index();
$filteredAppZoneHtml = (string) ob_get_clean();
assertTrue(
    str_contains($filteredAppZoneHtml, 'Research Desk') && !str_contains($filteredAppZoneHtml, 'ONSLO Developer')
        && str_contains($filteredAppZoneHtml, 'name="q"') && str_contains($filteredAppZoneHtml, 'value="paid"'),
    'AppZone keyword and free/paid filters must constrain the app catalog.'
);
$developerAppId = (int) $pdo->query("SELECT id FROM appzone_items WHERE launch_url = '/developer'")->fetchColumn();
$installStatement->execute(['app_id' => $developerAppId, 'user_id' => $user['id'], 'installed_at' => gmdate('Y-m-d H:i:s')]);
assertTrue(
    App\Services\NavigationService::developerIsInstalled($pdo, (int) $user['id']),
    'Developer must count as installed once it is installed from AppZone.'
);
ob_start();
(new App\Http\Controllers\DeveloperController())->index();
$developerHtml = (string) ob_get_clean();
assertTrue(
    str_contains($developerHtml, '<h1>Developer</h1>') && str_contains($developerHtml, 'appzone.json')
        && str_contains($developerHtml, 'action="/developer/apps/upload"')
        && str_contains($developerHtml, 'Never execute developer-supplied PHP')
        && str_contains($developerHtml, '<pre><code>')
        && str_contains($developerHtml, 'action="/developer/apps/create"')
        && str_contains($developerHtml, 'Premium placement costs an additional 20%'),
    'The Developer app must show safe package guidance and AppZone listing and premium placement controls.'
);

$navigationService = new App\Services\NavigationService($pdo);
$freeNavigation = $navigationService->forUser($user);
assertTrue(
    ($freeNavigation['items']['team']['label'] ?? null) === 'Team'
        && ($freeNavigation['items']['team']['icon'] ?? null) === 'team',
    'The Team page must appear in every user sidebar with the three-person icon.'
);
assertTrue(
    $navigationService->pinnedKeys((int) $user['id']) === App\Services\NavigationService::DEFAULT_PINS,
    'New accounts must pin Wordbase, Spreadsheets, Codebase, Storage, and AppZone by default.'
);
assertTrue(!$navigationService->togglePin((int) $user['id'], 'calendar'), 'Calendar is fixed on the top bar and must not be pinnable.');
assertTrue(!$navigationService->togglePin((int) $user['id'], 'team'), 'Free Members must not be able to pin Host Member team features.');
assertTrue($navigationService->togglePin((int) $user['id'], 'codebase'), 'Pinned apps must be removable.');
assertTrue(
    $navigationService->pinnedKeys((int) $user['id']) === ['wordbase', 'spreadsheets', 'storage', 'appzone'],
    'Pin changes must persist in the user preferences.'
);
assertTrue(!$navigationService->togglePin((int) $user['id'], 'not-an-app'), 'Unknown items must not be pinnable.');

$teamService = new TeamService($pdo);
$pdo->prepare(
    'INSERT INTO membership_plans
     (plan_key, display_name, price_cents, billing_interval, storage_quota_bytes, ai_budget_cents, team_seats, enabled, updated_at)
     VALUES (:plan_key, :display_name, :price_cents, :billing_interval, :storage_quota_bytes, :ai_budget_cents, :team_seats, :enabled, :updated_at)'
)->execute([
    'plan_key' => 'team-test',
    'display_name' => 'Team Test',
    'price_cents' => 1000,
    'billing_interval' => 'month',
    'storage_quota_bytes' => 26843545600,
    'ai_budget_cents' => 0,
    'team_seats' => 1,
    'enabled' => 1,
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
$pdo->prepare('UPDATE memberships SET plan_key = :plan_key, status = :status WHERE user_id = :user_id')
    ->execute(['plan_key' => 'team-test', 'status' => 'active', 'user_id' => $user['id']]);
assertTrue(
    $calendarService->personalCalendarLimit((int) $user['id']) === 5,
    'Active paid accounts must be allowed up to five personal calendars.'
);
$archiveCalendarId = $calendarService->createPersonalCalendar((int) $user['id'], 'Archive');
$calendarService->syncCalendar($archiveCalendarId);
$calendarService->renamePersonalCalendar((int) $user['id'], $archiveCalendarId, 'Old events');
assertTrue(
    $calendarService->calendarForUser((int) $user['id'], $archiveCalendarId)['name'] === 'Old events',
    'Calendar rename must update the saved calendar name.'
);
$duplicatedCalendarId = $calendarService->duplicateCalendar((int) $user['id'], $personalCalendarId);
$duplicatedEvents = $pdo->prepare('SELECT COUNT(*) FROM calendar_events WHERE calendar_id = :calendar_id');
$duplicatedEvents->execute(['calendar_id' => $duplicatedCalendarId]);
assertTrue(
    (int) $duplicatedEvents->fetchColumn() === 1
        && $calendarService->calendarForUser((int) $user['id'], $duplicatedCalendarId)['name'] === 'Personal copy',
    'Duplicate must create a new calendar and copy its events.'
);
assertTrue(
    $calendarService->pasteEvents((int) $user['id'], $personalCalendarId, $archiveCalendarId, false) === 1,
    'Copy/paste must copy events into the target calendar.'
);
assertTrue(
    $calendarService->pasteEvents((int) $user['id'], $personalCalendarId, $archiveCalendarId, true) === 1,
    'Cut/paste must move events into the target calendar.'
);
$remainingSourceEvents = $pdo->prepare('SELECT COUNT(*) FROM calendar_events WHERE calendar_id = :calendar_id');
$remainingSourceEvents->execute(['calendar_id' => $personalCalendarId]);
$pastedTargetEvents = $pdo->prepare('SELECT COUNT(*) FROM calendar_events WHERE calendar_id = :calendar_id');
$pastedTargetEvents->execute(['calendar_id' => $archiveCalendarId]);
assertTrue(
    (int) $remainingSourceEvents->fetchColumn() === 0 && (int) $pastedTargetEvents->fetchColumn() === 2,
    'Cut/paste must remove the source events only after copying them to the destination.'
);
$calendarService->syncCalendar($archiveCalendarId);
$calendarService->deletePersonalCalendar((int) $user['id'], $archiveCalendarId);
assertTrue(
    $calendarService->calendarForUser((int) $user['id'], $archiveCalendarId) === null,
    'Calendar delete must remove the calendar and its events.'
);
$pdo->prepare('UPDATE storage_accounts SET quota_bytes = :quota WHERE user_id = :user_id')
    ->execute(['quota' => 26843545600, 'user_id' => $user['id']]);
$pdo->prepare('UPDATE storage_drives SET quota_bytes = :quota WHERE owner_user_id = :user_id AND drive_number = 1')
    ->execute(['quota' => 26843545600, 'user_id' => $user['id']]);
assertTrue($navigationService->togglePin((int) $user['id'], 'team'), 'Paid Hosts may pin Team after upgrading.');
assertTrue(
    $navigationService->pinnedKeys((int) $user['id']) === ['wordbase', 'spreadsheets', 'storage', 'appzone', 'team'],
    'Paid Hosts must be able to pin Team when a top-bar slot is available.'
);
$driveService = new App\Services\StorageDriveService($pdo, $storage);
$primaryDrive = $driveService->drivesForUser((int) $user['id'])[0];
$createdDriveIds = [];
for ($driveNumber = 2; $driveNumber <= 5; $driveNumber++) {
    $createdDriveIds[] = $driveService->createDrive((int) $user['id'], (int) $primaryDrive['id'], 1);
}
$driveRows = $driveService->drivesForUser((int) $user['id']);
assertTrue(
    count($driveRows) === 5
        && $driveRows[4]['drive_identifier'] === 'USD-' . $user['user_id'] . '-005',
    'Paid Hosts may split allocated storage into at most five drives with immutable identifiers.'
);
$driveService->renameDrive((int) $user['id'], $createdDriveIds[0], 'Team Archive');
$renamedDrive = $driveService->driveForUser((int) $user['id'], $createdDriveIds[0]);
assertTrue(
    $renamedDrive['title'] === 'Team Archive'
        && $renamedDrive['drive_identifier'] === 'USD-' . $user['user_id'] . '-002',
    'Drive titles may be renamed without changing their immutable identifiers.'
);
$sixthDriveRejected = false;
try {
    $driveService->createDrive((int) $user['id'], (int) $primaryDrive['id'], 1);
} catch (InvalidArgumentException) {
    $sixthDriveRejected = true;
}
assertTrue($sixthDriveRejected, 'Paid Hosts cannot split more than five drives.');
$_GET = [];
ob_start();
(new App\Http\Controllers\StorageController())->index();
$storageHtml = (string) ob_get_clean();
assertTrue(
    str_contains($storageHtml, '<h1>Storage</h1>')
        && str_contains($storageHtml, 'New Folder')
        && str_contains($storageHtml, 'data-storage-auto-upload')
        && str_contains($storageHtml, 'USD-' . $user['user_id'] . '-001'),
    'Storage must show its title, requested action icons, and immutable drive identifier.'
);
$teamTestUser = static function (string $email, string $firstName, string $lastName) use ($pdo, $storage): array {
    $now = gmdate('Y-m-d H:i:s');
    $publicId = (new UserIdGenerator($pdo))->generate();
    $insert = $pdo->prepare(
        'INSERT INTO users (user_id, email, password_hash, first_name, last_name, terms_accepted_at, created_at, updated_at)
         VALUES (:user_id, :email, :password_hash, :first_name, :last_name, :terms_accepted_at, :created_at, :updated_at)'
    );
    $insert->execute([
        'user_id' => $publicId,
        'email' => $email,
        'password_hash' => password_hash('team-test-password', PASSWORD_DEFAULT),
        'first_name' => $firstName,
        'last_name' => $lastName,
        'terms_accepted_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO memberships (user_id, plan_key, status, created_at, updated_at)
         VALUES (:user_id, :plan_key, :status, :created_at, :updated_at)'
    )->execute(['user_id' => $id, 'plan_key' => 'free', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $storageKey = $storage->createForUser($publicId);
    $quota = 1073741824;
    $pdo->prepare(
        'INSERT INTO storage_accounts (user_id, storage_key, quota_bytes, used_bytes, created_at, updated_at)
         VALUES (:user_id, :storage_key, :quota_bytes, :used_bytes, :created_at, :updated_at)'
    )->execute([
        'user_id' => $id,
        'storage_key' => $storageKey,
        'quota_bytes' => $quota,
        'used_bytes' => StorageProvisioner::SYSTEM_FILES_BYTES,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $pdo->prepare(
        'INSERT INTO storage_drives
         (owner_user_id, drive_number, title, drive_identifier, storage_key, quota_bytes, used_bytes, created_at, updated_at)
         VALUES (:owner_user_id, 1, :title, :drive_identifier, :storage_key, :quota_bytes, :used_bytes, :created_at, :updated_at)'
    )->execute([
        'owner_user_id' => $id,
        'title' => 'My Drive',
        'drive_identifier' => 'USD-' . $publicId . '-001',
        'storage_key' => $storageKey,
        'quota_bytes' => $quota,
        'used_bytes' => StorageProvisioner::SYSTEM_FILES_BYTES,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $driveId = (int) $pdo->lastInsertId();
    $driveFolder = $pdo->prepare(
        'INSERT INTO storage_drive_folders (drive_id, folder_name, created_at)
         VALUES (:drive_id, :folder_name, :created_at)'
    );
    foreach (StorageProvisioner::DEFAULT_FOLDERS as $folderName) {
        $driveFolder->execute(['drive_id' => $driveId, 'folder_name' => $folderName, 'created_at' => $now]);
    }

    return ['id' => $id, 'email' => $email];
};
$teamInvitee = $teamTestUser('team.member@example.com', 'Team', 'Member');
$teamOutsider = $teamTestUser('other.team@example.com', 'Other', 'Team');
assertTrue(
    $teamService->navigationSummary((int) $user['id']) === ['memberCount' => 0, 'seatLimit' => 1, 'showTeam' => true],
    'A paid Host Member must see their included team seats.'
);
$teamService->createTeam((int) $user['id']);
$teamService->invite((int) $user['id'], $teamInvitee['email']);
assertTrue(
    $teamService->sendInvitationEmail((int) $user['id'], $teamInvitee['email']) === 'email not set up',
    'Invitation emails must report, not throw, when Resend is not configured.'
);
$teamInvitationId = (int) $pdo->query(
    "SELECT id FROM team_invitations WHERE email = 'team.member@example.com'"
)->fetchColumn();
$incomingInvitations = $teamService->summaryForUser((int) $teamInvitee['id'])['incomingInvitations'];
assertTrue(count($incomingInvitations) === 1, 'Invitations must be visible only to the account matching the invited email.');
$wrongInviteeRejected = false;
try {
    $teamService->acceptInvitation((int) $teamOutsider['id'], $teamInvitationId);
} catch (InvalidArgumentException) {
    $wrongInviteeRejected = true;
}
assertTrue($wrongInviteeRejected, 'An invitation must not be accepted by a different account.');
$teamService->acceptInvitation((int) $teamInvitee['id'], $teamInvitationId);
assertTrue(
    $teamService->sameTeam((int) $user['id'], (int) $teamInvitee['id'])
        && !$teamService->sameTeam((int) $user['id'], (int) $teamOutsider['id']),
    'Accepted members must share a team while unrelated accounts remain isolated.'
);
$calendarService->updateTeamAccess((int) $user['id'], $personalCalendarId, [(int) $teamInvitee['id']]);
$sharedPersonalCalendar = $calendarService->calendarForUser((int) $teamInvitee['id'], $personalCalendarId);
assertTrue(
    $sharedPersonalCalendar !== null && !$sharedPersonalCalendar['can_edit'] && !$sharedPersonalCalendar['is_team'],
    'Calendar Team Access must expose checked calendars to team members as read-only.'
);
$unrelatedShareRejected = false;
try {
    $calendarService->updateTeamAccess((int) $user['id'], $personalCalendarId, [(int) $teamOutsider['id']]);
} catch (InvalidArgumentException) {
    $unrelatedShareRejected = true;
}
assertTrue($unrelatedShareRejected, 'Calendar access must not be shared with users outside the current team.');
$teamCalendarId = (int) $pdo->query(
    'SELECT id FROM user_calendars WHERE team_id = (SELECT id FROM teams WHERE host_user_id = ' . (int) $user['id'] . ')'
)->fetchColumn();
$hostTeamCalendar = $calendarService->calendarForUser((int) $user['id'], $teamCalendarId);
$memberTeamCalendar = $calendarService->calendarForUser((int) $teamInvitee['id'], $teamCalendarId);
$teamCalendarCopyPath = $storage->filePathForUser(
    'UCSD-' . $user['user_id'] . '-001',
    'System',
    'calendar-' . $teamCalendarId . '.json'
);
assertTrue(
    $hostTeamCalendar !== null && $hostTeamCalendar['can_edit']
        && $memberTeamCalendar !== null && !$memberTeamCalendar['can_edit']
        && $hostTeamCalendar['is_team'] && file_exists($teamCalendarCopyPath),
    'Team members must see a shared calendar as read-only, while its Host can edit and the copy lives in shared Storage.'
);
$teamInviteeDrives = $driveService->drivesForUser((int) $teamInvitee['id']);
assertTrue(
    $teamInviteeDrives === [],
    'Team Members must not get independent storage or unassigned access to Host drives.'
);
$readDriveId = $createdDriveIds[0];
$writeDriveId = $createdDriveIds[1];
$driveService->setDriveAccess((int) $user['id'], $readDriveId, (int) $teamInvitee['id'], 'read');
$driveService->setDriveAccess((int) $user['id'], $writeDriveId, (int) $teamInvitee['id'], 'write');
$teamInviteeDrives = $driveService->drivesForUser((int) $teamInvitee['id']);
$readDrive = $driveService->driveForUser((int) $teamInvitee['id'], $readDriveId);
$writeDrive = $driveService->driveForUser((int) $teamInvitee['id'], $writeDriveId);
assertTrue(
    count($teamInviteeDrives) === 2
        && count(array_filter($teamInviteeDrives, static fn (array $drive): bool => $drive['is_shared'])) === 2
        && $readDrive['access_permission'] === 'read'
        && !$driveService->canWriteDrive($readDrive)
        && $writeDrive['access_permission'] === 'write'
        && $driveService->canWriteDrive($writeDrive),
    'Hosts must grant per-drive read or write access, with write access reflected in authorization.'
);
$_GET = ['drive_id' => (string) $readDriveId];
ob_start();
(new App\Http\Controllers\StorageController())->index();
$hostStorageHtml = (string) ob_get_clean();
assertTrue(
    str_contains($hostStorageHtml, 'Team Access') && str_contains($hostStorageHtml, 'action="/storage/drives/access"')
        && str_contains($hostStorageHtml, 'Read only')
        && str_contains($hostStorageHtml, 'Can edit'),
    'Host Members must be able to manage read-only and edit access from Storage.'
);
$_GET = [];
$unassignedDriveRejected = false;
try {
    $driveService->driveForUser((int) $teamInvitee['id'], (int) $createdDriveIds[2]);
} catch (InvalidArgumentException) {
    $unassignedDriveRejected = true;
}
$teamMemberCannotSplitDrive = false;
try {
    $driveService->createDrive((int) $teamInvitee['id'], $writeDriveId, 1);
} catch (InvalidArgumentException) {
    $teamMemberCannotSplitDrive = true;
}
$teamMemberCannotRenameDrive = false;
try {
    $driveService->renameDrive((int) $teamInvitee['id'], $writeDriveId, 'Not owned');
} catch (InvalidArgumentException) {
    $teamMemberCannotRenameDrive = true;
}
assertTrue(
    $unassignedDriveRejected && $teamMemberCannotSplitDrive && $teamMemberCannotRenameDrive,
    'Team Members cannot access unassigned drives or manage Host-owned drives.'
);
$unrelatedDriveGrantRejected = false;
try {
    $driveService->setDriveAccess((int) $user['id'], $readDriveId, (int) $teamOutsider['id'], 'read');
} catch (InvalidArgumentException) {
    $unrelatedDriveGrantRejected = true;
}
assertTrue($unrelatedDriveGrantRejected, 'Hosts cannot grant storage access to accounts outside their team.');
$teamSummary = $teamService->summaryForUser((int) $user['id']);
assertTrue($teamSummary['memberCount'] === 1 && $teamSummary['seatLimit'] === 1, 'Team counts must reflect joined members and the host plan limit.');
$originalTeamRosterRequestUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/team';
ob_start();
(new App\Http\Controllers\TeamController())->index();
$teamRosterHtml = (string) ob_get_clean();
assertTrue(
    str_contains($teamRosterHtml, '<ul class="module-pane-team-members"')
        && str_contains($teamRosterHtml, 'Team Member')
        && str_contains($teamRosterHtml, '<span class="module-pane-count">(1/1)</span>'),
    'The Team pane must list accepted members beneath the seat count.'
);
if ($originalTeamRosterRequestUri === null) {
    unset($_SERVER['REQUEST_URI']);
} else {
    $_SERVER['REQUEST_URI'] = $originalTeamRosterRequestUri;
}
$pdo->prepare('UPDATE memberships SET plan_key = :plan_key WHERE user_id = :user_id')
    ->execute(['plan_key' => 'free', 'user_id' => $user['id']]);
$suspendedTeam = $teamService->summaryForUser((int) $teamInvitee['id']);
assertTrue(
    !$suspendedTeam['teamActive']
        && $teamService->activeTeamHostIdForUser((int) $teamInvitee['id']) === null
        && $teamService->sameTeam((int) $user['id'], (int) $teamInvitee['id']) === false
        && $suspendedTeam['members'] !== [],
    'An inactive host plan must suspend shared features while retaining team membership records.'
);
assertTrue(
    $driveService->drivesForUser((int) $teamInvitee['id']) === [],
    'Suspended Team Members must not access Host drives or receive independent storage.'
);
$pdo->prepare('UPDATE memberships SET plan_key = :plan_key WHERE user_id = :user_id')
    ->execute(['plan_key' => 'team-test', 'user_id' => $user['id']]);
$nonHostInviteRejected = false;
try {
    $teamService->invite((int) $teamInvitee['id'], 'new.member@example.com');
} catch (InvalidArgumentException) {
    $nonHostInviteRejected = true;
}
assertTrue($nonHostInviteRejected, 'Only Team Hosts may invite members.');
$fullTeamInviteRejected = false;
try {
    $teamService->invite((int) $user['id'], 'another.member@example.com');
} catch (InvalidArgumentException) {
    $fullTeamInviteRejected = true;
}
assertTrue($fullTeamInviteRejected, 'Hosts must not invite members beyond the available seats.');
$pdo->prepare('UPDATE memberships SET plan_key = :plan_key WHERE user_id = :user_id')
    ->execute(['plan_key' => 'team-test', 'user_id' => $teamOutsider['id']]);
$teamService->createTeam((int) $teamOutsider['id']);
$phoneInvitee = $teamTestUser('sms.invitee@example.com', 'SMS', 'Invitee');
$phoneToken = $teamService->createPhoneInvitation((int) $teamOutsider['id'], '+14155550124');
$phoneInvitation = $pdo->query(
    "SELECT token_hash, accepted_at FROM team_phone_invitations WHERE phone = '+14155550124'"
)->fetch();
assertTrue(
    $phoneInvitation !== false && $phoneInvitation['accepted_at'] === null
        && hash_equals($phoneInvitation['token_hash'], hash('sha256', $phoneToken)),
    'Phone invitations must store a hash of the single-use token and start pending.'
);
$teamService->acceptPhoneInvitation((int) $phoneInvitee['id'], $phoneToken);
assertTrue(
    $teamService->sameTeam((int) $teamOutsider['id'], (int) $phoneInvitee['id']),
    'A valid phone invitation token must add its recipient to the host team.'
);
$phoneTokenReuseRejected = false;
try {
    $teamService->acceptPhoneInvitation((int) $teamInvitee['id'], $phoneToken);
} catch (InvalidArgumentException) {
    $phoneTokenReuseRejected = true;
}
assertTrue($phoneTokenReuseRejected, 'A phone invitation token must only be accepted once.');
// ---- Team invitation links (TeamInvitationService) ----------------------------------------------
$previousAppUrl = getenv('APP_URL');
putenv('APP_URL=https://www.onsloai.com');
$invites = new App\Services\TeamInvitationService($pdo);
$pdo->prepare(
    'INSERT INTO membership_plans
     (plan_key, display_name, price_cents, billing_interval, storage_quota_bytes, ai_budget_cents, team_seats, enabled, updated_at)
     VALUES (:plan_key, :display_name, :price_cents, :billing_interval, :storage_quota_bytes, :ai_budget_cents, :team_seats, :enabled, :updated_at)'
)->execute([
    'plan_key' => 'link-test', 'display_name' => 'Link Test', 'price_cents' => 4999, 'billing_interval' => 'month',
    'storage_quota_bytes' => 1073741824, 'ai_budget_cents' => 300, 'team_seats' => 2, 'enabled' => 1, 'updated_at' => gmdate('Y-m-d H:i:s'),
]);
$linkHost = $teamTestUser('link.host@example.com', 'Lina', 'Host');
$pdo->prepare('UPDATE memberships SET plan_key = :plan_key WHERE user_id = :user_id')->execute(['plan_key' => 'link-test', 'user_id' => $linkHost['id']]);
$teamService->createTeam((int) $linkHost['id']);
$linkOther = $teamTestUser('link.other@example.com', 'Wrong', 'Person');
$expectFailure = static function (callable $action, string $needle, string $message): void {
    try {
        $action();
    } catch (InvalidArgumentException $exception) {
        assertTrue($needle === '' || str_contains($exception->getMessage(), $needle), $message . ' (got: ' . $exception->getMessage() . ')');

        return;
    }
    throw new RuntimeException($message . ' (no error was raised)');
};
$tokenFromUrl = static fn (string $url): string => substr($url, strlen('https://www.onsloai.com/team/invitations/accept/'));

$first = $invites->create((int) $linkHost['id'], (int) $linkHost['id'], 'Link.Invitee@Example.com');
assertTrue(
    preg_match('#\Ahttps://www\.onsloai\.com/team/invitations/accept/[a-f0-9]{64}\z#', $first['url']) === 1,
    'Invitation links must use APP_URL and /team/invitations/accept/<64-character token>.'
);
assertTrue($first['emailStatus'] === 'email not set up', 'Invitation emails must report, not throw, when Resend is not configured.');
$firstToken = $tokenFromUrl($first['url']);
$storedInvite = $pdo->query('SELECT * FROM team_invitations WHERE id = ' . (int) $first['id'])->fetch();
assertTrue(
    $storedInvite['email'] === 'link.invitee@example.com' && hash_equals((string) $storedInvite['token_hash'], hash('sha256', $firstToken))
        && !str_contains(implode('|', array_map('strval', $storedInvite)), $firstToken),
    'Only the SHA-256 hash of an invitation token may be stored, never the token itself.'
);
assertTrue(
    abs(strtotime($storedInvite['expires_at'] . ' UTC') - (time() + 7 * 86400)) < 60 && (int) $storedInvite['send_count'] === 1,
    'Invitation links must expire after seven days.'
);
$second = $invites->create((int) $linkHost['id'], (int) $linkHost['id'], 'link.second@example.com');
assertTrue($tokenFromUrl($second['url']) !== $firstToken, 'Every invitation must have its own token.');
$expectFailure(fn () => $invites->create((int) $linkHost['id'], (int) $linkHost['id'], 'link.invitee@example.com'), 'already pending', 'A second invitation to the same email must be refused.');
assertTrue(
    $teamService->seatSummary((int) $linkHost['id']) === ['limit' => 2, 'occupied' => 0, 'reserved' => 2, 'available' => 0],
    'Pending invitations must reserve seats without counting as members.'
);
$expectFailure(fn () => $invites->create((int) $linkHost['id'], (int) $linkHost['id'], 'link.third@example.com'), 'member limit', 'Hosts must not invite beyond their seats.');
$expectFailure(fn () => $invites->create((int) $linkOther['id'], (int) $linkOther['id'], 'someone@example.com'), '', 'Free Members must not send invitations.');

$found = $invites->lookup($firstToken);
assertTrue(
    $found['status'] === 'pending' && $found['host_name'] === 'Lina Host' && $found['masked_email'] === 'l******@example.com',
    'A valid link must show the Host and a masked invited email.'
);
assertTrue($invites->lookup(str_repeat('a', 64))['status'] === 'invalid' && $invites->lookup('not-a-token')['status'] === 'invalid', 'Unknown or malformed tokens must be invalid.');
$expectFailure(fn () => $invites->acceptByToken((int) $linkOther['id'], $firstToken), 'l******@example.com', 'A link must only be accepted by the account with the invited email.');

// Resend: one-minute cooldown, then a new token that replaces the old link.
$expectFailure(fn () => $invites->resend((int) $linkHost['id'], (int) $linkHost['id'], $first['id']), 'just sent', 'Resending must wait a minute between emails.');
$pdo->exec("UPDATE team_invitations SET last_sent_at = '" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id = " . (int) $first['id']);
$resent = $invites->resend((int) $linkHost['id'], (int) $linkHost['id'], $first['id']);
$resentToken = $tokenFromUrl($resent['url']);
assertTrue(
    $resentToken !== $firstToken && $invites->lookup($firstToken)['status'] === 'invalid' && $invites->lookup($resentToken)['status'] === 'pending',
    'Resending must issue a new link and disable the previous one.'
);

// Expiry: the link stops working and the seat is released; resending revives it.
$pdo->exec("UPDATE team_invitations SET expires_at = '" . gmdate('Y-m-d H:i:s', time() - 5) . "', last_sent_at = '" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id = " . (int) $first['id']);
assertTrue($invites->lookup($resentToken)['status'] === 'expired', 'Links must expire.');
$expectFailure(fn () => $invites->acceptByToken((int) $linkOther['id'], $resentToken), 'expired', 'Expired links must not be accepted.');
assertTrue($teamService->seatSummary((int) $linkHost['id'])['reserved'] === 1, 'Expired invitations must not hold a seat.');
$expectFailure(fn () => $teamService->acceptInvitation((int) $linkOther['id'], $first['id']), '', 'Expired invitations must not be accepted from the Team page either.');
$revived = $invites->resend((int) $linkHost['id'], (int) $linkHost['id'], $first['id']);
$revivedToken = $tokenFromUrl($revived['url']);
assertTrue($invites->lookup($revivedToken)['status'] === 'pending', 'Resending an expired invitation must give it a fresh seven days.');

// The invitee registers later (email not yet verified) and accepts through the link.
$linkInvitee = $teamTestUser('link.invitee@example.com', 'Ivy', 'Invitee');
$pdo->exec('UPDATE users SET email_verified_at = NULL WHERE id = ' . (int) $linkInvitee['id']);
$invites->acceptByToken((int) $linkInvitee['id'], $revivedToken);
$joined = $teamService->membership((int) $linkInvitee['id']);
assertTrue(
    $joined !== null && $joined['host_user_id'] === (int) $linkHost['id'] && $joined['role_key'] === 'member'
        && $joined['member_role'] === 'member' && $joined['status'] === 'active'
        && $teamService->sameTeam((int) $linkHost['id'], (int) $linkInvitee['id']),
    'Accepting must add an active Team Member to the inviting Host\'s team.'
);
assertTrue(
    $pdo->query('SELECT email_verified_at FROM users WHERE id = ' . (int) $linkInvitee['id'])->fetchColumn() !== null,
    'Accepting through the emailed link must verify the invitee\'s email address.'
);
assertTrue(
    (int) $pdo->query('SELECT COUNT(*) FROM team_invitations WHERE id = ' . (int) $first['id'])->fetchColumn() === 0
        && (int) $pdo->query("SELECT COUNT(*) FROM team_invitation_acceptances WHERE token_hash = '" . hash('sha256', $revivedToken) . "' AND accepted_by = " . (int) $linkInvitee['id'])->fetchColumn() === 1,
    'Accepted invitations must be recorded as accepted.'
);
assertTrue($invites->lookup($revivedToken)['status'] === 'accepted', 'A used link must show as already accepted.');
$expectFailure(fn () => $invites->acceptByToken((int) $linkInvitee['id'], $revivedToken), 'already been accepted', 'A link must only be accepted once.');
$expectFailure(fn () => $invites->create((int) $linkHost['id'], (int) $linkHost['id'], 'link.invitee@example.com'), 'already belongs to a team', 'Members must not be invited twice.');
assertTrue(
    $teamService->seatSummary((int) $linkHost['id']) === ['limit' => 2, 'occupied' => 1, 'reserved' => 1, 'available' => 0],
    'Accepted members occupy seats and pending invitations still reserve theirs.'
);

// Seats are checked again at acceptance (e.g. after a downgrade), and a member already on a team can't join another.
$linkSecond = $teamTestUser('link.second@example.com', 'Sam', 'Second');
$secondToken = $tokenFromUrl($second['url']);
$pdo->exec("UPDATE membership_plans SET team_seats = 1 WHERE plan_key = 'link-test'");
$expectFailure(fn () => $invites->acceptByToken((int) $linkSecond['id'], $secondToken), 'no available seats', 'Acceptance must check available seats.');
$pdo->exec("UPDATE membership_plans SET team_seats = 2 WHERE plan_key = 'link-test'");
$pdo->prepare('INSERT INTO team_members (team_id, user_id, role_key, joined_at) VALUES ((SELECT id FROM teams WHERE host_user_id = :host), :user, :role, :now)')
    ->execute(['host' => $teamOutsider['id'], 'user' => $linkSecond['id'], 'role' => 'member', 'now' => gmdate('Y-m-d H:i:s')]);
$expectFailure(fn () => $invites->acceptByToken((int) $linkSecond['id'], $secondToken), 'another team', 'A member of another team must not accept a second membership.');
$pdo->exec('DELETE FROM team_members WHERE user_id = ' . (int) $linkSecond['id']);

// Resends are rate limited per invitation.
for ($i = 0; $i < 3; $i++) {
    $pdo->exec("UPDATE team_invitations SET last_sent_at = '" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id = " . (int) $second['id']);
    $invites->resend((int) $linkHost['id'], (int) $linkHost['id'], $second['id']);
}
$pdo->exec("UPDATE team_invitations SET last_sent_at = '" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id = " . (int) $second['id']);
$expectFailure(fn () => $invites->resend((int) $linkHost['id'], (int) $linkHost['id'], $second['id']), 'several times', 'Resending must be rate limited.');
$expectFailure(fn () => $invites->resend((int) $linkOther['id'], (int) $linkOther['id'], $second['id']), '', 'Only the inviting team may resend an invitation.');

// Cancelling disables the link.
$latestSecondHash = (string) $pdo->query('SELECT token_hash FROM team_invitations WHERE id = ' . (int) $second['id'])->fetchColumn();
assertTrue(!$teamService->cancelInvitation((int) $linkOther['id'], $second['id']), 'Other accounts must not cancel an invitation.');
assertTrue($teamService->cancelInvitation((int) $linkHost['id'], $second['id']), 'Hosts must be able to cancel invitations.');
assertTrue(
    (int) $pdo->query("SELECT COUNT(*) FROM team_invitations WHERE token_hash = '" . $latestSecondHash . "'")->fetchColumn() === 0
        && $teamService->seatSummary((int) $linkHost['id'])['available'] === 1,
    'Cancelling must remove the link and release its seat.'
);

// The ONSLO-branded email.
$renderedEmail = App\Services\TeamInvitationService::renderEmail('Lina <Host>', 'ivy@example.com', 'https://www.onsloai.com/team/invitations/accept/' . str_repeat('b', 64), 'January 1, 2027');
assertTrue(
    str_contains($renderedEmail['html'], '>Accept Invitation</a>') && str_contains($renderedEmail['html'], 'https://www.onsloai.com/team/invitations/accept/' . str_repeat('b', 64))
        && str_contains($renderedEmail['html'], 'Lina &lt;Host&gt;') && !str_contains($renderedEmail['html'], 'Lina <Host>')
        && str_contains($renderedEmail['html'], 'ONSLO') && str_contains($renderedEmail['text'], str_repeat('b', 64)),
    'The invitation email must be ONSLO-branded, escape names and include the Accept Invitation button and URL.'
);

// The public acceptance page, for a guest.
$savedSession = $_SESSION;
unset($_SESSION['user_id'], $_SESSION['pending_team_invite']);
$fresh = $invites->create((int) $linkHost['id'], (int) $linkHost['id'], 'link.guest@example.com');
$freshToken = $tokenFromUrl($fresh['url']);
ob_start();
(new App\Http\Controllers\TeamController())->showInvitationLink($freshToken);
$invitePage = (string) ob_get_clean();
assertTrue(
    str_contains($invitePage, 'Join Lina Host') && str_contains($invitePage, 'Create account and accept') && !str_contains($invitePage, 'link.guest@example.com')
        && ($_SESSION['pending_team_invite'] ?? null) === $freshToken,
    'Guests opening a link must see the invitation, a masked email and a way to register.'
);
ob_start();
(new App\Http\Controllers\TeamController())->showInvitationLink(str_repeat('c', 64));
$invalidPage = (string) ob_get_clean();
assertTrue(str_contains($invalidPage, 'Invitation not found') && http_response_code() === 404, 'Unknown links must show a not-found page.');
$_SESSION = $savedSession;

$pdo->prepare('DELETE FROM users WHERE id IN (:a, :b, :c, :d)')->execute(['a' => $linkHost['id'], 'b' => $linkOther['id'], 'c' => $linkInvitee['id'], 'd' => $linkSecond['id']]);
$pdo->exec("DELETE FROM membership_plans WHERE plan_key = 'link-test'");
if ($previousAppUrl === false) {
    putenv('APP_URL');
} else {
    putenv('APP_URL=' . $previousAppUrl);
}
// ------------------------------------------------------------------------------------------------
$_GET = [];
ob_start();
(new App\Http\Controllers\TeamController())->index();
$teamHtml = (string) ob_get_clean();
assertTrue(
    str_contains($teamHtml, 'Team members') && str_contains($teamHtml, 'Host Member')
        && str_contains($teamHtml, 'team.member@example.com') && str_contains($teamHtml, 'user-avatar'),
    'The Team page must list members with distinct avatar icons and identify the Host Member.'
);
ob_start();
(new App\Http\Controllers\MessengerController())->compose();
$composeHtml = (string) ob_get_clean();
assertTrue(
    str_contains($composeHtml, 'Team members') && str_contains($composeHtml, 'Team Member')
        && str_contains($composeHtml, 'team.member@example.com') && str_contains($composeHtml, 'icon-tile-xs'),
    'Message composition must show icon-marked contacts from the current team.'
);
$pdo->prepare('DELETE FROM users WHERE id IN (:invitee_id, :outsider_id, :phone_invitee_id)')->execute([
    'invitee_id' => $teamInvitee['id'],
    'outsider_id' => $teamOutsider['id'],
    'phone_invitee_id' => $phoneInvitee['id'],
]);

$pdo->prepare(
    'INSERT INTO messages (sender_user_id, recipient_user_id, subject, body, is_priority, read_at, created_at)
     VALUES (:sender, :recipient, :subject, :body, :priority, :read_at, :created_at)'
)->execute(['sender' => $user['id'], 'recipient' => $user['id'], 'subject' => 'Hello', 'body' => 'Fixture', 'priority' => 1, 'read_at' => null, 'created_at' => gmdate('Y-m-d H:i:s')]);
$navigationData = $navigationService->forUser($user);
assertTrue(
    $navigationData['messageCounts'] === ['new' => 1, 'read' => 0, 'priority' => 1, 'sent' => 1, 'trash' => 0],
    'Messenger counts must reflect unread, read, and priority messages.'
);
assertTrue(
    $navigationData['driveLabel'] === 'USD-' . $user['user_id'] . '-001' && isset($navigationData['items']['developer']),
    'The sidebar must label the storage drive and list Developer once installed.'
);
ob_start();
(new App\Http\Controllers\DashboardController())->index();
$dashboardHtml = (string) ob_get_clean();
assertTrue(
    !str_contains($dashboardHtml, 'AI budget') && !str_contains($dashboardHtml, 'spent_cents') && str_contains($dashboardHtml, 'User ID')
        && str_contains($dashboardHtml, 'Storage'),
    'The user dashboard must show storage and the User ID, and never AI cost.'
);
assertTrue(
    str_contains($dashboardHtml, 'Weather') && str_contains($dashboardHtml, 'Messages')
        && str_contains($dashboardHtml, 'Notifications') && str_contains($dashboardHtml, 'Support'),
    'The dashboard must render its core widgets.'
);
preg_match('/<nav class="sidebar-nav">(.*?)<\/nav>/s', $dashboardHtml, $sidebarMatch);
$sidebarHtml = $sidebarMatch[1] ?? '';
$sidebarItems = array_map(
    static fn (string $label): bool => str_contains($sidebarHtml, 'title="' . $label . '"'),
    ['Assistant', 'Messenger', 'Calander', 'Contacts', 'Apps', 'AppZone', 'Storage', 'Upgrade', 'Help', 'Settings']
);
assertTrue(
    $sidebarHtml !== ''
        && !in_array(false, $sidebarItems, true)
        && substr_count($sidebarHtml, 'class="nav-link') === 8
        && str_contains($sidebarHtml, 'class="sidebar-upgrade-button') && preg_match_all('/class="sidebar-icon-link[ "]/', $sidebarHtml) === 3 && str_contains($sidebarHtml, 'title="Account"')
        && preg_match('/title="Team [0-9]+\/[0-9]+"/', $sidebarHtml) === 1
        && !str_contains($sidebarHtml, 'data-nav-group')
        && !str_contains($sidebarHtml, 'data-nav-tree')
        && str_contains($dashboardHtml, 'class="sidebar-search"'),
    'Paid Hosts must see the Team link alongside the fixed, non-expandable workspace destinations.'
);
assertTrue(
    str_contains($dashboardHtml, '<aside class="module-pane ')
        && str_contains($dashboardHtml, '<h2>Assistant</h2>')
        && str_contains($dashboardHtml, 'data-module-pane-toggle')
        && str_contains($dashboardHtml, 'data-main-pane-toggle')
        && str_contains($dashboardHtml, 'data-pane-key="module"'),
    'The workspace must render a titled module pane with minimize and resize controls for all three windows.'
);
$_GET = ['view' => 'sent'];
ob_start();
(new App\Http\Controllers\MessengerController())->index();
$sentMailboxHtml = (string) ob_get_clean();
assertTrue(
    str_contains($sentMailboxHtml, 'Sent messages') && str_contains($sentMailboxHtml, 'Trash')
        && str_contains($sentMailboxHtml, 'Empty trash') === false,
    'Messenger must render the Sent mailbox and its Trash folder without showing Empty trash when Trash is not open.'
);
$savedWidgets = [
    ['id' => 'support', 'size' => 'wide'],
    ['id' => 'notifications', 'size' => 'small'],
    ['id' => 'messages', 'size' => 'small'],
    ['id' => 'files', 'size' => 'small'],
    ['id' => 'clock', 'size' => 'small'],
    ['id' => 'weather', 'size' => 'small'],
    ['id' => 'overview', 'size' => 'full'],
];
$_POST = [
    '_token' => App\Support\Csrf::token(),
    'layout_json' => json_encode(['widgets' => $savedWidgets], JSON_THROW_ON_ERROR),
];
http_response_code(200);
ob_start();
(new App\Http\Controllers\DashboardController())->saveLayout();
ob_end_clean();
$savedLayout = json_decode((string) $pdo->query('SELECT layout_json FROM dashboard_layouts WHERE user_id = ' . (int) $user['id'])->fetchColumn(), true);
assertTrue(
    http_response_code() === 204 && $savedLayout['widgets'][0]['id'] === 'support',
    'Dashboard widget order and size must persist per user.'
);
ob_start();
(new App\Http\Controllers\SettingsController())->index();
$settingsHtml = (string) ob_get_clean();
assertTrue(str_contains($settingsHtml, 'Weather location') && str_contains($settingsHtml, 'Clock format'), 'Workspace preferences must render.');
$_GET = [];
ob_start();
(new App\Http\Controllers\StorageController())->index();
$storageHtml = (string) ob_get_clean();
assertTrue(str_contains($storageHtml, 'Storage Drive') && str_contains($storageHtml, 'Documents'), 'Storage must display the user’s provisioned folders.');

// Dashboard: any subset of widgets, renamed titles, and the version 1 → 2 upgrade.
$_POST = [
    '_token' => App\Support\Csrf::token(),
    'layout_json' => json_encode(['widgets' => [
        ['id' => 'notify', 'size' => 'small', 'title' => 'My inbox'],
        ['id' => 'clock', 'size' => 'small', 'title' => 'Clock'],
    ]], JSON_THROW_ON_ERROR),
];
http_response_code(200);
ob_start();
(new App\Http\Controllers\DashboardController())->saveLayout();
ob_end_clean();
$savedLayout = json_decode((string) $pdo->query('SELECT layout_json FROM dashboard_layouts WHERE user_id = ' . (int) $user['id'])->fetchColumn(), true);
assertTrue(
    http_response_code() === 204 && $savedLayout['version'] === 3 && count($savedLayout['widgets']) === 2
        && $savedLayout['widgets'][0]['title'] === 'My inbox' && $savedLayout['widgets'][1]['title'] === '',
    'Dashboards must save any set of widgets with renamed titles; a default title is stored as blank.'
);
$_POST['layout_json'] = json_encode(['widgets' => [['id' => 'clock', 'size' => 'small', 'title' => str_repeat('x', 41)]]], JSON_THROW_ON_ERROR);
http_response_code(200);
ob_start();
(new App\Http\Controllers\DashboardController())->saveLayout();
ob_end_clean();
assertTrue(http_response_code() === 422, 'Widget titles longer than 40 characters must be rejected.');
$pdo->exec("UPDATE dashboard_layouts SET layout_json = '{\"widgets\":[{\"id\":\"overview\",\"size\":\"wide\"},{\"id\":\"weather\",\"size\":\"small\"},{\"id\":\"clock\",\"size\":\"small\"}]}' WHERE user_id = " . (int) $user['id']);
$_POST = [];
http_response_code(200);
ob_start();
(new App\Http\Controllers\DashboardController())->index();
$dashboardHtml = (string) ob_get_clean();
preg_match('/data-layout="([^"]*)"/', $dashboardHtml, $layoutMatch);
$shownLayout = json_decode(html_entity_decode($layoutMatch[1] ?? '[]'), true);
assertTrue(
    array_column($shownLayout, 'id') === ['welcome', 'overview', 'notify', 'clock', 'weather'],
    'Older dashboards must gain Notify where Weather was (Weather moves to the end) and the Welcome widget on top.'
);
assertTrue(
    str_contains($dashboardHtml, 'workspace-search') && str_contains($dashboardHtml, 'Your apps')
        && str_contains($dashboardHtml, 'data-widget-gallery') && str_contains($dashboardHtml, 'Add a page'),
    'The dashboard must show the search bar and the Apps, Widgets and Pages menus.'
);

// Pages: create, save, duplicate, delete; content is checked per type.
$pageService = new App\Services\WorkspacePageService($pdo);
$docId = $pageService->create((int) $user['id'], 'doc');
$sheetId = $pageService->create((int) $user['id'], 'sheet');
$calendarId = $pageService->create((int) $user['id'], 'calendar');
assertTrue($docId !== null && $sheetId !== null && $calendarId !== null, 'Docs, spreadsheets and calendars must be creatable as pages.');
assertTrue($pageService->create((int) $user['id'], 'video') === null, 'Unknown page types must be refused.');
assertTrue($pageService->save((int) $user['id'], $sheetId, 'Budget', '{"cells":{"A1":"10","B2":"=SUM(A1:A3)"}}') === null, 'Spreadsheet cells must save.');
assertTrue($pageService->save((int) $user['id'], $sheetId, 'Budget', '{"cells":{"Z99":"1"}}') !== null, 'Cells outside the grid must be refused.');
assertTrue($pageService->save((int) $user['id'], $calendarId, 'Team', '{"events":{"2026-11-23":["Standup"]}}') === null, 'Calendar page events must save.');
assertTrue($pageService->save((int) $user['id'], $calendarId, 'Team', '{"events":{"2026-02-30":["Nope"]}}') !== null, 'Impossible dates must be refused.');
$copyId = $pageService->duplicate((int) $user['id'], $sheetId);
$copy = $copyId === null ? null : $pageService->find((int) $user['id'], $copyId);
assertTrue($copy !== null && $copy['title'] === 'Budget (copy)' && str_contains($copy['content'], '=SUM(A1:A3)'), 'Duplicating a page must copy its content.');
assertTrue($pageService->delete((int) $user['id'], $copyId) && $pageService->find((int) $user['id'], $copyId) === null, 'Pages must be deletable.');
assertTrue(!$pageService->delete((int) $user['id'] + 999, $docId), 'Users must not delete pages that are not theirs.');
assertTrue(count($pageService->listForUser((int) $user['id'])) === 3, 'The Pages list must show the user’s pages.');

// Windows: Note and Page windows save with their text; bad ones are refused.
$_POST = [
    '_token' => App\Support\Csrf::token(),
    'layout_json' => json_encode(['widgets' => [
        ['id' => 'welcome', 'size' => 'full', 'title' => 'Hello'],
        ['id' => 'window-0a1b2c3d', 'size' => 'small', 'title' => 'Ideas', 'kind' => 'note', 'note' => 'Ship Pages'],
        ['id' => 'window-0a1b2c3e', 'size' => 'wide', 'title' => 'Budget', 'kind' => 'page', 'page_id' => $sheetId],
    ]], JSON_THROW_ON_ERROR),
];
http_response_code(200);
ob_start();
(new App\Http\Controllers\DashboardController())->saveLayout();
ob_end_clean();
$savedLayout = json_decode((string) $pdo->query('SELECT layout_json FROM dashboard_layouts WHERE user_id = ' . (int) $user['id'])->fetchColumn(), true);
assertTrue(
    http_response_code() === 204 && $savedLayout['widgets'][1]['note'] === 'Ship Pages' && $savedLayout['widgets'][2]['page_id'] === $sheetId,
    'Note and Page windows must save with their contents.'
);
$_POST['layout_json'] = json_encode(['widgets' => [['id' => 'window-zzzz', 'size' => 'small', 'title' => 'X', 'kind' => 'note', 'note' => '']]], JSON_THROW_ON_ERROR);
http_response_code(200);
ob_start();
(new App\Http\Controllers\DashboardController())->saveLayout();
ob_end_clean();
assertTrue(http_response_code() === 422, 'Malformed window ids must be refused.');
$_POST = [];
ob_start();
(new App\Http\Controllers\DashboardController())->index();
$dashboardHtml = (string) ob_get_clean();
assertTrue(
    str_contains($dashboardHtml, 'Ship Pages') && str_contains($dashboardHtml, 'Open spreadsheet') && str_contains($dashboardHtml, 'widget-welcome'),
    'The dashboard must show the Welcome widget, Note windows and Page windows.'
);

// Menu links: added, edited, moved and removed; unsafe addresses are refused.
$menu = new App\Services\NavigationService($pdo);
assertTrue($menu->saveMenuLink((int) $user['id'], null, 'Docs', 'docs.garwinai.com', 'globe', 'emerald') === null, 'Menu links must be addable.');
assertTrue($menu->saveMenuLink((int) $user['id'], null, 'Team', '/pages/view?id=1', 'users', 'purple') === null, 'Links to pages here must be addable.');
assertTrue($menu->saveMenuLink((int) $user['id'], null, 'Bad', 'javascript:alert(1)', 'link', 'sky') !== null, 'Script links must be refused.');
$links = $menu->menuLinks((int) $user['id']);
assertTrue(count($links) === 2 && $links[0]['url'] === 'https://docs.garwinai.com', 'Bare domains must become https links.');
assertTrue($menu->saveMenuLink((int) $user['id'], $links[0]['id'], 'Help docs', $links[0]['url'], 'help', 'sky') === null && $menu->menuLinks((int) $user['id'])[0]['label'] === 'Help docs', 'Menu links must be renamable.');
assertTrue($menu->moveMenuLink((int) $user['id'], $links[1]['id'], -1) && $menu->menuLinks((int) $user['id'])[0]['label'] === 'Team', 'Menu links must be reorderable.');
assertTrue($menu->deleteMenuLink((int) $user['id'], $links[1]['id']) && count($menu->menuLinks((int) $user['id'])) === 1, 'Menu links must be removable.');

// Apps: turning an app off hides it from the top bar until it is turned back on.
$appsNavigation = new App\Services\NavigationService($pdo);
assertTrue($appsNavigation->toggleActive((int) $user['id'], 'wordbase'), 'Apps must be deactivatable.');
assertTrue(!in_array('wordbase', $appsNavigation->forUser($user)['pins'], true), 'Deactivated apps must leave the top bar.');
assertTrue($appsNavigation->findApp((int) $user['id'], 'wordbase')['active'] === false, 'Deactivated apps must show as off.');
assertTrue($appsNavigation->toggleActive((int) $user['id'], 'wordbase') && in_array('wordbase', $appsNavigation->forUser($user)['pins'], true), 'Apps must be reactivatable.');
assertTrue(!$appsNavigation->toggleActive((int) $user['id'], 'not-an-app'), 'Unknown apps must not be toggled.');

$generator = new UserIdGenerator($pdo);
$existingId = $user['user_id'];
$newId = $generator->generate();
assertTrue($newId !== $existingId && hasBalancedUserIdCharacters($newId), 'Public ID generation must check for collisions and include balanced characters.');

$testKey = 'base64:' . base64_encode(random_bytes(32));
putenv('APP_KEY=' . $testKey);
putenv('APP_URL=https://onsloai.com');
putenv('SESSION_SECURE_COOKIE=true');
putenv('APP_DEBUG=false');
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__) . '/public';
$cipher = new ApiSecretCipher();
$integrationConfigs = new IntegrationConfigService($pdo, $cipher);
$stripeCredentials = [
    'secret_key' => 'sk_test_local_fixture_secret',
    'publishable_key' => 'pk_test_local_fixture',
    'webhook_secret' => 'whsec_local_fixture',
];
$integrationConfigs->save('stripe', $stripeCredentials);
$storedCredentials = $pdo->query(
    "SELECT credentials_json FROM integration_configs WHERE provider_key = 'stripe'"
)->fetchColumn();
assertTrue(!str_contains($storedCredentials, $stripeCredentials['secret_key']), 'API keys must be encrypted at rest.');
assertTrue(
    $integrationConfigs->credentials('stripe') === $stripeCredentials,
    'Encrypted provider credentials must decrypt for server-side verification.'
);
$integrationConfigs->save('resend', [
    'api_key' => 're_local_fixture_secret',
    'from_email' => 'noreply@example.com',
]);
$integrationConfigs->save('openai', ['api_key' => 'sk-local-openai-fixture']);
$integrationConfigs->save('claude', ['api_key' => 'sk-ant-local-fixture']);
$integrationConfigs->save('cloudflare_r2', [
    'account_id' => str_repeat('a', 32),
    'access_key_id' => 'r2-local-access-key',
    'secret_access_key' => 'r2-local-secret-key',
    'bucket_name' => 'garwinai-user-storage',
]);
$integrationConfigs->save('twilio', [
    'account_sid' => 'AC' . str_repeat('a', 32),
    'auth_token' => 'twilio-local-secret',
    'messaging_service_sid' => 'MG' . str_repeat('b', 32),
]);
assertTrue(
    array_keys(IntegrationConfigService::definitions()['cloudflare_r2']['fields'])
        === ['account_id', 'access_key_id', 'secret_access_key', 'bucket_name']
        && array_keys(IntegrationConfigService::definitions()['claude']['fields']) === ['api_key'],
    'The admin integration form must collect the required Cloudflare R2 and Claude credentials.'
);
$invalidR2AccountRejected = false;
try {
    $integrationConfigs->save('cloudflare_r2', ['account_id' => 'invalid']);
} catch (InvalidArgumentException) {
    $invalidR2AccountRejected = true;
}
assertTrue($invalidR2AccountRejected, 'Cloudflare R2 account IDs must be validated before saving.');
foreach (['stripe', 'resend', 'openai', 'claude', 'cloudflare_r2', 'twilio'] as $provider) {
    $integrationConfigs->recordTest($provider, true, 'Provider credentials verified successfully.');
}
$launchIntegrationRequirements = (new App\Services\PlatformLaunchService($pdo, $integrationConfigs, $cipher, $storage))
    ->requirements();
$launchIntegrationChecks = [];
foreach ($launchIntegrationRequirements as $requirement) {
    if (in_array($requirement['key'], ['stripe', 'claude', 'cloudflare_r2'], true)) {
        $launchIntegrationChecks[$requirement['key']] = $requirement;
    }
}
assertTrue(
    array_column($launchIntegrationRequirements, 'key') === ['claude', 'stripe', 'resend', 'cloudflare_r2', 'terms', 'privacy']
        && count($launchIntegrationChecks) === 3
        && $launchIntegrationChecks['stripe']['ready']
        && $launchIntegrationChecks['claude']['ready']
        && !$launchIntegrationChecks['cloudflare_r2']['ready']
        && str_contains($launchIntegrationChecks['cloudflare_r2']['detail'], 'not using Cloudflare R2')
        && str_contains($launchIntegrationChecks['stripe']['label'], 'subscription payments')
        && str_contains($launchIntegrationChecks['claude']['label'], 'Assistant')
        && str_contains($launchIntegrationChecks['cloudflare_r2']['label'], 'User Storage Drives'),
    'The launch checklist must be exactly Claude for Assistant, Stripe subscriptions, and Cloudflare R2 storage, with R2 ready only when user storage really uses it.'
);
$plans = new MembershipPlanService($pdo);
$proPlan = $plans->get('pro');
assertTrue(
    $proPlan['price_cents'] === 4999 && $proPlan['storage_quota_bytes'] === 21474836480
        && $proPlan['ai_budget_tokens'] === 8000 && $proPlan['team_seats'] === 1,
    'Billing must initialize the documented Pro price and entitlements.'
);
$storagePackages = App\Services\StoragePackageService::all();
assertTrue(
    array_column($storagePackages, 'price_cents', 'package_key') === [
        'storage_50gb' => 6999,
        'storage_100gb' => 12999,
        'storage_250gb' => 24999,
        'storage_500gb' => 46999,
    ] && array_column($storagePackages, 'storage_gigabytes', 'package_key') === [
        'storage_50gb' => 50,
        'storage_100gb' => 100,
        'storage_250gb' => 250,
        'storage_500gb' => 500,
    ],
    'Storage packages must use the exact requested monthly prices and quotas.'
);
$plans->update('pro', 5999, 30, 9000, 5, true);
$aiPackages = App\Services\AiTokenPackageService::all();
assertTrue(
    array_column($aiPackages, 'tokens', 'package_key') === [
        'tokens_10000' => 10000,
        'tokens_20000' => 20000,
        'tokens_50000' => 50000,
        'tokens_100000' => 100000,
    ] && array_column($aiPackages, 'price_cents', 'package_key') === [
        'tokens_10000' => 1999,
        'tokens_20000' => 3999,
        'tokens_50000' => 3999,
        'tokens_100000' => 6999,
    ],
    'AI token packages must use the exact requested token amounts and prices.'
);
$billingRequests = [];
$billingRequester = static function (
    string $method,
    string $path,
    array $parameters,
    string $secretKey,
    ?string $idempotencyKey
) use (&$billingRequests): array {
    assertTrue($secretKey === 'sk_test_local_fixture_secret', 'Billing requests must use the encrypted Stripe secret.');
    $billingRequests[] = ['method' => $method, 'path' => $path, 'parameters' => $parameters, 'key' => $idempotencyKey];
    if (str_starts_with($path, 'subscriptions/')) {
        return ['status' => 200, 'body' => json_encode($method === 'GET'
            ? ['id' => substr($path, 14), 'items' => ['data' => [['id' => 'si_upgrade_fixture', 'price' => ['recurring' => ['interval' => 'month']]]]]]
            : ['id' => substr($path, 14), 'status' => 'active'], JSON_THROW_ON_ERROR)];
    }
    if ($path === 'products') {
        return ['status' => 200, 'body' => json_encode(['id' => 'prod_upgrade_fixture'], JSON_THROW_ON_ERROR)];
    }

    return match ($path) {
        'customers' => [
            'status' => 200,
            'body' => json_encode(['id' => 'cus_local_fixture'], JSON_THROW_ON_ERROR),
        ],
        'checkout/sessions' => (static function () use ($parameters): array {
            if (isset($parameters['metadata']['storage_addon_purchase_id'])) {
                assertTrue(
                    $parameters['line_items'][0]['price_data']['unit_amount'] === 12999
                        && $parameters['line_items'][0]['price_data']['recurring']['interval'] === 'month',
                    'Storage package checkout must use the selected monthly price.'
                );

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'id' => 'cs_storage_addon_local_fixture',
                        'url' => 'https://checkout.stripe.com/cs_storage_addon_local_fixture',
                        'expires_at' => time() + 3600,
                    ], JSON_THROW_ON_ERROR),
                ];
            }
            if ($parameters['mode'] === 'subscription'
                && isset($parameters['metadata']['appzone_purchase_id'])) {
                assertTrue(
                    $parameters['line_items'][0]['price_data']['unit_amount'] === 2500
                        && $parameters['line_items'][0]['price_data']['recurring']['interval'] === 'month'
                        && isset($parameters['subscription_data']['metadata']['appzone_purchase_id']),
                    'AppZone checkout must create a monthly subscription at the current published price.'
                );

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'id' => 'cs_appzone_local_fixture',
                        'url' => 'https://checkout.stripe.com/cs_appzone_local_fixture',
                        'expires_at' => time() + 3600,
                    ], JSON_THROW_ON_ERROR),
                ];
            }
            if ($parameters['mode'] === 'subscription'
                && isset($parameters['metadata']['appzone_premium_purchase_id'])) {
                assertTrue(
                    $parameters['line_items'][0]['price_data']['unit_amount'] === 500
                        && $parameters['line_items'][0]['price_data']['recurring']['interval'] === 'month'
                        && isset($parameters['subscription_data']['metadata']['appzone_premium_purchase_id']),
                    'Premium placement checkout must bill 20% of the app monthly price.'
                );

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'id' => 'cs_appzone_premium_local_fixture',
                        'url' => 'https://checkout.stripe.com/cs_appzone_premium_local_fixture',
                        'expires_at' => time() + 3600,
                    ], JSON_THROW_ON_ERROR),
                ];
            }
            if ($parameters['mode'] === 'payment') {
                if (isset($parameters['metadata']['ai_token_purchase_id'])) {
                    assertTrue(
                        $parameters['line_items'][0]['price_data']['unit_amount'] === 3999,
                        'AI token package checkout must use the exact listed package price.'
                    );

                    return [
                        'status' => 200,
                        'body' => json_encode([
                            'id' => 'cs_ai_tokens_local_fixture',
                            'url' => 'https://checkout.stripe.com/cs_ai_tokens_local_fixture',
                            'expires_at' => time() + 3600,
                        ], JSON_THROW_ON_ERROR),
                    ];
                }
                assertTrue(
                    $parameters['line_items'][0]['price_data']['unit_amount'] === 2500,
                    'AppZone checkout must use the current published item price.'
                );

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'id' => 'cs_appzone_local_fixture',
                        'url' => 'https://checkout.stripe.com/cs_appzone_local_fixture',
                        'expires_at' => time() + 3600,
                    ], JSON_THROW_ON_ERROR),
                ];
            }
            if (isset($parameters['metadata']['addon_purchase_id'])) {
                return [
                    'status' => 200,
                    'body' => json_encode(['id' => 'cs_addon_fixture_' . substr($parameters['metadata']['addon_purchase_id'], 0, 8),
                        'url' => 'https://checkout.stripe.com/c/pay_addon_fixture', 'expires_at' => time() + 3600], JSON_THROW_ON_ERROR),
                ];
            }
            if (($parameters['metadata']['plan_key'] ?? 'pro') !== 'pro') {
                return [
                    'status' => 200,
                    'body' => json_encode(['url' => 'https://checkout.stripe.com/c/pay_plan_builder_fixture'], JSON_THROW_ON_ERROR),
                ];
            }
            assertTrue(
                $parameters['line_items'][0]['price_data']['unit_amount'] === 5999,
                'Checkout must use the currently configured Pro price.'
            );

            return [
                'status' => 200,
                'body' => json_encode(['url' => 'https://checkout.stripe.com/c/pay_local_fixture'], JSON_THROW_ON_ERROR),
            ];
        })(),
        'billing_portal/sessions' => [
            'status' => 200,
            'body' => json_encode(['url' => 'https://billing.stripe.com/p/session_local_fixture'], JSON_THROW_ON_ERROR),
        ],
        default => ['status' => 404, 'body' => '{}'],
    };
};
$billing = new StripeBillingService($pdo, $integrationConfigs, $billingRequester);
assertTrue(
    $billing->createCheckoutSession($user['id'], $user['email'], 'Test User')
        === 'https://checkout.stripe.com/c/pay_local_fixture',
    'Pro membership checkout must use the Stripe-hosted checkout URL.'
);
$priorMembership = $pdo->prepare('SELECT plan_key, status FROM memberships WHERE user_id = :user_id');
$priorMembership->execute(['user_id' => $user['id']]);
$priorMembership = $priorMembership->fetch(PDO::FETCH_ASSOC);
$priorStorageQuota = (int) $pdo->query(
    'SELECT quota_bytes FROM storage_accounts WHERE user_id = ' . (int) $user['id']
)->fetchColumn();
$priorPrimaryQuota = (int) $pdo->query(
    'SELECT quota_bytes FROM storage_drives WHERE owner_user_id = ' . (int) $user['id'] . ' AND drive_number = 1'
)->fetchColumn();
$pdo->prepare(
    'UPDATE memberships SET plan_key = :plan_key, status = :status WHERE user_id = :user_id'
)->execute(['plan_key' => 'pro', 'status' => 'active', 'user_id' => $user['id']]);
assertTrue(
    $billing->createStorageAddonCheckoutSession($user['id'], 'storage_100gb')
        === 'https://checkout.stripe.com/cs_storage_addon_local_fixture',
    'Hosts must be able to start Stripe Checkout for a monthly storage package.'
);
$storageCheckoutRequestCount = count($billingRequests);
assertTrue(
    $billing->createStorageAddonCheckoutSession($user['id'], 'storage_100gb')
        === 'https://checkout.stripe.com/cs_storage_addon_local_fixture'
        && count($billingRequests) === $storageCheckoutRequestCount,
    'Repeated storage checkout requests must reuse the pending Stripe session.'
);
$storageAddonPurchase = $pdo->query(
    'SELECT purchase_id, status FROM storage_addon_subscriptions WHERE user_id = ' . (int) $user['id']
        . " AND package_key = 'storage_100gb'"
)->fetch();
assertTrue(
    $storageAddonPurchase !== false && $storageAddonPurchase['status'] === 'pending',
    'Storage quota must not increase before Stripe confirms the subscription.'
);
$_GET = [];
ob_start();
(new App\Http\Controllers\BillingController())->index();
$storageBillingHtml = (string) ob_get_clean();
assertTrue(
    str_contains($storageBillingHtml, '50 GB storage')
        && str_contains($storageBillingHtml, '$69.99 / month')
        && str_contains($storageBillingHtml, '100 GB storage')
        && str_contains($storageBillingHtml, '$129.99 / month')
        && str_contains($storageBillingHtml, '250 GB storage')
        && str_contains($storageBillingHtml, '$249.99 / month')
        && str_contains($storageBillingHtml, '500 GB storage')
        && str_contains($storageBillingHtml, '$469.99 / month'),
    'Host billing must display all four monthly storage packages at their configured prices.'
);
$storageAddonEventTimestamp = time();
$storageAddonSubscriptionEvent = [
    'id' => 'evt_storage_addon_subscription_fixture',
    'type' => 'customer.subscription.created',
    'created' => $storageAddonEventTimestamp,
    'data' => ['object' => [
        'id' => 'sub_storage_addon_local_fixture',
        'customer' => 'cus_local_fixture',
        'status' => 'active',
        'current_period_end' => time() + 30 * 86400,
        'cancel_at_period_end' => false,
        'metadata' => [
            'garwin_user_id' => (string) $user['id'],
            'storage_addon_purchase_id' => $storageAddonPurchase['purchase_id'],
            'storage_package_key' => 'storage_100gb',
        ],
        'items' => ['data' => [[
            'quantity' => 1,
            'price' => [
                'unit_amount' => 12999,
                'currency' => 'usd',
                'recurring' => ['interval' => 'month'],
            ],
        ]]],
    ]],
];
$storageAddonSubscriptionPayload = json_encode($storageAddonSubscriptionEvent, JSON_THROW_ON_ERROR);
$storageAddonSubscriptionSignature = hash_hmac(
    'sha256',
    $storageAddonEventTimestamp . '.' . $storageAddonSubscriptionPayload,
    $stripeCredentials['webhook_secret']
);
$storageAddonSubscriptionProcessed = $billing->processWebhook(
    $storageAddonSubscriptionPayload,
    't=' . $storageAddonEventTimestamp . ',v1=' . $storageAddonSubscriptionSignature
);
$storageQuotaAfterAddon = (int) $pdo->query(
    'SELECT quota_bytes FROM storage_accounts WHERE user_id = ' . (int) $user['id']
)->fetchColumn();
assertTrue(
    $storageAddonSubscriptionProcessed && $storageQuotaAfterAddon === 130 * 1073741824,
    'A verified storage subscription must grant its package quota on top of the Host plan allocation.'
);
$storageAddonCheckoutEvent = [
    'id' => 'evt_storage_addon_checkout_completed_fixture',
    'type' => 'checkout.session.completed',
    'created' => $storageAddonEventTimestamp + 1,
    'data' => ['object' => [
        'id' => 'cs_storage_addon_local_fixture',
        'mode' => 'subscription',
        'payment_status' => 'paid',
        'amount_total' => 12999,
        'currency' => 'usd',
        'client_reference_id' => (string) $user['id'],
        'customer' => 'cus_local_fixture',
        'subscription' => 'sub_storage_addon_local_fixture',
        'metadata' => [
            'storage_addon_purchase_id' => $storageAddonPurchase['purchase_id'],
            'storage_package_key' => 'storage_100gb',
        ],
    ]],
];
$storageAddonCheckoutPayload = json_encode($storageAddonCheckoutEvent, JSON_THROW_ON_ERROR);
$storageAddonCheckoutSignature = hash_hmac(
    'sha256',
    ($storageAddonEventTimestamp + 1) . '.' . $storageAddonCheckoutPayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $storageAddonCheckoutPayload,
        't=' . ($storageAddonEventTimestamp + 1) . ',v1=' . $storageAddonCheckoutSignature
    )
        && (string) $pdo->query(
            "SELECT stripe_checkout_session_id FROM storage_addon_subscriptions WHERE purchase_id = '"
                . $storageAddonPurchase['purchase_id'] . "'"
        )->fetchColumn() === 'cs_storage_addon_local_fixture',
    'A completed storage checkout must be linked to its verified subscription purchase.'
);
$storageAddonCancellationEvent = $storageAddonSubscriptionEvent;
$storageAddonCancellationEvent['id'] = 'evt_storage_addon_subscription_deleted_fixture';
$storageAddonCancellationEvent['type'] = 'customer.subscription.deleted';
$storageAddonCancellationEvent['created'] = $storageAddonEventTimestamp + 1;
$storageAddonCancellationPayload = json_encode($storageAddonCancellationEvent, JSON_THROW_ON_ERROR);
$storageAddonCancellationSignature = hash_hmac(
    'sha256',
    ($storageAddonEventTimestamp + 1) . '.' . $storageAddonCancellationPayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $storageAddonCancellationPayload,
        't=' . ($storageAddonEventTimestamp + 1) . ',v1=' . $storageAddonCancellationSignature
    )
        && (int) $pdo->query(
            'SELECT quota_bytes FROM storage_accounts WHERE user_id = ' . (int) $user['id']
        )->fetchColumn() === 30 * 1073741824,
    'A canceled storage subscription must remove the package quota.'
);
$pdo->prepare(
    'UPDATE memberships SET plan_key = :plan_key, status = :status WHERE user_id = :user_id'
)->execute([
    'plan_key' => $priorMembership['plan_key'],
    'status' => $priorMembership['status'],
    'user_id' => $user['id'],
]);
$pdo->prepare(
    'UPDATE storage_accounts SET quota_bytes = :quota_bytes WHERE user_id = :user_id'
)->execute(['quota_bytes' => $priorStorageQuota, 'user_id' => $user['id']]);
$pdo->prepare(
    'UPDATE storage_drives SET quota_bytes = :quota_bytes WHERE owner_user_id = :user_id AND drive_number = 1'
)->execute(['quota_bytes' => $priorPrimaryQuota, 'user_id' => $user['id']]);
$nonHostStoragePackageRejected = false;
try {
    $billing->createStorageAddonCheckoutSession($user['id'], 'storage_50gb');
} catch (RuntimeException) {
    $nonHostStoragePackageRejected = true;
}
assertTrue($nonHostStoragePackageRejected, 'Only active Host Members may purchase additional storage.');
assertTrue(
    $billing->createPortalSession($user['id']) === 'https://billing.stripe.com/p/session_local_fixture',
    'Customers must be able to manage their Stripe subscription through the hosted portal.'
);
assertTrue(
    $billing->createAiTokenCheckoutSession($user['id'], $user['email'], 'tokens_50000')
        === 'https://checkout.stripe.com/cs_ai_tokens_local_fixture',
    'Purchasing an AI token package must create a Stripe-hosted one-time checkout session.'
);
$aiCheckoutRequestCount = count($billingRequests);
assertTrue(
    $billing->createAiTokenCheckoutSession($user['id'], $user['email'], 'tokens_50000')
        === 'https://checkout.stripe.com/cs_ai_tokens_local_fixture'
        && count($billingRequests) === $aiCheckoutRequestCount,
    'Repeated AI token checkout requests must reuse the active Stripe session.'
);
$pendingAiPurchase = $pdo->query(
    "SELECT purchase_id, status FROM ai_token_purchases WHERE user_id = " . (int) $user['id']
)->fetch();
assertTrue(
    $pendingAiPurchase !== false && $pendingAiPurchase['status'] === 'pending'
        && (int) $pdo->query('SELECT purchased_tokens FROM ai_budgets WHERE user_id = ' . (int) $user['id'])->fetchColumn() === 0,
    'Starting a token purchase must not grant credits before Stripe confirms payment.'
);
$pdo->prepare(
    'INSERT INTO appzone_items (name, description, launch_url, price_cents, is_published, created_at, updated_at)
     VALUES (:name, :description, :launch_url, :price_cents, :is_published, :created_at, :updated_at)'
)->execute([
    'name' => 'Paid AppZone fixture',
    'description' => 'A paid marketplace item.',
    'launch_url' => 'https://example.test/paid-app',
    'price_cents' => 2500,
    'is_published' => 1,
    'created_at' => gmdate('Y-m-d H:i:s'),
    'updated_at' => gmdate('Y-m-d H:i:s'),
]);
$paidAppId = (int) $pdo->lastInsertId();
assertTrue(
    $billing->createAppZoneCheckoutSession($user['id'], $user['email'], 'Test User', $paidAppId)
        === 'https://checkout.stripe.com/cs_appzone_local_fixture',
    'A paid AppZone item must create a Stripe-hosted one-time checkout session.'
);
$appZoneRequestCount = count($billingRequests);
assertTrue(
    $billing->createAppZoneCheckoutSession($user['id'], $user['email'], 'Test User', $paidAppId)
        === 'https://checkout.stripe.com/cs_appzone_local_fixture'
        && count($billingRequests) === $appZoneRequestCount,
    'Repeated AppZone checkout requests must reuse the active Stripe session.'
);
$pendingPurchase = $pdo->query(
    'SELECT purchase_id, status FROM appzone_checkout_sessions WHERE app_id = ' . $paidAppId
)->fetch();
assertTrue(
    $pendingPurchase !== false && $pendingPurchase['status'] === 'pending'
        && (int) $pdo->query('SELECT COUNT(*) FROM appzone_installs WHERE app_id = ' . $paidAppId)->fetchColumn() === 0,
    'Starting checkout must not grant access before Stripe confirms payment.'
);
$appZoneSignatureTimestamp = time();
$unpaidAppZoneEvent = [
    'id' => 'evt_appzone_unpaid_fixture',
    'type' => 'checkout.session.completed',
    'created' => time(),
    'data' => ['object' => [
        'id' => 'cs_appzone_local_fixture',
        'mode' => 'payment',
        'payment_status' => 'unpaid',
        'amount_total' => 2500,
        'currency' => 'usd',
        'metadata' => ['appzone_purchase_id' => $pendingPurchase['purchase_id']],
    ]],
];
$unpaidAppZonePayload = json_encode($unpaidAppZoneEvent, JSON_THROW_ON_ERROR);
$unpaidAppZoneSignature = hash_hmac(
    'sha256',
    $appZoneSignatureTimestamp . '.' . $unpaidAppZonePayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $unpaidAppZonePayload,
        't=' . $appZoneSignatureTimestamp . ',v1=' . $unpaidAppZoneSignature
    ) && (int) $pdo->query('SELECT COUNT(*) FROM appzone_installs WHERE app_id = ' . $paidAppId)->fetchColumn() === 0,
    'A completed but unpaid Stripe session must not grant an AppZone install.'
);
$appZonePurchaseEvent = [
    'id' => 'evt_appzone_purchase_fixture',
    'type' => 'checkout.session.completed',
    'created' => time(),
    'data' => ['object' => [
        'id' => 'cs_appzone_local_fixture',
        'mode' => 'subscription',
        'payment_status' => 'paid',
        'amount_total' => 2500,
        'currency' => 'usd',
        'subscription' => 'sub_appzone_local_fixture',
        'client_reference_id' => (string) $user['id'],
        'metadata' => ['appzone_purchase_id' => $pendingPurchase['purchase_id']],
    ]],
];
$appZonePurchasePayload = json_encode($appZonePurchaseEvent, JSON_THROW_ON_ERROR);
$appZonePurchaseSignature = hash_hmac(
    'sha256',
    $appZoneSignatureTimestamp . '.' . $appZonePurchasePayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $appZonePurchasePayload,
        't=' . $appZoneSignatureTimestamp . ',v1=' . $appZonePurchaseSignature
    ),
    'A verified, paid AppZone Checkout event must be processed.'
);
assertTrue(
    (int) $pdo->query('SELECT COUNT(*) FROM appzone_installs WHERE app_id = ' . $paidAppId)->fetchColumn() === 1
        && (int) $pdo->query('SELECT purchase_count FROM appzone_items WHERE id = ' . $paidAppId)->fetchColumn() === 1
        && $pdo->query(
            'SELECT status FROM appzone_checkout_sessions WHERE app_id = ' . $paidAppId
        )->fetchColumn() === 'active',
    'A confirmed AppZone subscription must grant access and increment subscription rankings.'
);
assertTrue(
    !$billing->processWebhook(
        $appZonePurchasePayload,
        't=' . $appZoneSignatureTimestamp . ',v1=' . $appZonePurchaseSignature
    ),
    'AppZone purchase webhook delivery must be idempotent.'
);
$appZoneSubscriptionDeletedEvent = [
    'id' => 'evt_appzone_subscription_deleted_fixture',
    'type' => 'customer.subscription.deleted',
    'created' => time() + 1,
    'data' => ['object' => [
        'id' => 'sub_appzone_local_fixture',
        'status' => 'canceled',
        'metadata' => ['appzone_purchase_id' => $pendingPurchase['purchase_id']],
        'items' => ['data' => [[
            'price' => [
                'unit_amount' => 2500,
                'currency' => 'usd',
                'recurring' => ['interval' => 'month'],
            ],
        ]]],
    ]],
];
$appZoneSubscriptionDeletedPayload = json_encode($appZoneSubscriptionDeletedEvent, JSON_THROW_ON_ERROR);
$appZoneSubscriptionDeletedSignature = hash_hmac(
    'sha256',
    $appZoneSignatureTimestamp . '.' . $appZoneSubscriptionDeletedPayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $appZoneSubscriptionDeletedPayload,
        't=' . $appZoneSignatureTimestamp . ',v1=' . $appZoneSubscriptionDeletedSignature
    )
        && (int) $pdo->query('SELECT COUNT(*) FROM appzone_installs WHERE app_id = ' . $paidAppId)->fetchColumn() === 0
        && $pdo->query(
            'SELECT status FROM appzone_checkout_sessions WHERE app_id = ' . $paidAppId
        )->fetchColumn() === 'canceled',
    'Canceling an AppZone subscription must revoke app access.'
);
$pdo->prepare(
    'UPDATE appzone_items SET owner_user_id = :user_id, is_premium = FALSE WHERE id = :app_id'
)->execute(['user_id' => $user['id'], 'app_id' => $paidAppId]);
assertTrue(
    StripeBillingService::appZonePremiumPrice(2500) === 500
        && $billing->createAppZonePremiumCheckoutSession($user['id'], $user['email'], 'Test User', $paidAppId)
            === 'https://checkout.stripe.com/cs_appzone_premium_local_fixture',
    'A developer must be able to start a monthly Premium placement subscription priced at 20% of the app price.'
);
$premiumCheckoutRequestCount = count($billingRequests);
assertTrue(
    $billing->createAppZonePremiumCheckoutSession($user['id'], $user['email'], 'Test User', $paidAppId)
        === 'https://checkout.stripe.com/cs_appzone_premium_local_fixture'
        && count($billingRequests) === $premiumCheckoutRequestCount,
    'Repeated Premium placement requests must reuse the pending Stripe session.'
);
$pendingPremiumPurchase = $pdo->query(
    'SELECT purchase_id, status FROM appzone_premium_subscriptions WHERE app_id = ' . $paidAppId
)->fetch();
assertTrue(
    $pendingPremiumPurchase !== false && $pendingPremiumPurchase['status'] === 'pending'
        && (int) $pdo->query('SELECT is_premium FROM appzone_items WHERE id = ' . $paidAppId)->fetchColumn() === 0,
    'Starting a Premium placement checkout must not feature the listing before Stripe confirms it.'
);
$appZonePremiumEvent = [
    'id' => 'evt_appzone_premium_fixture',
    'type' => 'checkout.session.completed',
    'created' => time(),
    'data' => ['object' => [
        'id' => 'cs_appzone_premium_local_fixture',
        'mode' => 'subscription',
        'payment_status' => 'paid',
        'amount_total' => 500,
        'currency' => 'usd',
        'subscription' => 'sub_appzone_premium_local_fixture',
        'client_reference_id' => (string) $user['id'],
        'metadata' => ['appzone_premium_purchase_id' => $pendingPremiumPurchase['purchase_id']],
    ]],
];
$appZonePremiumPayload = json_encode($appZonePremiumEvent, JSON_THROW_ON_ERROR);
$appZonePremiumSignature = hash_hmac(
    'sha256',
    $appZoneSignatureTimestamp . '.' . $appZonePremiumPayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $appZonePremiumPayload,
        't=' . $appZoneSignatureTimestamp . ',v1=' . $appZonePremiumSignature
    ) && (int) $pdo->query('SELECT is_premium FROM appzone_items WHERE id = ' . $paidAppId)->fetchColumn() === 1,
    'A confirmed developer Premium subscription must feature the app.'
);
$appZonePremiumDeletedEvent = [
    'id' => 'evt_appzone_premium_deleted_fixture',
    'type' => 'customer.subscription.deleted',
    'created' => time() + 1,
    'data' => ['object' => [
        'id' => 'sub_appzone_premium_local_fixture',
        'status' => 'canceled',
        'metadata' => ['appzone_premium_purchase_id' => $pendingPremiumPurchase['purchase_id']],
        'items' => ['data' => [[
            'price' => [
                'unit_amount' => 500,
                'currency' => 'usd',
                'recurring' => ['interval' => 'month'],
            ],
        ]]],
    ]],
];
$appZonePremiumDeletedPayload = json_encode($appZonePremiumDeletedEvent, JSON_THROW_ON_ERROR);
$appZonePremiumDeletedSignature = hash_hmac(
    'sha256',
    $appZoneSignatureTimestamp . '.' . $appZonePremiumDeletedPayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $appZonePremiumDeletedPayload,
        't=' . $appZoneSignatureTimestamp . ',v1=' . $appZonePremiumDeletedSignature
    ) && (int) $pdo->query('SELECT is_premium FROM appzone_items WHERE id = ' . $paidAppId)->fetchColumn() === 0,
    'Canceling Premium placement billing must remove the listing from the featured row.'
);
$aiTokenEvent = [
    'id' => 'evt_ai_token_purchase_fixture',
    'type' => 'checkout.session.completed',
    'created' => time(),
    'data' => ['object' => [
        'id' => 'cs_ai_tokens_local_fixture',
        'mode' => 'payment',
        'payment_status' => 'paid',
        'amount_total' => 3999,
        'currency' => 'usd',
        'client_reference_id' => (string) $user['id'],
        'metadata' => ['ai_token_purchase_id' => $pendingAiPurchase['purchase_id']],
    ]],
];
$aiTokenPayload = json_encode($aiTokenEvent, JSON_THROW_ON_ERROR);
$aiTokenSignature = hash_hmac(
    'sha256',
    $appZoneSignatureTimestamp . '.' . $aiTokenPayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $aiTokenPayload,
        't=' . $appZoneSignatureTimestamp . ',v1=' . $aiTokenSignature
    ) && (int) $pdo->query('SELECT purchased_tokens FROM ai_budgets WHERE user_id = ' . (int) $user['id'])->fetchColumn() === 50000,
    'A verified, paid AI token checkout must credit the purchased token balance.'
);
$duplicateAiTokenEvent = $aiTokenEvent;
$duplicateAiTokenEvent['id'] = 'evt_ai_token_purchase_duplicate_fixture';
$duplicateAiTokenPayload = json_encode($duplicateAiTokenEvent, JSON_THROW_ON_ERROR);
$duplicateAiTokenSignature = hash_hmac(
    'sha256',
    $appZoneSignatureTimestamp . '.' . $duplicateAiTokenPayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $duplicateAiTokenPayload,
        't=' . $appZoneSignatureTimestamp . ',v1=' . $duplicateAiTokenSignature
    ) && (int) $pdo->query('SELECT purchased_tokens FROM ai_budgets WHERE user_id = ' . (int) $user['id'])->fetchColumn() === 50000,
    'Repeated paid AI token fulfillment must not credit the same purchase twice.'
);
$tokenBudget = new App\Services\AiBudgetService($pdo);
$firstReservation = $tokenBudget->reserve($user['id'], 1000);
assertTrue(is_string($firstReservation), 'An account with available AI tokens must be able to reserve them.');
$tokenBudget->settle($user['id'], $firstReservation, 350);
assertTrue(
    $tokenBudget->status($user['id'])['spent_tokens'] === 350,
    'AI usage settlement must charge actual provider tokens and release unused reservation.'
);
$crossBalanceReservation = $tokenBudget->reserve($user['id'], 4000);
assertTrue(is_string($crossBalanceReservation), 'A token reservation may draw on both monthly and purchased credits.');
$tokenBudget->settle($user['id'], $crossBalanceReservation, 3000);
assertTrue(
    $tokenBudget->status($user['id'])['spent_tokens'] === 3000
        && $tokenBudget->status($user['id'])['purchased_tokens'] === 49650,
    'Usage beyond the monthly allowance must debit purchased tokens without expiring their balance.'
);
$releaseReservation = $tokenBudget->reserve($user['id'], 1100);
assertTrue(is_string($releaseReservation), 'Available purchased credits must support a reservation.');
$tokenBudget->release($user['id'], $releaseReservation);
assertTrue(
    $tokenBudget->status($user['id'])['purchased_tokens'] === 49650,
    'Failed AI requests must release their reserved monthly and purchased tokens.'
);
$plans->update('pro', 4999, 25, 800, 3, true);
$subscriptionEvent = [
    'id' => 'evt_subscription_active_fixture',
    'type' => 'customer.subscription.updated',
    'created' => time(),
    'data' => ['object' => [
        'id' => 'sub_local_fixture',
        'customer' => 'cus_local_fixture',
        'status' => 'active',
        'current_period_end' => time() + 30 * 86400,
        'cancel_at_period_end' => false,
        'metadata' => ['garwin_user_id' => (string) $user['id'], 'plan_key' => 'pro'],
    ]],
];
$subscriptionPayload = json_encode($subscriptionEvent, JSON_THROW_ON_ERROR);
$signatureTimestamp = time();
$signature = hash_hmac('sha256', $signatureTimestamp . '.' . $subscriptionPayload, $stripeCredentials['webhook_secret']);
assertTrue(
    $billing->processWebhook($subscriptionPayload, 't=' . $signatureTimestamp . ',v1=' . $signature),
    'A valid Stripe subscription webhook must be processed.'
);
assertTrue(
    $billing->membership($user['id'])['plan_key'] === 'pro'
        && (int) $pdo->query('SELECT quota_bytes FROM storage_accounts WHERE user_id = ' . (int) $user['id'])->fetchColumn() === 26843545600
        && (int) $pdo->query('SELECT budget_tokens FROM ai_budgets WHERE user_id = ' . (int) $user['id'])->fetchColumn() === 800,
    'A verified active subscription must grant Pro plan entitlements.'
);

// ---------- Plan builder (Admin → Settings → Payment & Plans) ----------
$planBuilder = new MembershipPlanService($pdo);
$planInput = [
    'display_name' => 'Standard Member', 'description' => 'For growing teams', 'is_free' => false,
    'monthly_price_cents' => 1999, 'yearly_price_cents' => 19990, 'ai_tokens' => 6000, 'storage_gb' => 30,
    'team_seats' => 10, 'free_app_downloads' => true, 'paid_app_downloads' => false,
    'support_level' => 'limited', 'team_messaging' => false, 'enabled' => true,
];
$standardKey = $planBuilder->create($planInput);
$standardPlan = $planBuilder->get($standardKey);
assertTrue(
    $standardKey === 'standard-member' && $standardPlan['price_cents'] === 1999 && $standardPlan['yearly_price_cents'] === 19990
        && $standardPlan['storage_quota_bytes'] === 30 * 1073741824 && $standardPlan['ai_budget_tokens'] === 6000
        && $standardPlan['team_seats'] === 10 && !$standardPlan['paid_app_downloads'] && !$standardPlan['team_messaging']
        && in_array($standardKey, array_column($planBuilder->available(), 'plan_key'), true),
    'Admins must be able to create a paid plan with monthly and yearly prices, limits and feature switches.'
);
assertTrue($planBuilder->create($planInput) !== $standardKey, 'Plans with the same title must get their own permanent key.');
$planRejected = static function (array $changes) use ($planBuilder, $planInput): bool {
    try {
        $planBuilder->create(array_merge($planInput, $changes));
    } catch (InvalidArgumentException) {
        return true;
    }

    return false;
};
assertTrue(
    $planRejected(['monthly_price_cents' => 0]) && $planRejected(['support_level' => 'premium'])
        && $planRejected(['display_name' => '']) && $planRejected(['storage_gb' => 0]),
    'Plans without a price, title, storage or a known support level must be rejected.'
);
$freeKeptFree = false;
try {
    $planBuilder->save('free', array_merge($planInput, ['display_name' => 'Starter Member']));
} catch (InvalidArgumentException) {
    $freeKeptFree = true;
}
assertTrue($freeKeptFree, 'The default free plan new members join must stay free.');
$adminPlanLocked = false;
try {
    $planBuilder->save('admin', $planInput);
} catch (InvalidArgumentException) {
    $adminPlanLocked = true;
}
assertTrue($adminPlanLocked, 'The Admin plan must not be editable from the plan builder.');

$planShopper = $teamTestUser('plan.shopper@example.com', 'Plan', 'Shopper');
$pdo->prepare(
    'INSERT INTO ai_budgets (user_id, budget_cents, spent_cents, period_starts_at, created_at, updated_at, budget_tokens, spent_tokens, purchased_tokens)
     VALUES (:user_id, 0, 0, :period, :now, :now, 3000, 0, 0)'
)->execute(['user_id' => $planShopper['id'], 'period' => gmdate('Y-m-01 00:00:00'), 'now' => gmdate('Y-m-d H:i:s')]);
$pdo->prepare('UPDATE memberships SET plan_key = :plan_key WHERE user_id = :user_id')
    ->execute(['plan_key' => $standardKey, 'user_id' => $planShopper['id']]);
assertTrue(
    $planBuilder->allows($planShopper['id'], 'free_app_downloads') && !$planBuilder->allows($planShopper['id'], 'paid_app_downloads')
        && !$planBuilder->allows($planShopper['id'], 'team_messaging') && $planBuilder->allows($planShopper['id'], 'support'),
    'Plan feature switches must decide what each member can do.'
);
$pdo->prepare('UPDATE memberships SET plan_key = :plan_key, stripe_customer_id = :customer WHERE user_id = :user_id')
    ->execute(['plan_key' => 'free', 'customer' => 'cus_plan_builder_fixture', 'user_id' => $planShopper['id']]);

$billingRequests = [];
$yearlyCheckout = $billing->createCheckoutSession($planShopper['id'], $planShopper['email'], 'Plan Shopper', $standardKey, 'year');
$yearlyRequest = end($billingRequests);
assertTrue(
    $yearlyCheckout === 'https://checkout.stripe.com/c/pay_plan_builder_fixture'
        && $yearlyRequest['parameters']['line_items'][0]['price_data']['unit_amount'] === 19990
        && $yearlyRequest['parameters']['line_items'][0]['price_data']['recurring']['interval'] === 'year'
        && $yearlyRequest['parameters']['subscription_data']['metadata']['plan_key'] === $standardKey,
    'A plan made in the plan builder must be purchasable yearly through Stripe at its yearly price.'
);
$billing->createCheckoutSession($planShopper['id'], $planShopper['email'], 'Plan Shopper', $standardKey, 'month');
$monthlyRequest = end($billingRequests);
assertTrue(
    $monthlyRequest['parameters']['line_items'][0]['price_data']['unit_amount'] === 1999
        && $monthlyRequest['parameters']['line_items'][0]['price_data']['recurring']['interval'] === 'month',
    'A plan made in the plan builder must be purchasable monthly at its monthly price.'
);
$hiddenPlanBlocked = false;
$hiddenKey = $planBuilder->create(array_merge($planInput, ['display_name' => 'Corporate PRO Member', 'enabled' => false]));
try {
    $billing->createCheckoutSession($planShopper['id'], $planShopper['email'], 'Plan Shopper', $hiddenKey, 'month');
} catch (RuntimeException) {
    $hiddenPlanBlocked = true;
}
assertTrue($hiddenPlanBlocked, 'Hidden plans must not be purchasable.');

$planEvent = [
    'id' => 'evt_plan_builder_subscription_fixture',
    'type' => 'customer.subscription.updated',
    'created' => time() + 5,
    'data' => ['object' => [
        'id' => 'sub_plan_builder_fixture',
        'customer' => 'cus_plan_builder_fixture',
        'status' => 'active',
        'current_period_end' => time() + 365 * 86400,
        'cancel_at_period_end' => false,
        'metadata' => ['garwin_user_id' => (string) $planShopper['id'], 'plan_key' => $standardKey, 'billing_period' => 'year'],
    ]],
];
$planPayload = json_encode($planEvent, JSON_THROW_ON_ERROR);
$planTimestamp = time();
assertTrue(
    $billing->processWebhook($planPayload, 't=' . $planTimestamp . ',v1=' . hash_hmac('sha256', $planTimestamp . '.' . $planPayload, $stripeCredentials['webhook_secret']))
        && $billing->membership($planShopper['id'])['plan_key'] === $standardKey
        && (int) $pdo->query('SELECT budget_tokens FROM ai_budgets WHERE user_id = ' . (int) $planShopper['id'])->fetchColumn() === 6000
        && (string) $pdo->query('SELECT billing_period FROM memberships WHERE user_id = ' . (int) $planShopper['id'])->fetchColumn() === 'year',
    'A paid Stripe subscription must put the member on the plan they bought, with its tokens and billing period.'
);
$alreadySubscribed = false;
try {
    $billing->createCheckoutSession($planShopper['id'], $planShopper['email'], 'Plan Shopper', 'pro', 'month');
} catch (RuntimeException) {
    $alreadySubscribed = true;
}
assertTrue($alreadySubscribed, 'A member with an active paid plan must not be charged for a second plan at the same time.');

// ---------- Plans list actions and in-place upgrades ----------
$pdo->exec("UPDATE membership_plans SET price_cents = 4999, enabled = 1 WHERE plan_key = 'pro'");
$lowerUpgradeRefused = false;
try {
    $billing->changeSubscriptionPlan($planShopper['id'], 'free');
} catch (RuntimeException) {
    $lowerUpgradeRefused = true;
}
assertTrue($lowerUpgradeRefused, 'The upgrade button must refuse a plan that is not higher than the current one.');
$billingRequests = [];
$billing->changeSubscriptionPlan($planShopper['id'], 'pro');
$upgradeUpdate = end($billingRequests);
assertTrue(
    $upgradeUpdate['method'] === 'POST' && $upgradeUpdate['path'] === 'subscriptions/sub_plan_builder_fixture'
        && $upgradeUpdate['parameters']['items'][0]['id'] === 'si_upgrade_fixture'
        && $upgradeUpdate['parameters']['items'][0]['price_data']['unit_amount'] === 4999
        && $upgradeUpdate['parameters']['items'][0]['price_data']['product'] === 'prod_upgrade_fixture'
        && $upgradeUpdate['parameters']['proration_behavior'] === 'always_invoice'
        && $upgradeUpdate['parameters']['metadata']['plan_key'] === 'pro',
    'Upgrading must switch the existing Stripe subscription to the higher plan with a prorated charge.'
);
$noSubscriptionRefused = false;
try {
    $billing->changeSubscriptionPlan($securityOwnerForPlans = $teamTestUser('upgrade.nosub@example.com', 'No', 'Sub')['id'], 'pro');
} catch (RuntimeException) {
    $noSubscriptionRefused = true;
}
assertTrue($noSubscriptionRefused, 'Members without a subscription must use checkout, not the in-place upgrade.');

$freeHideRefused = false;
try {
    $planBuilder->setAvailable('free', false);
} catch (InvalidArgumentException) {
    $freeHideRefused = true;
}
assertTrue($freeHideRefused, 'The default free plan can never be hidden.');
$copyKey = $planBuilder->duplicate($standardKey);
$copy = $planBuilder->get($copyKey);
assertTrue(
    $copy['display_name'] === 'Standard Member (copy)' && !$copy['enabled'] && $copy['price_cents'] === 1999 && $copy['yearly_price_cents'] === 19990,
    'Duplicating a plan must make a hidden copy with the same prices and limits.'
);
$planBuilder->setAvailable($copyKey, true);
assertTrue($planBuilder->get($copyKey)['enabled'], 'The Available checkbox must make a plan available.');
$busyDeleteRefused = false;
try {
    $planBuilder->delete($standardKey);
} catch (InvalidArgumentException) {
    $busyDeleteRefused = true;
}
$builtinDeleteRefused = false;
try {
    $planBuilder->delete('pro');
} catch (InvalidArgumentException) {
    $builtinDeleteRefused = true;
}
$planBuilder->delete($copyKey);
$copyGone = false;
try {
    $planBuilder->get($copyKey);
} catch (RuntimeException) {
    $copyGone = true;
}
assertTrue($busyDeleteRefused && $builtinDeleteRefused && $copyGone,
    'Plans with members and built-in plans must not be deletable; an empty plan can be deleted.');

// ---------- Team Member Seat Packs and AI Credit Packs ----------
$addons = new App\Services\AddonPackService($pdo);
$seatPackRows = array_map(static fn (array $p): array => [$p['quantity'], $p['price_cents'], $p['yearly_price_cents']], $addons->packs('seats'));
$fiveSeatPackId = $addons->packs('seats')[0]['id'];
assertTrue(
    $seatPackRows === [[5, 4999, 49999], [10, 8999, 89999], [25, 19999, 184999], [50, 35999, 329999], [100, 54999, 522900]],
    'The default Team Member Seat Packs must match the requested seats and prices.'
);
assertTrue(
    count($addons->packs('ai_credits')) === 4 && $addons->packs('ai_credits')[0]['yearly_price_cents'] === App\Services\AddonPackService::yearlyFor(1999)
        && App\Services\AddonPackService::yearlyFor(1000) === 10800,
    'Default AI Credit Packs must exist, with yearly prices at 12 months less 10%.'
);
$newPackId = $addons->create('seats', 3, 2999, null, false);
$addons->save($newPackId, 4, 3999, null, true);
$newPack = $addons->get($newPackId);
assertTrue($newPack['quantity'] === 4 && $newPack['yearly_price_cents'] === App\Services\AddonPackService::yearlyFor(3999) && $newPack['enabled'],
    'Admins must be able to create and edit packs; an empty yearly price fills in at 10% off.');
$addons->setAvailable($newPackId, false);
assertTrue(!in_array($newPackId, array_column($addons->packs('seats', true), 'id'), true), 'Hidden packs must not be offered to members.');
$packRejected = false;
try {
    $addons->create('seats', 0, 999, null, true);
} catch (InvalidArgumentException) {
    $packRejected = true;
}
assertTrue($packRejected, 'Packs without seats or with a price under $1 must be rejected.');

$seatPackId = $fiveSeatPackId;
$seatsBefore = (new TeamService($pdo))->seatLimit($planShopper['id']);
$billingRequests = [];
$addonCheckout = $billing->createAddonCheckoutSession($planShopper['id'], $planShopper['email'], 'Plan Shopper', $seatPackId, 'year');
$addonRequest = end($billingRequests);
$addonPurchaseId = $addonRequest['parameters']['metadata']['addon_purchase_id'];
assertTrue(
    $addonCheckout === 'https://checkout.stripe.com/c/pay_addon_fixture'
        && $addonRequest['parameters']['line_items'][0]['price_data']['unit_amount'] === 49999
        && $addonRequest['parameters']['line_items'][0]['price_data']['recurring']['interval'] === 'year',
    'A seat pack must be bought through Stripe at its yearly price.'
);
$sendAddonEvent = static function (array $event) use ($billing, $stripeCredentials): bool {
    $payload = json_encode($event, JSON_THROW_ON_ERROR);
    $stamp = time();

    return $billing->processWebhook($payload, 't=' . $stamp . ',v1=' . hash_hmac('sha256', $stamp . '.' . $payload, $stripeCredentials['webhook_secret']));
};
$addonMeta = ['garwin_user_id' => (string) $planShopper['id'], 'addon_purchase_id' => $addonPurchaseId, 'addon_kind' => 'seats'];
$sendAddonEvent(['id' => 'evt_addon_checkout_fixture', 'type' => 'checkout.session.completed', 'created' => time(), 'data' => ['object' => [
    'id' => 'cs_addon_fixture_' . substr($addonPurchaseId, 0, 8), 'mode' => 'subscription', 'subscription' => 'sub_addon_fixture',
    'customer' => 'cus_plan_builder_fixture', 'client_reference_id' => (string) $planShopper['id'], 'amount_total' => 49999,
    'currency' => 'usd', 'metadata' => $addonMeta,
]]]);
$addonSubscription = ['id' => 'sub_addon_fixture', 'customer' => 'cus_plan_builder_fixture', 'status' => 'active',
    'current_period_end' => time() + 365 * 86400, 'metadata' => $addonMeta,
    'items' => ['data' => [['price' => ['unit_amount' => 49999, 'recurring' => ['interval' => 'year']]]]]];
$sendAddonEvent(['id' => 'evt_addon_active_fixture', 'type' => 'customer.subscription.updated', 'created' => time() + 1, 'data' => ['object' => $addonSubscription]]);
assertTrue((new TeamService($pdo))->seatLimit($planShopper['id']) === $seatsBefore + 5, 'An active seat pack must add its seats to the Host\'s seat limit.');
$tamperedRejected = false;
try {
    $tampered = $addonSubscription;
    $tampered['items']['data'][0]['price']['unit_amount'] = 100;
    $sendAddonEvent(['id' => 'evt_addon_tampered_fixture', 'type' => 'customer.subscription.updated', 'created' => time() + 2, 'data' => ['object' => $tampered]]);
} catch (RuntimeException) {
    $tamperedRejected = true;
}
assertTrue($tamperedRejected, 'A pack subscription at a different price than it was bought at must be rejected.');
$sendAddonEvent(['id' => 'evt_addon_deleted_fixture', 'type' => 'customer.subscription.deleted', 'created' => time() + 3, 'data' => ['object' => $addonSubscription]]);
assertTrue((new TeamService($pdo))->seatLimit($planShopper['id']) === $seatsBefore, 'When a seat pack ends, its seats must be removed.');

$freeShopper = $teamTestUser('credits.shopper@example.com', 'Credit', 'Shopper');
$pdo->prepare('UPDATE memberships SET stripe_customer_id = :customer WHERE user_id = :id')->execute(['customer' => 'cus_credit_fixture', 'id' => $freeShopper['id']]);
$seatPackForFreeRefused = false;
try {
    $billing->createAddonCheckoutSession($freeShopper['id'], $freeShopper['email'], 'Credit Shopper', $seatPackId, 'month');
} catch (RuntimeException) {
    $seatPackForFreeRefused = true;
}
assertTrue($seatPackForFreeRefused, 'Seat packs must need a paid Host plan.');
$pdo->prepare(
    'INSERT INTO ai_budgets (user_id, budget_cents, spent_cents, period_starts_at, created_at, updated_at, budget_tokens, spent_tokens, purchased_tokens)
     VALUES (:user_id, 0, 0, :period, :now, :now, 1000, 1000, 0)'
)->execute(['user_id' => $freeShopper['id'], 'period' => gmdate('Y-m-01 00:00:00'), 'now' => gmdate('Y-m-d H:i:s')]);
$creditPack = $addons->packs('ai_credits')[0];
$billingRequests = [];
$billing->createAddonCheckoutSession($freeShopper['id'], $freeShopper['email'], 'Credit Shopper', $creditPack['id'], 'month');
$creditPurchaseId = end($billingRequests)['parameters']['metadata']['addon_purchase_id'];
$creditMeta = ['garwin_user_id' => (string) $freeShopper['id'], 'addon_purchase_id' => $creditPurchaseId, 'addon_kind' => 'ai_credits'];
assertTrue((new App\Services\UsageLimitService($pdo))->isBlocked(['id' => $freeShopper['id'], 'is_admin' => false], 'assistant'),
    'A member with every token used must be blocked from the Assistant before buying credits.');
$sendAddonEvent(['id' => 'evt_credit_active_fixture', 'type' => 'customer.subscription.created', 'created' => time(), 'data' => ['object' => [
    'id' => 'sub_credit_fixture', 'customer' => 'cus_credit_fixture', 'status' => 'active', 'current_period_end' => time() + 30 * 86400,
    'metadata' => $creditMeta, 'items' => ['data' => [['price' => ['unit_amount' => $creditPack['price_cents'], 'recurring' => ['interval' => 'month']]]]],
]]]);
$creditBudget = new App\Services\AiBudgetService($pdo);
assertTrue(
    $creditBudget->status($freeShopper['id'])['budget_tokens'] === 1000 + $creditPack['quantity']
        && !(new App\Services\UsageLimitService($pdo))->isBlocked(['id' => $freeShopper['id'], 'is_admin' => false], 'assistant')
        && is_string($creditBudget->reserve($freeShopper['id'], 500)),
    'An active AI Credit Pack must add its tokens every month and unblock the Assistant.'
);
$planBuilder->setBestValue('pro');
$planBuilder->setBestValue($standardKey);
$bestValuePlans = array_values(array_filter($planBuilder->all(), static fn (array $plan): bool => $plan['best_value']));
assertTrue(count($bestValuePlans) === 1 && $bestValuePlans[0]['plan_key'] === $standardKey,
    'Only one plan can be Best Value; marking another moves it.');
$bestCopy = $planBuilder->duplicate($standardKey);
$planBuilder->setBestValue($bestCopy);
$planBuilder->delete($bestCopy);
$planBuilder->setBestValue(null);
assertTrue($planBuilder->bestValueKey() === null && array_filter(array_column($planBuilder->all(), 'best_value')) === [],
    'Deleting the Best Value plan or clearing the mark must leave no plan marked.');

$pendingCancellationEvent = $subscriptionEvent;
$pendingCancellationEvent['id'] = 'evt_subscription_cancel_pending_fixture';
$pendingCancellationEvent['type'] = 'customer.subscription.updated';
$pendingCancellationEvent['data']['object']['cancel_at_period_end'] = 'true';
$pendingCancellationPayload = json_encode($pendingCancellationEvent, JSON_THROW_ON_ERROR);
$pendingCancellationSignature = hash_hmac(
    'sha256',
    $signatureTimestamp . '.' . $pendingCancellationPayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $pendingCancellationPayload,
        't=' . $signatureTimestamp . ',v1=' . $pendingCancellationSignature
    ) && $billing->membership($user['id'])['cancel_at_period_end'] === true,
    'String boolean cancellation flags from Stripe must be normalized before membership updates.'
);
assertTrue(
    !$billing->processWebhook($subscriptionPayload, 't=' . $signatureTimestamp . ',v1=' . $signature),
    'Stripe webhook event delivery must be idempotent.'
);
$invalidWebhookRejected = false;
try {
    $billing->processWebhook($subscriptionPayload, 't=' . $signatureTimestamp . ',v1=' . str_repeat('0', 64));
} catch (InvalidArgumentException) {
    $invalidWebhookRejected = true;
}
assertTrue($invalidWebhookRejected, 'Unsigned Stripe events must not change memberships.');
$cancellationEvent = $subscriptionEvent;
$cancellationEvent['id'] = 'evt_subscription_deleted_fixture';
$cancellationEvent['type'] = 'customer.subscription.deleted';
$cancellationEvent['created'] = $signatureTimestamp + 1;
$cancellationEvent['data']['object']['status'] = 'canceled';
$cancellationPayload = json_encode($cancellationEvent, JSON_THROW_ON_ERROR);
$cancellationSignature = hash_hmac(
    'sha256',
    $signatureTimestamp . '.' . $cancellationPayload,
    $stripeCredentials['webhook_secret']
);
assertTrue(
    $billing->processWebhook(
        $cancellationPayload,
        't=' . $signatureTimestamp . ',v1=' . $cancellationSignature
    ) && $billing->membership($user['id'])['plan_key'] === 'free',
    'A verified Stripe cancellation must return the account to the Free plan.'
);
$plans->update('pro', 4999, 25, 800, 3, true);
$assistantService = new App\Services\OpenAiChatService(
    $integrationConfigs,
    static function (string $apiKey, array $payload): array {
        assertTrue($apiKey === 'sk-local-openai-fixture', 'The assistant must use the encrypted OpenAI credential.');
        assertTrue($payload['model'] === 'gpt-4o-mini', 'The assistant must use the configured supported model.');
        assertTrue(
            $payload['messages'][1] === ['role' => 'user', 'content' => 'Hello, ONSLO AI.'],
            'The assistant must send the current user message to OpenAI.'
        );

        return [
            'status' => 200,
            'body' => json_encode([
                'choices' => [['message' => ['content' => 'Hello!']]],
            ], JSON_THROW_ON_ERROR),
        ];
    }
);
assertTrue(
    $assistantService->reply([], 'Hello, ONSLO AI.') === 'Hello!',
    'The assistant must return the provider response text.'
);
$purchasedBeforeAssistant = $tokenBudget->status($user['id'])['purchased_tokens'];
$meteredAssistant = new App\Services\OpenAiChatService(
    $integrationConfigs,
    static fn (string $apiKey, array $payload): array => [
        'status' => 200,
        'body' => json_encode([
            'choices' => [['message' => ['content' => 'Metered reply']]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ], JSON_THROW_ON_ERROR),
    ],
    budgetService: $tokenBudget,
    userId: $user['id']
);
assertTrue(
    $meteredAssistant->reply([], 'Meter this response.') === 'Metered reply'
        && $tokenBudget->status($user['id'])['purchased_tokens'] === $purchasedBeforeAssistant - 15,
    'The assistant must charge actual prompt and completion tokens returned by the provider.'
);
$missingUsageAssistant = new App\Services\OpenAiChatService(
    $integrationConfigs,
    static fn (string $apiKey, array $payload): array => [
        'status' => 200,
        'body' => json_encode(['choices' => [['message' => ['content' => 'Unmetered reply']]]], JSON_THROW_ON_ERROR),
    ],
    budgetService: $tokenBudget,
    userId: $user['id']
);
$purchasedBeforeMissingUsage = $tokenBudget->status($user['id'])['purchased_tokens'];
$missingUsageRejected = false;
try {
    $missingUsageAssistant->reply([], 'Missing usage.');
} catch (RuntimeException $exception) {
    $missingUsageRejected = str_contains($exception->getMessage(), 'token usage');
}
assertTrue(
    $missingUsageRejected
        && $tokenBudget->status($user['id'])['purchased_tokens'] === $purchasedBeforeMissingUsage,
    'Missing provider usage data must be reported and reserved tokens released.'
);
$rateLimitedAssistant = new App\Services\OpenAiChatService(
    $integrationConfigs,
    static fn (string $apiKey, array $payload): array => ['status' => 429, 'body' => '{}']
);
$rateLimitMessage = '';
try {
    $rateLimitedAssistant->reply([], 'Try again.');
} catch (RuntimeException $exception) {
    $rateLimitMessage = $exception->getMessage();
}
assertTrue(
    str_contains($rateLimitMessage, 'rate-limiting'),
    'The assistant must report provider rate limits without exposing raw provider responses.'
);

$now = gmdate('Y-m-d H:i:s');
$pdo->prepare(
    'INSERT INTO ai_conversations (user_id, title, created_at, updated_at)
     VALUES (:user_id, :title, :created_at, :updated_at)'
)->execute([
    'user_id' => $user['id'],
    'title' => 'A saved conversation',
    'created_at' => $now,
    'updated_at' => $now,
]);
$conversationId = (int) $pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO ai_messages (conversation_id, role, content, created_at)
     VALUES (:conversation_id, :role, :content, :created_at)'
)->execute([
    'conversation_id' => $conversationId,
    'role' => 'assistant',
    'content' => 'This reply belongs to your account.',
    'created_at' => $now,
]);
$originalAssistantRequestUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/assistant';
$_GET = ['conversation' => (string) $conversationId];
ob_start();
(new App\Http\Controllers\AssistantController())->index();
$assistantHtml = (string) ob_get_clean();
assertTrue(
    str_contains($assistantHtml, 'Assistant') && str_contains($assistantHtml, 'A saved conversation')
        && str_contains($assistantHtml, 'This reply belongs to your account.')
        && str_contains($assistantHtml, 'New chat') && str_contains($assistantHtml, '>Projects<') && str_contains($assistantHtml, 'New project')
        && str_contains($assistantHtml, 'Recent queries')
        && str_contains($assistantHtml, 'class="module-pane-assistant"')
        && !str_contains($assistantHtml, 'class="assistant-history"'),
    'The assistant page must render saved private conversations in the module pane and keep the main chat unobstructed.'
);

$launch = new PlatformLaunchService($pdo, $integrationConfigs, $cipher, $storage);
$requirements = $launch->requirements();
$serverChecks = $launch->serverChecks();
assertTrue(
    array_column($requirements, 'key') === ['claude', 'stripe', 'resend', 'cloudflare_r2', 'terms', 'privacy'],
    'Launch checklist must be Claude for Assistant, Stripe for subscriptions, and Cloudflare R2 for User Storage Drives.'
);
assertTrue(
    array_diff(['php_runtime', 'database', 'migrations', 'web_root'], array_column($serverChecks, 'key')) === []
        && array_filter($serverChecks, static fn (array $check): bool => $check['required']) === [],
    'Server health checks must still cover runtime, database, migrations, and web root without blocking launch.'
);
assertTrue(
    count(array_filter([...$requirements, ...$serverChecks], static fn (array $requirement): bool => $requirement['fix'] === '')) === 0,
    'Every launch checklist item must include repair guidance.'
);
assertTrue(
    count(array_filter($serverChecks, static fn (array $check): bool => !$check['ready'])) === 0,
    'A fully configured local platform must pass the server health checks.'
);
$_SERVER['DOCUMENT_ROOT'] = sys_get_temp_dir();
$webRootRequirement = array_values(array_filter(
    $launch->serverChecks(),
    static fn (array $requirement): bool => $requirement['key'] === 'web_root'
))[0];
assertTrue(!$webRootRequirement['ready'], 'Server health must flag a web root outside public/.');
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__) . '/public';
assertTrue(!$launch->isLaunchReady(), 'Launch must wait until user storage really uses Cloudflare R2.');
$integrationConfigs->save('stripe', ['secret_key' => 'sk_test_rotated_fixture_secret']);
assertTrue(!$launch->isLaunched(), 'An unverified provider must keep the platform from being launch-ready.');

$adminRegistration = new RegistrationService($pdo, $generator, $storage);
$adminBootstrap = new AdminBootstrapService($pdo, $adminRegistration);
assertTrue(
    $adminBootstrap->bootstrap('admin@example.test', 'test-only-admin-password-2026'),
    'Bootstrap must provision a new Super Admin account.'
);
assertTrue(
    !$adminBootstrap->bootstrap('admin@example.test', 'test-only-admin-password-2026'),
    'Admin bootstrap must be idempotent.'
);
$adminAuth = (new AuthenticationService($pdo))->attempt(
    'admin@example.test',
    'test-only-admin-password-2026',
    '192.0.2.20'
);
assertTrue($adminAuth !== null && (bool) $adminAuth['is_admin'], 'Only provisioned admin accounts receive the admin role.');
$pdo->prepare(
    'INSERT INTO admin_users (user_id, role_key, created_at) VALUES (:user_id, :role_key, :created_at)'
)->execute([
    'user_id' => $user['id'],
    'role_key' => 'content_admin',
    'created_at' => gmdate('Y-m-d H:i:s'),
]);
$regularRoleAuth = (new AuthenticationService($pdo))->attempt(
    'test.user@example.com',
    'correct horse battery staple',
    '192.0.2.21'
);
assertTrue($regularRoleAuth !== null && !$regularRoleAuth['is_admin'], 'Non-Super Admin roles must not receive Super Admin access.');
$pdo->prepare('DELETE FROM admin_users WHERE user_id = :user_id')->execute(['user_id' => $user['id']]);

$demoUsers = new DemoUserService($pdo, $registration, $storage);
assertTrue($demoUsers->create(3) === 3 && $demoUsers->count() === 3, 'Admin demo-user creation must create the requested count.');
assertTrue(
    count(array_filter($demoUsers->list(), static fn (array $demo): bool => str_ends_with($demo['email'], '@demo.invalid'))) === 3,
    'Demo accounts must use reserved non-deliverable email addresses.'
);
assertTrue($demoUsers->removeAll() === 3 && $demoUsers->count() === 0, 'Removing demo users must delete all and only marked demo accounts.');

$auth = new AuthenticationService($pdo);
assertTrue(
    $auth->attempt('TEST.USER@example.com', 'correct horse battery staple', '127.0.0.1') !== null,
    'Valid credentials should authenticate case-insensitively by email.'
);
assertTrue(
    $auth->attempt('test.user@example.com', 'incorrect password', '127.0.0.1') === null,
    'Invalid credentials must not authenticate.'
);
for ($attempt = 0; $attempt < 10; $attempt++) {
    assertTrue(
        $auth->attempt('test.user@example.com', 'incorrect password', '192.0.2.10') === null,
        'Incorrect credentials must not authenticate during throttling.'
    );
}
assertTrue(
    $auth->attempt('test.user@example.com', 'correct horse battery staple', '192.0.2.10') === null,
    'Login throttling must block further attempts for the active limit window.'
);
assertTrue(
    $auth->attempt('test.user@example.com', 'correct horse battery staple', '192.0.2.11') !== null,
    'Login throttling must not block a different client address.'
);

// ---------- Account security (email links, password reset, sessions, rate limits, two-factor) ----------
$_SESSION = [];
$appUrlBeforeSecurity = getenv('APP_URL');
putenv('APP_URL='); // No real emails from the test run.
$securityOwner = $teamTestUser('security.owner@example.com', 'Sec', 'Owner');
$securityOther = $teamTestUser('security.other@example.com', 'Other', 'Person');
$tokens = new App\Services\AccountTokenService($pdo);
$oneTimeToken = $tokens->issue($securityOwner['id'], App\Services\AccountTokenService::RESET_PASSWORD, 3600);
assertTrue(
    $tokens->consume(App\Services\AccountTokenService::RESET_PASSWORD, $oneTimeToken)['user_id'] === $securityOwner['id']
        && $tokens->consume(App\Services\AccountTokenService::RESET_PASSWORD, $oneTimeToken) === null
        && $tokens->consume(App\Services\AccountTokenService::VERIFY_EMAIL, $tokens->issue($securityOwner['id'], App\Services\AccountTokenService::RESET_PASSWORD, 3600)) === null,
    'Email links must work once, and only for the purpose they were made for.'
);
$expiredToken = $tokens->issue($securityOwner['id'], App\Services\AccountTokenService::RESET_PASSWORD, 3600);
$pdo->exec("UPDATE account_tokens SET expires_at = '2000-01-01 00:00:00'");
assertTrue($tokens->consume(App\Services\AccountTokenService::RESET_PASSWORD, $expiredToken) === null, 'Expired links must be refused.');
assertTrue(
    (int) $pdo->query("SELECT COUNT(*) FROM account_tokens WHERE token_hash = '" . $expiredToken . "'")->fetchColumn() === 0,
    'Only hashes of email-link tokens may be stored.'
);

$accountEmails = new App\Services\AccountEmailService($pdo);
$tokensBefore = (int) $pdo->query('SELECT COUNT(*) FROM account_tokens')->fetchColumn();
$accountEmails->requestPasswordReset('nobody.here@example.com');
assertTrue(
    (int) $pdo->query('SELECT COUNT(*) FROM account_tokens')->fetchColumn() === $tokensBefore,
    'Asking to reset an unknown email must quietly do nothing (no account enumeration).'
);

$sessions = new App\Services\SessionService($pdo);
$sessions->start($securityOwner['id']);
$ownerSessionKey = $_SESSION['_session_key'];
assertTrue($sessions->isValid($securityOwner['id']), 'A new session must be valid.');
assertTrue(!$sessions->isValid($securityOther['id']), 'A session must not be usable for another account.');
$_SESSION = [];
$sessions->start($securityOther['id']);
$otherSessionId = (int) $pdo->query('SELECT id FROM user_sessions WHERE user_id = ' . (int) $securityOther['id'])->fetchColumn();
$_SESSION = ['_session_key' => $ownerSessionKey];
assertTrue(!$sessions->revoke($securityOwner['id'], $otherSessionId), 'Members must not be able to sign out another member\'s session (IDOR).');
$_SESSION = ['_session_key' => 'x'];
assertTrue(!$sessions->isValid($securityOwner['id']), 'An unknown session key must be refused.');
$_SESSION = ['_session_key' => $ownerSessionKey];
$resetToken = $tokens->issue($securityOwner['id'], App\Services\AccountTokenService::RESET_PASSWORD, 3600);
$shortRejected = false;
try {
    $accountEmails->resetPassword($resetToken, 'short');
} catch (InvalidArgumentException) {
    $shortRejected = true;
}
assertTrue($shortRejected, 'Password reset must enforce the password length rule.');
assertTrue($accountEmails->resetPassword($resetToken, 'A-brand-new-password-42') === $securityOwner['id'], 'A valid reset link must set the new password.');
$newHash = (string) $pdo->query('SELECT password_hash FROM users WHERE id = ' . (int) $securityOwner['id'])->fetchColumn();
assertTrue(
    password_verify('A-brand-new-password-42', $newHash) && !$sessions->isValid($securityOwner['id'])
        && $accountEmails->resetPassword($resetToken, 'Another-password-123') === null,
    'A password reset must change the password, sign out every session, and not work twice.'
);

$pdo->prepare('UPDATE users SET email_verified_at = NULL WHERE id = :id')->execute(['id' => $securityOther['id']]);
assertTrue(!$accountEmails->isVerified($securityOther['id']), 'New members start unverified.');
$verifyToken = $tokens->issue($securityOther['id'], App\Services\AccountTokenService::VERIFY_EMAIL, 3600, $securityOther['email']);
$pdo->prepare('UPDATE users SET email = :email WHERE id = :id')->execute(['email' => 'changed.other@example.com', 'id' => $securityOther['id']]);
assertTrue($accountEmails->confirm($verifyToken) === null && !$accountEmails->isVerified($securityOther['id']),
    'A confirmation link must only confirm the address it was sent to.');
$verifyToken = $tokens->issue($securityOther['id'], App\Services\AccountTokenService::VERIFY_EMAIL, 3600, 'changed.other@example.com');
assertTrue($accountEmails->confirm($verifyToken) === $securityOther['id'] && $accountEmails->isVerified($securityOther['id']),
    'A valid confirmation link must mark the email verified.');

$limiter = new App\Services\RateLimiter($pdo);
$limitBucket = App\Services\RateLimiter::key('test', 'bucket');
assertTrue(
    $limiter->attempt($limitBucket, 3, 60) && $limiter->attempt($limitBucket, 3, 60) && $limiter->attempt($limitBucket, 3, 60)
        && !$limiter->attempt($limitBucket, 3, 60),
    'Rate limits must refuse attempts past the limit.'
);

$previousAppKey = getenv('APP_KEY');
if (!is_string($previousAppKey) || $previousAppKey === '') {
    putenv('APP_KEY=base64:' . base64_encode(random_bytes(32)));
}
$twoFactor = new App\Services\TwoFactorService($pdo);
$secret = App\Services\TwoFactorService::newSecret();
$wrongCodeRejected = false;
try {
    $twoFactor->enable($securityOwner['id'], $secret, '000000' === App\Services\TwoFactorService::codeAt($secret, intdiv(time(), 30)) ? '111111' : '000000');
} catch (InvalidArgumentException) {
    $wrongCodeRejected = true;
}
assertTrue($wrongCodeRejected && !$twoFactor->isEnabled($securityOwner['id']), 'Two-factor must not turn on without a correct code.');
$recovery = $twoFactor->enable($securityOwner['id'], $secret, App\Services\TwoFactorService::codeAt($secret, intdiv(time(), 30)));
$storedSecret = (string) $pdo->query('SELECT two_factor_secret FROM users WHERE id = ' . (int) $securityOwner['id'])->fetchColumn();
assertTrue($twoFactor->isEnabled($securityOwner['id']) && count($recovery) === 8 && !str_contains($storedSecret, $secret),
    'Two-factor must turn on with a correct code, give 8 recovery codes and store the secret encrypted.');
assertTrue(
    $twoFactor->verify($securityOwner['id'], App\Services\TwoFactorService::codeAt($secret, intdiv(time(), 30))) === null,
    'A two-factor code must not work twice (replay).'
);
assertTrue(
    $twoFactor->verify($securityOwner['id'], App\Services\TwoFactorService::codeAt($secret, intdiv(time(), 30) + 1)) === 'code'
        && $twoFactor->verify($securityOther['id'], App\Services\TwoFactorService::codeAt($secret, intdiv(time(), 30) + 1)) === null,
    'A fresh two-factor code must work for its own account only.'
);
assertTrue(
    $twoFactor->verify($securityOwner['id'], strtolower($recovery[0])) === 'recovery'
        && $twoFactor->verify($securityOwner['id'], $recovery[0]) === null
        && $twoFactor->recoveryCodesLeft($securityOwner['id']) === 7,
    'Each recovery code must work exactly once.'
);
$twoFactor->disable($securityOwner['id']);
assertTrue(!$twoFactor->isEnabled($securityOwner['id']), 'Two-factor must turn off.');
if (!is_string($previousAppKey) || $previousAppKey === '') {
    putenv('APP_KEY');
}
(new App\Services\SecurityEventService($pdo))->log($securityOwner['id'], 'password.changed');
assertTrue(
    (new App\Services\SecurityEventService($pdo))->recentForUser($securityOwner['id'])[0]['event_type'] === 'password.changed'
        && !in_array('password.changed', array_column((new App\Services\SecurityEventService($pdo))->recentForUser($securityOther['id']), 'event_type'), true),
    'Security events must be recorded per account and never shown to other members.'
);
$_SESSION = [];
putenv('APP_URL=' . (is_string($appUrlBeforeSecurity) ? $appUrlBeforeSecurity : ''));

// ---------- Central permissions (Gate + Policies) and team management ----------
$permTeams = new TeamService($pdo);
$permDrives = new App\Services\StorageDriveService($pdo, $storage);
$makeHost = static function (string $email, string $first) use ($teamTestUser, $pdo, $permTeams): array {
    $host = $teamTestUser($email, $first, 'Host');
    $pdo->prepare("UPDATE memberships SET plan_key = 'pro', status = 'active' WHERE user_id = :id")->execute(['id' => $host['id']]);
    $permTeams->createTeam($host['id']);

    return $host;
};
$joinTeam = static function (array $host, string $email, string $first) use ($teamTestUser, $pdo, $permTeams): array {
    $member = $teamTestUser($email, $first, 'Member');
    $permTeams->invite($host['id'], $email);
    $invitationId = (int) $pdo->query("SELECT id FROM team_invitations WHERE email = '" . $email . "'")->fetchColumn();
    $permTeams->acceptInvitation($member['id'], $invitationId);

    return $member;
};
$pdo->exec("UPDATE membership_plans SET team_seats = 5 WHERE plan_key = 'pro'");
$hostA = $makeHost('perm.host.a@example.com', 'Alice');
$managerA = $joinTeam($hostA, 'perm.manager@example.com', 'Manny');
$memberA = $joinTeam($hostA, 'perm.member@example.com', 'Mo');
$viewerA = $joinTeam($hostA, 'perm.viewer@example.com', 'Vi');
$hostB = $makeHost('perm.host.b@example.com', 'Bob');
$outsiderB = $joinTeam($hostB, 'perm.outsider@example.com', 'Oz');
$teamA = $permTeams->membership($hostA['id'])['team_id'];
$asUser = static fn (array $account, bool $admin = false): array => ['id' => $account['id'], 'is_admin' => $admin, 'email' => $account['email']];
$memberRow = static fn (array $account) => $permTeams->member($teamA, $account['id']);

assertTrue(
    $permTeams->membership($memberA['id'])['member_role'] === 'member' && $permTeams->membership($memberA['id'])['status'] === 'active',
    'Existing and new team members must start as active Members.'
);
assertTrue(App\Auth\Gate::denies($asUser($hostA), 'not.a.real.ability') && App\Auth\Gate::denies(null, 'team.manage', $teamA),
    'Unknown abilities and signed-out visitors must always be denied.');

// Only the Host can make Managers; Managers manage Members and Viewers, never the Host, other Managers or themselves.
assertTrue(
    App\Auth\Gate::allows($asUser($hostA), 'team.member.role', $memberRow($managerA), 'manager')
        && !App\Auth\Gate::allows($asUser($memberA), 'team.member.role', $memberRow($viewerA), 'viewer'),
    'Only Hosts may assign the Manager role, and Members may not change roles.'
);
$permTeams->setMemberRole($hostA['id'], $teamA, $managerA['id'], 'manager');
$permTeams->setMemberRole($hostA['id'], $teamA, $viewerA['id'], 'viewer');
assertTrue(
    App\Auth\Gate::allows($asUser($managerA), 'team.manage', $teamA)
        && App\Auth\Gate::allows($asUser($managerA), 'team.member.manage', $memberRow($memberA))
        && !App\Auth\Gate::allows($asUser($managerA), 'team.member.role', $memberRow($memberA), 'manager')
        && !App\Auth\Gate::allows($asUser($managerA), 'team.member.manage', $memberRow($managerA))
        && !App\Auth\Gate::allows($asUser($managerA), 'team.member.manage', $permTeams->member($teamA, $hostA['id'])),
    'Managers must manage Members and Viewers only, never the Host, themselves or the Manager role.'
);
assertTrue(
    !App\Auth\Gate::allows($asUser($memberA), 'team.manage', $teamA) && !App\Auth\Gate::allows($asUser($viewerA), 'team.activity.view', $teamA),
    'Members and Viewers must not manage the team or see its activity.'
);
assertTrue(
    $permTeams->member($permTeams->membership($hostB['id'])['team_id'], $memberA['id']) === null
        && !App\Auth\Gate::allows($asUser($hostB), 'team.member.manage', $memberRow($memberA))
        && !App\Auth\Gate::allows($asUser($hostB), 'team.manage', $teamA),
    'A Host must never be able to manage another Host\'s team or members (cross-account).'
);

// Storage: write access, Viewers read-only, other teams locked out.
$driveA = (int) $pdo->query('SELECT id FROM storage_drives WHERE owner_user_id = ' . (int) $hostA['id'] . ' AND drive_number = 1')->fetchColumn();
$permDrives->setDriveAccess($hostA['id'], $driveA, $memberA['id'], 'write');
$permDrives->setDriveAccess($hostA['id'], $driveA, $viewerA['id'], 'write');
$memberDrive = $permDrives->driveForUser($memberA['id'], $driveA);
$viewerDrive = $permDrives->driveForUser($viewerA['id'], $driveA);
assertTrue(
    App\Auth\Gate::allows($asUser($memberA), 'storage.write', $memberDrive)
        && $viewerDrive['access_permission'] === 'read'
        && App\Auth\Gate::allows($asUser($viewerA), 'storage.view', $viewerDrive)
        && !App\Auth\Gate::allows($asUser($viewerA), 'storage.write', $viewerDrive)
        && !$permDrives->canWriteDrive($viewerDrive),
    'Viewers must only read shared drives even when given write access; Members with write access may write.'
);
assertTrue(
    App\Auth\Gate::allows($asUser($hostA), 'storage.manage', $permDrives->driveForUser($hostA['id'], $driveA))
        && !App\Auth\Gate::allows($asUser($memberA), 'storage.manage', $memberDrive),
    'Only the owning Host may manage a drive\'s access.'
);
$crossDriveBlocked = false;
try {
    $permDrives->driveForUser($outsiderB['id'], $driveA);
} catch (InvalidArgumentException) {
    $crossDriveBlocked = true;
}
$hostBDriveBlocked = false;
try {
    $permDrives->driveForUser($hostB['id'], $driveA);
} catch (InvalidArgumentException) {
    $hostBDriveBlocked = true;
}
assertTrue($crossDriveBlocked && $hostBDriveBlocked, 'Members and Hosts of other teams must never open another Host\'s private drive.');

// Suspension: keeps the seat, removes all access, and resuming restores it.
$permTeams->setSuspended($managerA['id'], $teamA, $memberA['id'], true);
$suspendedDriveBlocked = false;
try {
    $permDrives->driveForUser($memberA['id'], $driveA);
} catch (InvalidArgumentException) {
    $suspendedDriveBlocked = true;
}
assertTrue(
    $suspendedDriveBlocked && $permDrives->drivesForUser($memberA['id']) === []
        && $permTeams->activeTeamHostIdForUser($memberA['id']) === null
        && !$permTeams->sameTeam($memberA['id'], $hostA['id']) && !$permTeams->sameTeam($hostA['id'], $memberA['id'])
        && $permTeams->membership($memberA['id']) !== null,
    'Suspended members must keep their seat but lose drives, messaging and every other team resource.'
);
$permTeams->setSuspended($hostA['id'], $teamA, $memberA['id'], false);
assertTrue(
    $permDrives->driveForUser($memberA['id'], $driveA)['access_permission'] === 'write' && $permTeams->sameTeam($memberA['id'], $hostA['id']),
    'Resuming a member must restore their access.'
);

// Removal clears every permission on the team's resources.
$permTeams->removeMember($hostA['id'], $teamA, $memberA['id']);
assertTrue(
    $permTeams->membership($memberA['id']) === null
        && (int) $pdo->query('SELECT COUNT(*) FROM storage_drive_access WHERE user_id = ' . (int) $memberA['id'])->fetchColumn() === 0,
    'Removing a member must take them off the team and delete their drive access.'
);
$removeHostBlocked = false;
try {
    $permTeams->removeMember($managerA['id'], $teamA, $hostA['id']);
} catch (InvalidArgumentException) {
    $removeHostBlocked = true;
}
assertTrue($removeHostBlocked && $permTeams->membership($hostA['id']) !== null, 'The Host can never be removed from their own team.');
$activityActions = array_column($permTeams->activity($teamA), 'action');
assertTrue(
    in_array('member.removed', $activityActions, true) && in_array('member.suspended', $activityActions, true)
        && in_array('member.role', $activityActions, true) && $permTeams->activity($permTeams->membership($hostB['id'])['team_id']) === [],
    'Team activity must record role changes, suspensions and removals, per team.'
);

// Administrators and Authorized Developers.
$roles = new App\Services\RoleService($pdo);
assertTrue(App\Auth\Gate::allows($asUser($hostA, true), 'admin.access') && !App\Auth\Gate::allows($asUser($hostA), 'admin.access'),
    'Only administrators may open admin tools.');
assertTrue(!App\Auth\Gate::allows($asUser($hostA, true), 'storage.view', ['access_permission' => null]),
    'Administrators must not get members\' private storage through the Gate.');
assertTrue(!App\Auth\Gate::allows($asUser($hostB), 'developer.access'), 'Members without ONSLO Developer or the developer role are not developers.');
$roles->grant($hostB['id'], App\Services\RoleService::DEVELOPER, null);
assertTrue(App\Auth\Gate::allows($asUser($hostB), 'developer.access'), 'Authorized Developers must get developer tools.');
$roles->revoke($hostB['id'], App\Services\RoleService::DEVELOPER);
$developerAppId = (int) $pdo->query("SELECT id FROM appzone_items WHERE launch_url = '/developer'")->fetchColumn();
$pdo->prepare('INSERT INTO appzone_installs (app_id, user_id, installed_at) VALUES (:app, :user, :now)')
    ->execute(['app' => $developerAppId, 'user' => $hostB['id'], 'now' => gmdate('Y-m-d H:i:s')]);
assertTrue(App\Auth\Gate::allows($asUser($hostB), 'developer.access'), 'Without approval required, installing ONSLO Developer is enough (as before).');
$roles->setDeveloperApprovalRequired(true);
assertTrue(!App\Auth\Gate::allows($asUser($hostB), 'developer.access'), 'With approval required, only Authorized Developers get developer tools.');
$roles->setDeveloperApprovalRequired(false);
assertTrue(
    App\Auth\Gate::allows($asUser($hostA), 'plan.feature', 'paid_app_downloads') === (new MembershipPlanService($pdo))->allows($hostA['id'], 'paid_app_downloads'),
    'Plan features must be checked through the Gate.'
);
$pdo->exec("UPDATE membership_plans SET team_seats = 3 WHERE plan_key = 'pro'");

// ---------- Storage and Assistant usage limits ----------
$usageUser = $teamTestUser('usage.limits@example.com', 'Usage', 'Limits');
$usageMember = ['id' => $usageUser['id'], 'is_admin' => false];
$pdo->prepare(
    'INSERT INTO ai_budgets (user_id, budget_cents, spent_cents, period_starts_at, created_at, updated_at, budget_tokens, spent_tokens, purchased_tokens)
     VALUES (:user_id, 0, 0, :period, :now, :now, 1000, 0, 0)'
)->execute(['user_id' => $usageUser['id'], 'period' => gmdate('Y-m-01 00:00:00'), 'now' => gmdate('Y-m-d H:i:s')]);
$usage = new App\Services\UsageLimitService($pdo);
$setStorage = static function (int $percent) use ($pdo, $usageUser): void {
    $pdo->prepare('UPDATE storage_accounts SET quota_bytes = 1000, used_bytes = :used WHERE user_id = :id')->execute(['used' => $percent * 10, 'id' => $usageUser['id']]);
};
$setTokens = static function (int $spent) use ($pdo, $usageUser): void {
    $pdo->prepare('UPDATE ai_budgets SET spent_tokens = :spent WHERE user_id = :id')->execute(['spent' => $spent, 'id' => $usageUser['id']]);
};
$setStorage(50);
assertTrue($usage->alertFor($usageMember, true, '') === null, 'Below 80% there must be no warning.');
$setStorage(85);
assertTrue(
    $usage->alertFor($usageMember, true, '')['level'] === 80
        && $usage->alertFor($usageMember, false, 'storage') === null && $usage->alertFor($usageMember, false, '') === null,
    'From 80% the warning must show at sign-in only.'
);
$setStorage(92);
assertTrue(
    $usage->alertFor($usageMember, false, 'storage')['level'] === 90 && $usage->alertFor($usageMember, false, 'assistant') === null
        && $usage->alertFor($usageMember, false, '') === null,
    'From 90% the warning must also show every time the member opens Storage.'
);
$setStorage(99);
assertTrue($usage->alertFor($usageMember, false, 'storage')['level'] === 98 && !$usage->isBlocked($usageMember, 'storage'),
    'From 98% the final warning must show, but Storage stays open.');
$setStorage(100);
assertTrue(
    $usage->isBlocked($usageMember, 'storage') && !$usage->isBlocked($usageMember, 'assistant')
        && !$usage->isBlocked(['id' => $usageUser['id'], 'is_admin' => true], 'storage'),
    'At 100% storage, Storage (not the Assistant) must be blocked for members, never for admins.'
);
$setStorage(10);
$setTokens(950);
assertTrue($usage->alertFor($usageMember, false, 'assistant')['resource'] === 'tokens' && $usage->alertFor($usageMember, false, 'assistant')['level'] === 90,
    'Assistant token use must be warned about on the Assistant page from 90%.');
$setTokens(1000);
assertTrue($usage->isBlocked($usageMember, 'assistant') && !$usage->isBlocked($usageMember, 'storage'),
    'With every Assistant token used, the Assistant must be blocked.');

$usage->alertFor($usageMember, false, '');
assertTrue($pdo->query('SELECT usage_blocked_since FROM users WHERE id = ' . (int) $usageUser['id'])->fetchColumn() !== null,
    'Reaching 100% must record when the account was blocked.');
$pdo->prepare('UPDATE users SET usage_blocked_since = :old WHERE id = :id')->execute(['old' => gmdate('Y-m-d H:i:s', time() - 29 * 86400), 'id' => $usageUser['id']]);
assertTrue($usage->sweep() === 0, 'Accounts blocked for under 30 days must not be flagged.');
$pdo->prepare('UPDATE users SET usage_blocked_since = :old WHERE id = :id')->execute(['old' => gmdate('Y-m-d H:i:s', time() - 31 * 86400), 'id' => $usageUser['id']]);
assertTrue(
    $usage->sweep() === 1 && in_array($usageUser['id'], array_map('intval', array_column($usage->flaggedAccounts(), 'id')), true)
        && (int) $pdo->query('SELECT COUNT(*) FROM users WHERE id = ' . (int) $usageUser['id'])->fetchColumn() === 1,
    'After 30 days at 100% the account must be flagged for admin review, and never deleted automatically.'
);
$setTokens(100);
$usage->alertFor($usageMember, false, '');
assertTrue(
    $pdo->query('SELECT deletion_flagged_at FROM users WHERE id = ' . (int) $usageUser['id'])->fetchColumn() === null
        && $pdo->query('SELECT usage_blocked_since FROM users WHERE id = ' . (int) $usageUser['id'])->fetchColumn() === null,
    'Once the member is back under 100%, the block and the deletion flag must clear.'
);

// ---------- Account page: name, picture, email change, preferences ----------
$accountRoot = sys_get_temp_dir() . '/onslo-account-test-' . bin2hex(random_bytes(4));
mkdir($accountRoot . '/var', 0700, true);
$profiles = new App\Services\AccountProfileService($pdo, $accountRoot);
$accountOwner = $teamTestUser('account.owner@example.com', 'Acc', 'Owner');
$pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id')->execute(['hash' => password_hash('Account-Pass-123!', PASSWORD_DEFAULT), 'id' => $accountOwner['id']]);
$profiles->updateName($accountOwner['id'], '  Ada ', ' Lovelace ');
$nameRejected = false;
try {
    $profiles->updateName($accountOwner['id'], '', 'X');
} catch (InvalidArgumentException) {
    $nameRejected = true;
}
assertTrue(
    $pdo->query('SELECT first_name || \' \' || last_name FROM users WHERE id = ' . (int) $accountOwner['id'])->fetchColumn() === 'Ada Lovelace' && $nameRejected,
    'Members must be able to change their name, and empty names must be refused.'
);

if (App\Services\AccountProfileService::picturesSupported()) {
    $image = imagecreatetruecolor(400, 300);
    imagefill($image, 0, 0, imagecolorallocate($image, 30, 120, 200));
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();
    $profiles->storeAvatar($accountOwner['id'], $png);
    $stored = @getimagesize($profiles->avatarPath($accountOwner['id']));
    assertTrue(is_array($stored) && $stored[0] === 256 && $stored[1] === 256 && $stored[2] === IMAGETYPE_JPEG
        && $pdo->query('SELECT avatar_updated_at FROM users WHERE id = ' . (int) $accountOwner['id'])->fetchColumn() !== null,
        'Profile pictures must be cropped to a 256×256 JPEG and recorded.');
    $notImage = false;
    try {
        $profiles->storeAvatar($accountOwner['id'], '<?php echo "not a picture"; ?>');
    } catch (InvalidArgumentException) {
        $notImage = true;
    }
    assertTrue($notImage, 'Files that are not pictures must be refused as profile pictures.');
    $profiles->removeAvatar($accountOwner['id']);
    assertTrue(!is_file($profiles->avatarPath($accountOwner['id'])), 'Removing a profile picture must delete it.');
}
assertTrue(
    $profiles->canViewAvatar(['id' => $accountOwner['id'], 'is_admin' => false], $accountOwner['id'])
        && $profiles->canViewAvatar(['id' => $hostA['id'], 'is_admin' => false], $managerA['id'])
        && !$profiles->canViewAvatar(['id' => $hostB['id'], 'is_admin' => false], $managerA['id'])
        && $profiles->canViewAvatar(['id' => $hostB['id'], 'is_admin' => true], $managerA['id']),
    'Profile pictures must be visible to the owner, their team and admins only.'
);

$appUrlBeforeAccount = getenv('APP_URL');
putenv('APP_URL=https://onsloai.test');
$wrongPassword = false;
try {
    $profiles->requestEmailChange($accountOwner['id'], 'ada.new@example.com', 'wrong-password');
} catch (InvalidArgumentException) {
    $wrongPassword = true;
}
assertTrue($wrongPassword, 'Changing email must require the current password.');
$tokensBeforeTaken = (int) $pdo->query("SELECT COUNT(*) FROM account_tokens WHERE purpose = 'change_email'")->fetchColumn();
$profiles->requestEmailChange($accountOwner['id'], 'perm.host.b@example.com', 'Account-Pass-123!');
assertTrue((int) $pdo->query("SELECT COUNT(*) FROM account_tokens WHERE purpose = 'change_email'")->fetchColumn() === $tokensBeforeTaken,
    'Asking for an email that is already taken must quietly do nothing (no account enumeration).');
$profiles->requestEmailChange($accountOwner['id'], 'Ada.New@example.com', 'Account-Pass-123!');
assertTrue($pdo->query('SELECT email FROM users WHERE id = ' . (int) $accountOwner['id'])->fetchColumn() === 'account.owner@example.com',
    'The email must not change until the new address confirms.');
$changeToken = (new App\Services\AccountTokenService($pdo))->issue($accountOwner['id'], 'change_email', 3600, 'ada.new@example.com');
assertTrue(
    $profiles->confirmEmailChange($changeToken) === $accountOwner['id']
        && $pdo->query('SELECT email FROM users WHERE id = ' . (int) $accountOwner['id'])->fetchColumn() === 'ada.new@example.com'
        && $profiles->confirmEmailChange($changeToken) === null,
    'Confirming the link must change the email once.'
);
$raceToken = (new App\Services\AccountTokenService($pdo))->issue($accountOwner['id'], 'change_email', 3600, 'perm.host.a@example.com');
assertTrue($profiles->confirmEmailChange($raceToken) === null, 'An address taken after the link was sent must not be assigned.');
putenv('APP_URL=' . (is_string($appUrlBeforeAccount) ? $appUrlBeforeAccount : ''));

$profiles->savePreferences($accountOwner['id'], ['theme' => 'light', 'notify_team_email' => false]);
$savedPreferences = $profiles->preferences($accountOwner['id']);
assertTrue($savedPreferences['theme'] === 'light' && !$profiles->wantsEmail($accountOwner['id'], 'notify_team_email')
    && $profiles->wantsEmail($accountOwner['id'], 'notify_usage_email'), 'Theme and notification preferences must be saved per member.');

$accountUsage = new App\Services\UsageLimitService($pdo);
$accountUsage->emailAtThresholds($accountOwner['id'], ['worst' => 92, 'worst_resource' => 'storage', 'storage' => 92, 'tokens' => 0, 'blocked' => false]);
$afterNinety = (int) ($profiles->preferences($accountOwner['id'])['usage_emailed_level'] ?? 0);
$accountUsage->emailAtThresholds($accountOwner['id'], ['worst' => 95, 'worst_resource' => 'storage', 'storage' => 95, 'tokens' => 0, 'blocked' => false]);
$accountUsage->emailAtThresholds($accountOwner['id'], ['worst' => 100, 'worst_resource' => 'storage', 'storage' => 100, 'tokens' => 0, 'blocked' => true]);
$afterFull = (int) ($profiles->preferences($accountOwner['id'])['usage_emailed_level'] ?? 0);
$accountUsage->emailAtThresholds($accountOwner['id'], ['worst' => 40, 'worst_resource' => 'storage', 'storage' => 40, 'tokens' => 0, 'blocked' => false]);
assertTrue($afterNinety === 90 && $afterFull === 100 && (int) ($profiles->preferences($accountOwner['id'])['usage_emailed_level'] ?? 0) === 0,
    'Usage emails must go out once at 90% and once at 100%, and reset when usage drops below 80%.');
@unlink($accountRoot . '/var/avatars/' . $accountOwner['id'] . '.jpg');
@rmdir($accountRoot . '/var/avatars');
@rmdir($accountRoot . '/var');
@rmdir($accountRoot);

$adminStorage = $pdo->prepare('SELECT storage_key FROM storage_accounts WHERE user_id = :user_id');
$adminStorage->execute(['user_id' => $adminAuth['id']]);
$storage->removeForUser((string) $adminStorage->fetchColumn());
$extraDriveKeys = $pdo->prepare(
    'SELECT storage_key FROM storage_drives WHERE owner_user_id = :user_id AND drive_number > 1'
);
$extraDriveKeys->execute(['user_id' => $user['id']]);
foreach ($extraDriveKeys->fetchAll(PDO::FETCH_COLUMN) as $storageKey) {
    $storage->removeForUser((string) $storageKey);
}
$storage->removeForUser('UCSD-' . $user['user_id'] . '-001');
assertTrue(!file_exists($storagePath), 'A provisioned user storage directory must be removable during account cleanup.');
rmdir($storageRoot . '/ACSD-73h5ZXp1Q');
rmdir($storageRoot);
putenv('GARWIN_STORAGE_PATH');
putenv('APP_KEY');
putenv('APP_URL');
putenv('SESSION_SECURE_COOKIE');
putenv('APP_DEBUG');

require __DIR__ . '/r2.php';
require __DIR__ . '/assistant.php';
require __DIR__ . '/terminal.php';
require __DIR__ . '/builder.php';
fwrite(STDOUT, "All foundation tests passed.\n");
