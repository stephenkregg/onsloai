<?php

declare(strict_types=1);

$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$assetPath = is_string($requestPath) ? urldecode($requestPath) : '/';
$publicRoot = __DIR__;
$candidate = realpath($publicRoot . $assetPath);

if (
    (str_starts_with($assetPath, '/assets/') || str_starts_with($assetPath, '/uploads/appzone/') || str_starts_with($assetPath, '/downloads/') || in_array($assetPath, ['/favicon.svg', '/favicon-32.png', '/favicon-192.png', '/favicon-512.png', '/apple-touch-icon.png', '/site.webmanifest'], true))
    && is_string($candidate)
    && str_starts_with($candidate, $publicRoot . DIRECTORY_SEPARATOR)
    && is_file($candidate)
) {
    $extension = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
    $contentTypes = [
        'css' => 'text/css',
        'js' => 'application/javascript',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'app' => 'application/zip',
        'webmanifest' => 'application/manifest+json',
    ];
    header('Content-Type: ' . ($contentTypes[$extension] ?? 'application/octet-stream'));
    header('Cache-Control: public, max-age=3600');
    readfile($candidate);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

$secureCookie = App\Support\Env::bool('SESSION_SECURE_COOKIE')
    || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_name('garwinai_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $secureCookie,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(self)');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self' https://api.open-meteo.com https://geocoding-api.open-meteo.com; form-action 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'");

set_exception_handler(static function (Throwable $exception): void {
    error_log((string) $exception);
    http_response_code(500);
    if (App\Support\Env::bool('APP_DEBUG')) {
        echo '<pre>' . e($exception->getMessage()) . '</pre>';
        return;
    }

    echo 'Something went wrong. Please try again later.';
});

$auth = new App\Http\Controllers\AuthController();
$dashboard = new App\Http\Controllers\DashboardController();
$appZone = new App\Http\Controllers\AppZoneController();
$settings = new App\Http\Controllers\SettingsController();
$storage = new App\Http\Controllers\StorageController();
$calendar = new App\Http\Controllers\CalendarController();
$assistant = new App\Http\Controllers\AssistantController();
$wordbase = new App\Http\Controllers\WordbaseController();
$developer = new App\Http\Controllers\DeveloperController();
$home = new App\Http\Controllers\HomeController();
$admin = new App\Http\Controllers\AdminController();
$support = new App\Http\Controllers\SupportController();
$remoteView = new App\Http\Controllers\RemoteViewController();
$billing = new App\Http\Controllers\BillingController();
$messenger = new App\Http\Controllers\MessengerController();
$team = new App\Http\Controllers\TeamController();
$navigation = new App\Http\Controllers\NavigationController();
$router = new App\Http\Router();
$router->get('/', [$home, 'index']);
$router->get('/terms', [$home, 'terms']);
$router->get('/privacy', [$home, 'privacy']);
$router->get('/register', [$auth, 'showRegister']);
$router->post('/register', [$auth, 'register']);
$router->get('/login', [$auth, 'showLogin']);
$router->post('/login', [$auth, 'login']);
$router->post('/logout', [$auth, 'logout']);
$router->get('/billing', [$billing, 'index']);
$router->post('/billing/checkout', [$billing, 'checkout']);
$router->post('/billing/ai-tokens/checkout', [$billing, 'purchaseAiTokens']);
$router->post('/billing/storage/checkout', [$billing, 'purchaseStoragePackage']);
$router->post('/billing/portal', [$billing, 'portal']);
$router->post('/webhooks/stripe', [$billing, 'webhook']);
$router->get('/dashboard', [$dashboard, 'index']);
$router->post('/dashboard/layout', [$dashboard, 'saveLayout']);
$router->post('/dashboard/windows', [$dashboard, 'addWindow']);
$router->get('/settings', [$settings, 'index']);
$router->post('/settings', [$settings, 'save']);
$router->post('/settings/theme', [$settings, 'saveTheme']);
$router->get('/design-system', [new App\Http\Controllers\DesignSystemController(), 'index']);
$router->get('/storage', [$storage, 'index']);
$router->post('/storage/drives', [$storage, 'createDrive']);
$router->post('/storage/drives/rename', [$storage, 'renameDrive']);
$router->post('/storage/drives/duplicate', [$storage, 'duplicateDrive']);
$router->post('/storage/drives/access', [$storage, 'updateDriveAccess']);
$router->post('/storage/folders', [$storage, 'createFolder']);
$router->post('/storage/folders/delete', [$storage, 'deleteFolder']);
$router->post('/storage/folders/action', [$storage, 'folderAction']);
$router->get('/storage/folders/info', [$storage, 'folderInfo']);
$router->post('/storage/folders/permissions', [$storage, 'saveFolderPermissions']);
$router->get('/storage/view', [$storage, 'view']);
$router->post('/storage/view-mode', [$storage, 'saveViewMode']);
$router->post('/storage/upload', [$storage, 'upload']);
$router->get('/storage/download', [$storage, 'download']);
$router->post('/storage/delete', [$storage, 'deleteFile']);
$router->get('/calendar', [$calendar, 'index']);
$router->post('/calendar/calendars', [$calendar, 'createCalendar']);
$router->post('/calendar/calendars/name', [$calendar, 'nameCalendar']);
$router->post('/calendar/calendars/manage', [$calendar, 'manageCalendar']);
$router->post('/calendar/calendars/access', [$calendar, 'updateCalendarAccess']);
$router->post('/calendar/events', [$calendar, 'save']);
$router->post('/calendar/events/delete', [$calendar, 'delete']);
$router->get('/assistant', [$assistant, 'index']);
$router->post('/assistant/send', [$assistant, 'send']);
$router->post('/assistant/rename', [$assistant, 'rename']);
$router->post('/assistant/delete', [$assistant, 'delete']);
$router->get('/developer', [$developer, 'index']);
$router->post('/developer/apps/create', [$developer, 'createApp']);
$router->post('/developer/apps/upload', [$developer, 'uploadPackage']);
$router->get('/appzone/app', [$appZone, 'openPackage']);
$router->post('/apps/upload', [$appZone, 'uploadPrivateApp']);
$router->get('/appzone/document', [$appZone, 'packageDocument']);
$router->post('/developer/apps/premium', [$developer, 'upgradeAppToPremium']);
$router->get('/messenger', [$messenger, 'index']);
$router->get('/messenger/message', [$messenger, 'show']);
$router->get('/messenger/compose', [$messenger, 'compose']);
$router->post('/messenger/send', [$messenger, 'send']);
$router->post('/messenger/trash', [$messenger, 'trash']);
$router->post('/messenger/empty-trash', [$messenger, 'emptyTrash']);
$router->get('/team', [$team, 'index']);
$router->post('/team/create', [$team, 'create']);
$router->post('/team/invite', [$team, 'invite']);
$router->post('/team/invite/phone', [$team, 'invitePhone']);
$router->get('/team/invitations/phone', [$team, 'phoneInvitation']);
$router->get('/team/phone-invite', [$team, 'phoneInvitation']);
$router->post('/team/invitations/phone/accept', [$team, 'acceptPhoneInvitation']);
$router->post('/team/invitations/phone/cancel', [$team, 'cancelPhoneInvitation']);
$router->post('/team/accept', [$team, 'accept']);
$router->post('/team/invitations/decline', [$team, 'declineInvitation']);
$router->post('/team/invitations/cancel', [$team, 'cancelInvitation']);
$router->post('/team/invitations/resend', [$team, 'resendInvitation']);
$pages = new App\Http\Controllers\PagesController();
$apps = new App\Http\Controllers\AppsController();
$router->get('/pages/view', [$pages, 'show']);
$router->post('/pages/create', [$pages, 'create']);
$router->post('/pages/duplicate', [$pages, 'duplicate']);
$router->post('/pages/delete', [$pages, 'delete']);
$router->post('/pages/save', [$pages, 'save']);
$router->post('/apps/toggle', [$apps, 'toggle']);
$router->get('/apps/settings', [$apps, 'settings']);
$router->post('/menu-links/save', [$apps, 'saveMenuLink']);
$router->post('/menu-links/move', [$apps, 'moveMenuLink']);
$router->post('/menu-links/delete', [$apps, 'deleteMenuLink']);
$platform = new App\Http\Controllers\PlatformController();
$router->get('/search', [$platform, 'search']);
$router->get('/search/api', [$platform, 'searchApi']);
$router->get('/notifications', [$platform, 'notifications']);
$router->get('/notifications/api', [$platform, 'notificationsApi']);
$router->post('/notifications/read-all', [$platform, 'markAllRead']);
$router->post('/notifications/preferences', [$platform, 'savePreferences']);
$router->post('/preferences/shell', [$platform, 'saveShellPreferences']);
$router->get('/profile', [$navigation, 'profile']);
$router->get('/help', [$navigation, 'help']);
$router->get('/help/tickets', [$support, 'index']);
$router->post('/help/tickets', [$support, 'create']);
$router->post('/help/tickets/reply', [$support, 'reply']);
$router->get('/spreadsheets', [$navigation, 'spreadsheets']);
$router->get('/codebase', [$navigation, 'codebase']);
$router->post('/pins/toggle', [$navigation, 'togglePin']);
$router->get('/wordbase', [$wordbase, 'index']);
$router->post('/wordbase/save', [$wordbase, 'save']);
$router->post('/wordbase/delete', [$wordbase, 'delete']);
$router->get('/appzone', [$appZone, 'index']);
$router->get('/appzone/open', [$appZone, 'open']);
$router->post('/appzone/rate', [$appZone, 'rate']);
$router->post('/appzone/install', [$appZone, 'install']);
$router->post('/appzone/purchase', [$appZone, 'purchase']);
$router->get('/apps', [$appZone, 'myApps']);
$router->get('/admin/appzone', [$appZone, 'admin']);
$router->post('/admin/appzone/create', [$appZone, 'create']);
$router->post('/admin/appzone/publish', [$appZone, 'togglePublished']);
$router->get('/admin', [$admin, 'index']);
$router->get('/admin/console/feed', [$admin, 'consoleFeed']);
$router->post('/admin/site-status', [$admin, 'setSiteStatus']);
$router->post('/admin/members/update', [$admin, 'updateMember']);
$router->post('/admin/financial/pay', [$admin, 'payDeveloper']);
$router->post('/admin/legal', [$admin, 'saveLegal']);
$router->post('/admin/remote/request', [$admin, 'requestRemoteView']);
$router->post('/admin/remote/start', [$admin, 'startRemoteView']);
$router->post('/remote-view/respond', [$remoteView, 'respond']);
$router->post('/remote-view/stop', [$remoteView, 'stop']);
$router->post('/admin/tickets/reply', [$admin, 'replyTicket']);
$router->post('/admin/tickets/status', [$admin, 'setTicketStatus']);
$router->post('/admin/tickets/autopilot', [$admin, 'setTicketAutopilot']);
$router->post('/admin/members/delete', [$admin, 'deleteMember']);
$router->post('/admin/members/message', [$admin, 'messageMember']);
$router->post('/notifications/read', [$platform, 'markRead']);
$router->post('/admin/update', [$admin, 'startUpdate']);
$router->post('/admin/publish', [$admin, 'publishBuilder']);
$router->post('/admin/publish/rollback', [$admin, 'rollbackPublish']);
$router->post('/admin/health/fix', [$admin, 'fixHealthIssue']);
$router->post('/admin/terminal/run', [$admin, 'runTerminal']);
$router->post('/admin/terminal/clear', [$admin, 'clearTerminal']);
$router->post('/admin/terminal/unlock', [$admin, 'unlockTerminal']);
$router->post('/admin/pin', [$admin, 'setPin']);
$router->get('/admin/settings', [$admin, 'settings']);
$router->post('/admin/integrations/save', [$admin, 'saveIntegration']);
$router->post('/admin/integrations/test', [$admin, 'testIntegration']);
$router->post('/admin/launch', [$admin, 'launch']);
$router->post('/admin/launch/dismiss', [$admin, 'dismissLaunchChecklist']);
$router->post('/admin/demo-users/create', [$admin, 'createDemoUsers']);
$router->post('/admin/demo-users/remove', [$admin, 'removeDemoUsers']);
$router->post('/admin/demo-apps/create', [$admin, 'createDemoApps']);
$router->post('/admin/demo-apps/remove', [$admin, 'removeDemoApps']);
$router->post('/admin/demo/batch', [$admin, 'demoBatch']);
$router->post('/admin/membership-plans', [$admin, 'saveMembershipPlan']);

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

// Remote View is read-only and lasts at most an hour. Logging out while viewing just stops viewing.
if (isset($_SESSION['remote_view']) && is_array($_SESSION['remote_view'])) {
    $remoteStarted = (int) ($_SESSION['remote_view']['started'] ?? 0);
    $remoteMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($remoteStarted < time() - App\Services\RemoteViewService::SESSION_MINUTES * 60) {
        App\Http\Controllers\RemoteViewController::end('Ended automatically after 1 hour');
        set_flash_message('success', 'Remote View ended automatically after 1 hour.');
        redirect('/admin?section=remote');
    }
    if ($path === '/logout') {
        App\Http\Controllers\RemoteViewController::end('Stopped viewing (log out)');
        redirect('/admin?section=remote');
    }
    if ($remoteMethod !== 'GET' && $remoteMethod !== 'HEAD' && $path !== '/remote-view/stop') {
        http_response_code(403);
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Remote View is read-only. Stop viewing to make changes.']);
            exit;
        }
        render('error', ['title' => 'Read-only', 'message' => 'Remote View is read-only: you can look but not change anything. Use Stop viewing in the red bar to go back to your own account.'], 403);
        exit;
    }
}

