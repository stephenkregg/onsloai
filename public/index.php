<?php

declare(strict_types=1);

$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$assetPath = is_string($requestPath) ? urldecode($requestPath) : '/';
$publicRoot = __DIR__;
$candidate = realpath($publicRoot . $assetPath);

if (
    (str_starts_with($assetPath, '/assets/') || str_starts_with($assetPath, '/uploads/appzone/') || str_starts_with($assetPath, '/downloads/')
        || in_array($assetPath, ['/favicon.ico', '/favicon.svg', '/site.webmanifest'], true))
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
        'ico' => 'image/x-icon',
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
header('Permissions-Policy: camera=(self), microphone=(self), geolocation=(self)');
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
$contacts = new App\Http\Controllers\ContactsController();
$team = new App\Http\Controllers\TeamController();
$navigation = new App\Http\Controllers\NavigationController();
$security = new App\Http\Controllers\AccountSecurityController();
$account = new App\Http\Controllers\AccountController();
$router = new App\Http\Router();
$router->get('/', [$home, 'index']);
$router->get('/terms', [$home, 'terms']);
$router->get('/privacy', [$home, 'privacy']);
$router->get('/register', [$auth, 'showRegister']);
$router->post('/register', [$auth, 'register']);
$router->get('/login', [$auth, 'showLogin']);
$router->post('/login', [$auth, 'login']);
$router->post('/logout', [$auth, 'logout']);
$router->get('/login/two-factor', [$auth, 'showTwoFactor']);
$router->post('/login/two-factor', [$auth, 'verifyTwoFactor']);
$router->get('/forgot-password', [$auth, 'showForgotPassword']);
$router->post('/forgot-password', [$auth, 'sendPasswordReset']);
$router->get('/reset-password', [$auth, 'showResetPassword']);
$router->post('/reset-password', [$auth, 'resetPassword']);
$router->get('/verify-email', [$auth, 'showVerifyEmail']);
$router->post('/verify-email/resend', [$auth, 'resendVerification']);
$router->get('/verify-email/confirm', [$auth, 'confirmEmail']);
$router->get('/account', [$account, 'index']);
$router->post('/account/profile', [$account, 'saveProfile']);
$router->post('/account/avatar', [$account, 'uploadAvatar']);
$router->post('/account/avatar/remove', [$account, 'removeAvatar']);
$router->get('/account/avatar', [$account, 'avatar']);
$router->post('/account/email', [$account, 'changeEmail']);
$router->get('/account/email/confirm', [$account, 'confirmEmail']);
$router->post('/account/preferences', [$account, 'savePreferences']);
$router->get('/account/security', [$security, 'index']);
$router->post('/account/security/password', [$security, 'changePassword']);
$router->post('/account/security/two-factor/start', [$security, 'startTwoFactor']);
$router->post('/account/security/two-factor/enable', [$security, 'enableTwoFactor']);
$router->post('/account/security/two-factor/cancel', [$security, 'cancelTwoFactorSetup']);
$router->post('/account/security/two-factor/disable', [$security, 'disableTwoFactor']);
$router->post('/account/security/two-factor/recovery', [$security, 'regenerateRecoveryCodes']);
$router->post('/account/security/sessions/revoke', [$security, 'revokeSession']);
$router->post('/account/security/sessions/revoke-others', [$security, 'revokeOtherSessions']);
$router->get('/billing', [$billing, 'index']);
$router->get('/upgrade', [$billing, 'upgrade']);
$router->post('/billing/change-plan', [$billing, 'changePlan']);
$router->post('/billing/packs/checkout', [$billing, 'buyPack']);
$router->post('/billing/checkout', [$billing, 'checkout']);
$router->post('/billing/free-plan', [$billing, 'chooseFreePlan']);
$router->post('/billing/ai-tokens/checkout', [$billing, 'purchaseAiTokens']);
$router->post('/billing/storage/checkout', [$billing, 'purchaseStoragePackage']);
$router->post('/billing/portal', [$billing, 'portal']);
$router->post('/webhooks/stripe', [$billing, 'webhook']);
$router->get('/dashboard', [$dashboard, 'index']);
$router->post('/dashboard/layout', [$dashboard, 'saveLayout']);
$router->post('/dashboard/windows', [$dashboard, 'addWindow']);
$router->get('/settings', [$settings, 'index']);
$router->get('/settings/team', [$team, 'settings']);
$router->post('/settings', [$settings, 'save']);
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
$router->post('/assistant/projects/create', [$assistant, 'createProject']);
$router->post('/assistant/projects/rename', [$assistant, 'renameProject']);
$router->post('/assistant/projects/delete', [$assistant, 'deleteProject']);
$router->post('/assistant/projects/move', [$assistant, 'moveChat']);
$router->get('/assistant/file', [$assistant, 'file']);
$router->get('/assistant/download', [$assistant, 'download']);
$router->post('/assistant/share', [$assistant, 'share']);
$router->post('/assistant/action', [$assistant, 'action']);
$router->post('/assistant/builder', [$assistant, 'builder']);
$router->post('/assistant/feedback', [$assistant, 'feedback']);
$router->post('/assistant/unshare', [$assistant, 'unshare']);
$router->get('/shared', [$assistant, 'shared']);
$router->get('/shared/file', [$assistant, 'file']);
$router->get('/developer', [$developer, 'index']);
$router->post('/developer/apps/create', [$developer, 'createApp']);
$router->post('/developer/apps/upload', [$developer, 'uploadPackage']);
$router->get('/appzone/app', [$appZone, 'openPackage']);
$router->post('/apps/upload', [$appZone, 'uploadPrivateApp']);
$router->get('/appzone/document', [$appZone, 'packageDocument']);
$router->post('/developer/apps/premium', [$developer, 'upgradeAppToPremium']);
$router->get('/contacts', [$contacts, 'index']);
$router->post('/contacts/save', [$contacts, 'save']);
$router->post('/contacts/favorite', [$contacts, 'favorite']);
$router->post('/contacts/delete', [$contacts, 'delete']);
$router->post('/contacts/team', [$contacts, 'addTeam']);
$router->post('/contacts/import', [$contacts, 'import']);
$router->get('/contacts/export', [$contacts, 'export']);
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
$router->post('/team/invitations/accept', [$team, 'acceptInvitationLink']);
$router->post('/team/members/role', [$team, 'updateMemberRole']);
$router->post('/team/members/status', [$team, 'setMemberStatus']);
$router->post('/team/members/remove', [$team, 'removeMember']);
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
$router->get('/search', [$apps, 'search']);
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
$router->post('/notifications/read', [$auth, 'dismissNotification']);
$router->post('/admin/update', [$admin, 'startUpdate']);
$router->post('/admin/receive-claude', [$admin, 'receiveClaude']);
$router->post('/admin/update-package/upload', [$admin, 'uploadUpdatePackage']);
$router->post('/admin/update-package/extract', [$admin, 'extractUpdatePackage']);
$router->post('/admin/update-package/discard', [$admin, 'discardUpdatePackage']);
$router->post('/admin/health/fix', [$admin, 'fixHealthIssue']);
$router->post('/admin/r2/check', [$admin, 'r2LiveCheck']);
$router->post('/admin/r2/move', [$admin, 'r2MoveFiles']);
$router->post('/admin/r2/fresh', [$admin, 'r2StartFresh']);
$router->post('/admin/r2/recount', [$admin, 'r2Recount']);
$router->post('/admin/r2/failures/clear', [$admin, 'r2ClearFailures']);
$router->post('/admin/terminal/run', [$admin, 'runTerminal']);
$router->post('/admin/terminal/clear', [$admin, 'clearTerminal']);
$router->post('/admin/terminal/unlock', [$admin, 'unlockTerminal']);
$router->post('/admin/terminal/lock', [$admin, 'lockTerminal']);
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
$router->post('/admin/membership-plans/create', [$admin, 'createMembershipPlan']);
$router->post('/admin/membership-plans/availability', [$admin, 'setPlanAvailability']);
$router->post('/admin/membership-plans/best-value', [$admin, 'setBestValuePlan']);
$router->post('/admin/membership-plans/duplicate', [$admin, 'duplicatePlan']);
$router->post('/admin/membership-plans/delete', [$admin, 'deletePlan']);
$router->post('/admin/addon-packs/save', [$admin, 'savePack']);
$router->post('/admin/addon-packs/availability', [$admin, 'setPackAvailability']);
$router->post('/admin/addon-packs/delete', [$admin, 'deletePack']);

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
    in_array($path, ['/login', '/login/two-factor', '/logout', '/webhooks/stripe', '/forgot-password', '/reset-password'], true)
    || str_starts_with($path, '/admin')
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

// New members confirm their email before using the workspace (only while email sending is set up).
// Admins, people viewing as a member, and the pages needed to confirm or sign out are never held up.
// Team invitation links stay open too: accepting one proves the invitee controls the invited inbox.
$verificationOpen = ['/verify-email', '/verify-email/resend', '/verify-email/confirm', '/logout', '/webhooks/stripe', '/terms', '/privacy', '/login', '/register', '/team/invitations/accept'];
if (is_string($path) && !in_array($path, $verificationOpen, true) && !str_starts_with($path, '/team/invitations/accept/') && !isset($_SESSION['remote_view'])) {
    $gateUser = current_user();
    if ($gateUser !== null && !$gateUser['is_admin']) {
        $accountEmails = new App\Services\AccountEmailService(app_db());
        if (!$accountEmails->isVerified((int) $gateUser['id']) && $accountEmails->verificationRequired()) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
                redirect('/verify-email');
            }
            http_response_code(403);
            echo 'Confirm your email address first.';
            exit;
        }
    }
}

// At 100% of storage or Assistant tokens, Storage or the Assistant stays closed until the member upgrades.
$usageArea = is_string($path) ? match (true) {
    $path === '/storage' || str_starts_with($path, '/storage/') => 'storage',
    $path === '/assistant' || str_starts_with($path, '/assistant/') => 'assistant',
    default => '',
} : '';
if ($usageArea !== '') {
    $usageUser = current_user();
    if ($usageUser !== null && (new App\Services\UsageLimitService(app_db()))->isBlocked($usageUser, $usageArea)) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            render('usage/blocked', [
                'title' => $usageArea === 'storage' ? 'Storage is full' : 'Assistant tokens used up',
                'area' => $usageArea,
                'usage' => (new App\Services\UsageLimitService(app_db()))->status((int) $usageUser['id']),
            ], 402);
            exit;
        }
        http_response_code(402);
        header('Content-Type: application/json');
        echo json_encode(['error' => $usageArea === 'storage'
            ? 'Your storage is full. Upgrade your plan or add storage to keep using Storage.'
            : 'You have used all your Assistant tokens. Upgrade your plan or buy tokens to keep using the Assistant.']);
        exit;
    }
}

// Team invitation links: /team/invitations/accept/<64-character token>.
if (is_string($path) && str_starts_with($path, '/team/invitations/accept/') && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Referrer-Policy: no-referrer'); // keep the token out of Referer headers
    header('Cache-Control: no-store');
    $team->showInvitationLink(substr($path, strlen('/team/invitations/accept/')));
    return;
}
if (is_string($path) && str_starts_with($path, '/appzone/run/') && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    // Uploaded .app files: /appzone/run/<app id>/<token>/<path>, served sandboxed.
    $appZone->runPackageFile(substr($path, strlen('/appzone/run/')));
    return;
}
$router->dispatch((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), is_string($path) ? $path : '/');