// Offline mode: visitors see a "back soon" page; admins can still sign in and use everything.
$offlineAllowed = is_string($path) && (
    in_array($path, ['/login', '/logout', '/webhooks/stripe'], true) || str_starts_with($path, '/admin')
);
if (!$offlineAllowed && (new App\Services\SiteStatusService(app_db(), dirname(__DIR__)))->isOffline()) {
    $offlineUser = current_user();
    if ($offlineUser === null || !$offlineUser['is_admin']) {
        http_response_code(503);
        header('Retry-After: 1800');
        require dirname(__DIR__) . '/resources/views/offline.php';
        exit;
    }
}

// Every app's URLs are checked against the AppRegistry on the server before any controller runs,
// so hiding a navigation item is never the only protection.
$platformRegistry = new App\Platform\AppRegistry(app_db());
if (is_string($path) && !(new App\Platform\AppGate($platformRegistry))->enforce(current_user(), $path, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'))) {
    return;
}

if (is_string($path) && str_starts_with($path, '/appzone/run/') && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    // Uploaded .app files: /appzone/run/<app id>/<token>/<path>, served sandboxed.
    $appZone->runPackageFile(substr($path, strlen('/appzone/run/')));
    return;
}
// Page views for System Overview, counted after the page is sent (never breaks a page).
register_shutdown_function(static function (): void {
    try {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        App\Services\PageViewService::recordCurrentRequest(app_db());
    } catch (Throwable) {
    }
});
$router->dispatch((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), is_string($path) ? $path : '/');
