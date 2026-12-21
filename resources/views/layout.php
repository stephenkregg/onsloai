<?php
// Signed-in pages start dark; the toggle in the top-right corner saves light or dark in a cookie.
$theme = $user !== null ? (($_COOKIE['onslo_theme'] ?? 'dark') === 'light' ? 'light' : 'dark') : 'light';
?>
<!doctype html>
<html lang="en" data-theme="<?= $theme ?>" data-bs-theme="<?= $theme ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?= $theme === 'dark' ? '#111316' : '#f4f5f7' ?>">
<?php require __DIR__ . '/partials/brand-head.php'; ?>
    <title><?= e(($title ?? 'Workspace') . ' · ' . $appName) ?></title>
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/css/app.css') ?>">
    <?php if ($user !== null): ?><link rel="stylesheet" href="/assets/css/dark.css?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/css/dark.css') ?>"><?php endif; ?>
</head>
<body>
<?php if ($user !== null): ?>
<?php
$currentPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$currentUri = (string) ($_SERVER['REQUEST_URI'] ?? '/dashboard');
$currentView = is_string($_GET['view'] ?? null) ? $_GET['view'] : 'new';
$iconPaths = require __DIR__ . '/partials/icons.php';
$icon = static fn (string $name): string => '<svg class="nav-icon" viewBox="0 0 24 24" aria-hidden="true">' . ($iconPaths[$name] ?? $iconPaths['app']) . '</svg>';
$isActive = static fn (string $href): bool => $currentPath === $href || str_starts_with($currentPath, rtrim($href, '/') . '/');

$navigation = (new App\Services\NavigationService(app_db()))->forUser($user);

/** One primary navigation destination: icon + label, with optional pin and expand controls. */
$navRow = static function (string $href, string $label, string $iconName, ?string $pinKey = null, ?string $treeId = null, bool $active = false, ?string $tileColor = null) use ($icon, $navigation, $csrfToken, $currentUri): string {
    $html = '<div class="nav-row">';
    $html .= '<a class="nav-link' . ($active ? ' active' : '') . '" href="' . e($href) . '" title="' . e($label) . '"' . ($active ? ' aria-current="page"' : '') . '>'
        . icon_tile($iconName, 'sm', $tileColor) . '<span class="nav-text">' . e($label) . '</span></a>';
    if ($treeId !== null) {
        $html .= '<button class="nav-expand" type="button" data-tree-toggle aria-expanded="true" aria-controls="' . e($treeId) . '" aria-label="Show or hide ' . e($label) . ' items">' . $icon('chevron') . '</button>';
    }
    if ($pinKey !== null && $navigation !== null && !in_array($pinKey, App\Services\NavigationService::FIXED_TOP_BAR, true)) {
        $pinned = in_array($pinKey, $navigation['pins'], true);
        $full = !$pinned && count($navigation['pins']) >= App\Services\NavigationService::MAX_PINS;
        $action = $pinned ? 'Unpin ' . $label . ' from the top bar' : ($full ? 'The top bar is full (5 apps). Unpin one first.' : 'Pin ' . $label . ' to the top bar');
        $html .= '<form class="nav-pin-form" method="post" action="/pins/toggle">'
            . '<input type="hidden" name="_token" value="' . e($csrfToken) . '">'
            . '<input type="hidden" name="key" value="' . e($pinKey) . '">'
            . '<input type="hidden" name="return" value="' . e($currentUri) . '">'
            . '<button class="nav-pin' . ($pinned ? ' pinned' : '') . '" type="submit"' . ($full ? ' disabled' : '') . ' title="' . e($action) . '" aria-label="' . e($action) . '" aria-pressed="' . ($pinned ? 'true' : 'false') . '">' . $icon('pin') . '</button>'
            . '</form>';
    }

    return $html . '</div>';
};
$isOn = static fn (string $key): bool => $navigation !== null && !in_array($key, $navigation['inactive'], true);
$item = static function (string $key, ?bool $active = null) use ($navigation, $navRow, $isActive, $isOn): string {
    if (!$isOn($key)) {
        return '';
    }
    $entry = $navigation['items'][$key];
    $pinKey = $key === 'team' && !($navigation['teamSummary']['showTeam'] ?? false) ? null : $key;

    return $navRow($entry['href'], $entry['label'], $entry['icon'], $pinKey, null, $active ?? $isActive($entry['href']));
};
$modulePane = null;
// My Apps: every active app (built-ins + AppZone installs). Pages passing $installedApps reuse their list.
$paneApps = [];
if ($navigation !== null) {
    $paneSource = $installedApps ?? (new App\Services\NavigationService(app_db()))->myApps((int) $user['id']);
    foreach ($paneSource as $app) {
        $key = (string) ($app['key'] ?? '');
        if (!empty($app['active']) && (in_array($key, ['wordbase', 'spreadsheets', 'notes'], true) || $key === 'developer' || str_starts_with($key, 'appzone-'))) {
            $paneApps[] = [
                'label' => (string) $app['label'],
                'href' => (string) $app['href'],
                'launchHref' => (string) ($app['launchHref'] ?? $app['href']),
                'icon' => (string) $app['icon'],
                'key' => $key,
            ];
        }
    }
}
// The app this page belongs to: its launch path matches, and so does every query value in the launch link
// (e.g. Notes is /wordbase?view=notes, an uploaded app is /appzone/app?app=9). Most specific match wins.
$currentAppKey = null;
$currentAppScore = -1;
$currentQuery = $_GET;
foreach ($paneApps as $app) {
    foreach (array_unique([$app['href'], $app['launchHref']]) as $target) {
        $targetPath = (string) parse_url($target, PHP_URL_PATH);
        parse_str((string) parse_url($target, PHP_URL_QUERY), $targetQuery);
        if ($targetPath === '/appzone/app') {
            $alsoPaths = ['/appzone/app', '/appzone/document'];
        } else {
            $alsoPaths = [$targetPath];
        }
        if (!in_array($currentPath, $alsoPaths, true)) {
            continue;
        }
        $matches = true;
        foreach ($targetQuery as $name => $value) {
            if ((string) ($currentQuery[$name] ?? '') !== (string) $value) {
                $matches = false;
            }
        }
        if ($targetPath === '/wordbase' && $targetQuery === [] && ($currentQuery['view'] ?? '') === 'notes') {
            $matches = false; // that's Notes
        }
        if ($matches && count($targetQuery) > $currentAppScore) {
            $currentAppKey = $app['key'];
            $currentAppScore = count($targetQuery);
        }
    }
}
$appIsFullscreen = (int) ($appWindowMode ?? 0) === 3;
if ($navigation !== null) {
    $moduleKey = match (true) {
        str_starts_with($currentPath, '/messenger') => 'messenger',
        $currentPath === '/calendar' => 'calendar',
        $currentPath === '/contacts' => 'contacts',
        $currentPath === '/storage' => 'storage',
        $currentPath === '/apps' || str_starts_with($currentPath, '/apps/') => 'apps',
        $currentAppKey !== null || in_array($currentPath, ['/appzone/app', '/appzone/document'], true) => 'apps',
        $currentPath === '/appzone' || str_starts_with($currentPath, '/appzone/') => 'appzone',
        $currentPath === '/help' || str_starts_with($currentPath, '/help/') => 'help',
        in_array($currentPath, ['/settings', '/settings/team', '/billing', '/profile', '/upgrade', '/account'], true) || str_starts_with($currentPath, '/account/') => 'settings',
        $currentPath === '/team' => 'team',
        $currentPath === '/wordbase' => 'wordbase',
        $currentPath === '/spreadsheets' => 'spreadsheets',
        $currentPath === '/codebase' => 'codebase',
        $currentPath === '/developer' => 'developer',
        $user['is_admin'] && str_starts_with($currentPath, '/admin') => 'admin',
        default => 'assistant',
    };
    $modulePaneConfig = [
        'assistant' => ['label' => 'Assistant', 'icon' => 'robot', 'links' => [
            ['label' => 'New chat', 'href' => '/assistant', 'icon' => 'robot'],
            ['label' => 'Recent queries', 'href' => '/assistant#assistant-history', 'icon' => 'robot'],
            ['label' => 'Projects', 'href' => '/assistant#assistant-projects', 'icon' => 'folder'],
        ]],
        'messenger' => ['label' => 'Messenger', 'icon' => 'mail-new', 'links' => [
            ['label' => 'Unread', 'href' => '/messenger?view=new', 'icon' => 'mail-new', 'count' => $navigation['messageCounts']['new']],
            ['label' => 'Read', 'href' => '/messenger?view=read', 'icon' => 'mail-read', 'count' => $navigation['messageCounts']['read']],
            ['label' => 'Important', 'href' => '/messenger?view=priority', 'icon' => 'priority', 'count' => $navigation['messageCounts']['priority']],
            ['label' => 'Sent', 'href' => '/messenger?view=sent', 'icon' => 'mail-read', 'count' => $navigation['messageCounts']['sent']],
            ['label' => 'Trash', 'href' => '/messenger?view=trash', 'icon' => 'trash', 'count' => $navigation['messageCounts']['trash']],
            ['label' => 'Compose', 'href' => '/messenger/compose', 'icon' => 'compose'],
        ]],
        'calendar' => ['label' => 'Calander', 'icon' => 'calendar', 'links' => [
            ['label' => 'Calendar view', 'href' => '/calendar', 'icon' => 'calendar'],
            ['label' => 'Add event', 'href' => '/calendar#event-form', 'icon' => 'calendar'],
        ]],
        'contacts' => ['label' => 'Contacts', 'icon' => 'contacts', 'links' => [
            ['label' => 'All contacts', 'href' => '/contacts', 'icon' => 'contacts'],
            ['label' => 'Favorites', 'href' => '/contacts?view=favorites', 'icon' => 'star'],
            ['label' => 'New contact', 'href' => '/contacts#new-contact', 'icon' => 'contacts'],
        ]],
        'apps' => ['label' => 'Apps', 'icon' => 'apps', 'links' => [
            ['label' => 'AppZone', 'href' => '/appzone', 'icon' => 'appzone'],
        ]],
        'storage' => ['label' => 'Storage', 'icon' => 'storage', 'links' => [
            ['label' => 'My Drive', 'href' => '/storage', 'icon' => 'drive'],
            ['label' => 'Create folder', 'href' => '/storage#new-folder-name', 'icon' => 'folder'],
        ]],
        'help' => ['label' => 'Help', 'icon' => 'help', 'links' => [
            ['label' => 'Documentation', 'href' => '/help#documentation', 'icon' => 'pages'],
            ['label' => 'Contact support', 'href' => '/help/tickets#new', 'icon' => 'headset'],
            ['label' => 'My tickets', 'href' => '/help/tickets#my-tickets', 'icon' => 'mail-read'],
        ]],
        'settings' => ['label' => 'Settings', 'icon' => 'gear', 'links' => [
            ['label' => 'Workspace settings', 'href' => '/settings', 'icon' => 'gear'],
            ['label' => 'Team Members', 'href' => '/settings/team', 'icon' => 'team'],
            ['label' => 'Billing', 'href' => '/billing', 'icon' => 'billing'],
            ['label' => 'Account', 'href' => '/account', 'icon' => 'users'],
            ['label' => 'Security', 'href' => '/account/security', 'icon' => 'lock'],
        ]],
        'team' => ['label' => 'Team', 'icon' => 'team', 'links' => [
            [
                'label' => 'Team Members',
                'href' => '/team',
                'icon' => 'team',
                'count' => '(' . ($teamSummary['memberCount'] ?? 0) . '/' . ($teamSummary['seatLimit'] ?? 0) . ')',
            ],
        ]],
        'appzone' => ['label' => 'AppZone', 'icon' => 'appzone', 'links' => (static function () use ($currentPath): array {
            $sort = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : 'top';
            $price = is_string($_GET['price'] ?? null) ? $_GET['price'] : 'all';
            $onStore = $currentPath === '/appzone';
            $links = [];
            foreach ([
                ['For you', 'top', 'all', 'star'],
                ['Top charts', 'viewed', 'all', 'appzone'],
                ['Most purchased', 'purchased', 'all', 'billing'],
                ['Free apps', 'top', 'free', 'download'],
                ['Paid apps', 'top', 'paid', 'billing'],
            ] as [$label, $linkSort, $linkPrice, $iconName]) {
                $query = http_build_query(array_filter(['sort' => $linkSort === 'top' ? '' : $linkSort, 'price' => $linkPrice === 'all' ? '' : $linkPrice]));
                $links[] = [
                    'label' => $label,
                    'href' => '/appzone' . ($query !== '' ? '?' . $query : ''),
                    'icon' => $iconName,
                    'active' => $onStore && $sort === $linkSort && $price === $linkPrice,
                ];
            }
            $links[] = ['label' => 'My Apps', 'href' => '/apps', 'icon' => 'apps'];

            return $links;
        })()],
        'wordbase' => ['label' => 'Wordbase', 'icon' => 'wordbase', 'links' => [
            ['label' => 'Documents', 'href' => '/wordbase', 'icon' => 'wordbase'],
            ['label' => 'Notes', 'href' => '/wordbase?view=notes', 'icon' => 'note'],
        ]],
        'spreadsheets' => ['label' => 'Spreadsheets', 'icon' => 'spreadsheets', 'links' => [
            ['label' => 'Open Spreadsheets', 'href' => '/spreadsheets', 'icon' => 'spreadsheets'],
        ]],
        'codebase' => ['label' => 'Codebase', 'icon' => 'codebase', 'links' => [
            ['label' => 'Open Codebase', 'href' => '/codebase', 'icon' => 'codebase'],
        ]],
        'developer' => ['label' => 'Developer', 'icon' => 'developer', 'links' => [
            ['label' => 'Developer tools', 'href' => '/developer', 'icon' => 'developer'],
        ]],
    ];
    if ($moduleKey === 'admin') {
        $adminSection = match (true) {
            $currentPath === '/admin' => (string) ($_GET['section'] ?? 'overview'),
            $currentPath === '/admin/settings' && ($_GET['tab'] ?? '') === 'plans' => 'plans',
            default => 'settings',
        };
        $adminLinks = [];
        foreach (App\Http\Controllers\AdminController::SECTIONS as $sectionKey => [$sectionLabel, $sectionIcon, $sectionReady]) {
            $adminLinks[] = [
                'label' => $sectionLabel,
                'href' => '/admin?section=' . $sectionKey,
                'icon' => $sectionIcon,
                'active' => $adminSection === $sectionKey,
                'count' => $sectionReady ? null : 'Soon',
                'dot' => $sectionKey === 'overview' && isset($health['color']) ? (string) $health['color'] : null,
            ];
        }
        $modulePaneConfig['admin'] = ['label' => 'Admin', 'icon' => 'lock', 'links' => $adminLinks];
    }
    $modulePane = $modulePaneConfig[$moduleKey] ?? $modulePaneConfig['assistant'];
    if ($moduleKey === 'apps') {
        // My Apps stays in the narrow window while the chosen app opens in the big window.
        $modulePane['label'] = 'My Apps';
        $modulePane['links'] = $paneApps;
        // While an app is open, the narrow window's heading shows that app's icon and name.
        foreach ($paneApps as $openApp) {
            if ($openApp['key'] === $currentAppKey) {
                $modulePane['label'] = $openApp['label'];
                $modulePane['icon'] = $openApp['icon'];
                $modulePane['openApp'] = true;
                if (isset($package['icon_path']) && in_array($currentPath, ['/appzone/app', '/appzone/document'], true)) {
                    $modulePane['image'] = appzone_image_url($package['icon_path']); // an uploaded app's own icon
                }
            }
        }
    }
    if ($moduleKey === 'calendar' && ($calendarSetup ?? null) !== null) {
        $modulePane = null;
    }
    if ($currentPath === '/storage'
        || ($moduleKey === 'apps' && $appIsFullscreen)
        || in_array($currentPath, ['/media-player', '/image-viewer', '/pdf-viewer'], true)) {
        // Storage and full-screen apps fill the window, so no narrow pane.
        $modulePane = null;
    }
    if ($currentPath === '/assistant' && ($conversation ?? null) === null && ($currentProject ?? null) === null
        && ($conversations ?? []) === [] && ($projects ?? []) === [] && trim((string) ($searchTerm ?? '')) === '') {
        // A brand-new member's first chat fills the window; the panel appears once there are chats or projects.
        $modulePane = null;
    }
}
?>
    <div class="app-shell<?= $modulePane !== null ? ' has-module-pane' : '' ?><?= (int) ($appWindowMode ?? 0) === 3 ? ' is-app-fullscreen' : '' ?>" data-app-shell>
        <aside class="sidebar" id="app-sidebar" aria-label="Main navigation">
            <div class="sidebar-head">
                <a class="brand sidebar-brand" href="/assistant" aria-label="ONSLO AI home"><?= brand_logo('sidebar-logo') ?><?= brand_icon('sidebar-logo-icon', 64) ?></a>
                <button class="sidebar-toggle" type="button" data-sidebar-toggle aria-controls="app-sidebar" aria-expanded="true" aria-label="Collapse the sidebar to icons" title="Collapse to icons"><?= $icon('sidebar') ?></button>
            </div>
            <form class="sidebar-search" method="get" action="/search" role="search">
                <a class="sidebar-search-icon" href="/search" aria-label="Search" title="Search"><?= $icon('search') ?></a>
                <input type="search" name="q" placeholder="Search" aria-label="Search apps, pages, docs, folders, events and messages" value="<?= e($currentPath === '/search' && is_string($_GET['q'] ?? null) ? $_GET['q'] : '') ?>">
            </form>
            <nav class="sidebar-nav">
                    <?= $navRow('/assistant', 'Assistant', 'robot', null, null, $isActive('/assistant')) ?>
                    <?= $navRow('/messenger', 'Messenger', 'mail-new', null, null, $isActive('/messenger')) ?>
                    <?= $navRow('/calendar', 'Calander', 'calendar', null, null, $isActive('/calendar')) ?>
                    <?= $navRow('/contacts', 'Contacts', 'contacts', null, null, $isActive('/contacts')) ?>
                    <?= $navRow('/apps', 'Apps', 'apps', null, null, ($moduleKey ?? '') === 'apps') ?>
                    <?= $navRow('/appzone', 'AppZone', 'appzone', null, null, ($moduleKey ?? '') === 'appzone') ?>
                    <?= $navRow('/storage', 'Storage', 'storage', null, null, $isActive('/storage')) ?>
                    <?= $item('team') ?>
                    <?php if (!$user['is_admin']): ?>
                        <a class="sidebar-upgrade-button<?= $isActive('/upgrade') ? ' active' : '' ?>" href="/upgrade" title="Upgrade"<?= $isActive('/upgrade') ? ' aria-current="page"' : '' ?>><?= $icon('star') ?><span class="nav-text">Upgrade</span></a>
                    <?php endif; ?>
                    <?php if ($user['is_admin']): ?>
                        <?= $navRow('/admin', 'Admin', 'lock', null, null, $isActive('/admin')) ?>
                    <?php endif; ?>
                    <div class="sidebar-icon-links">
                        <a class="sidebar-icon-link<?= $isActive('/account') ? ' active' : '' ?>" href="/account" title="Account" aria-label="Account"<?= $isActive('/account') ? ' aria-current="page"' : '' ?>><?= $icon('user') ?></a>
                        <a class="sidebar-icon-link<?= $isActive('/help') ? ' active' : '' ?>" href="/help" title="Help" aria-label="Help"<?= $isActive('/help') ? ' aria-current="page"' : '' ?>><?= $icon('help') ?></a>
                        <a class="sidebar-icon-link<?= $isActive('/settings') ? ' active' : '' ?>" href="/settings" title="Settings" aria-label="Settings"<?= $isActive('/settings') ? ' aria-current="page"' : '' ?>><?= $icon('gear') ?></a>
                    </div>
            </nav>
            <div class="sidebar-footer">
                <a href="/account" class="sidebar-account-link" title="Account"><?= user_avatar((int) $user['id'], $user['first_name'] . ' ' . $user['last_name']) ?></a>
                <div class="account-name">
                    <strong><?= e($user['first_name'] . ' ' . $user['last_name']) ?></strong>
                    <span><?= e($user['email']) ?></span>
                </div>
                <form method="post" action="/logout">
                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                    <button class="icon-button" type="submit" aria-label="Sign out" title="Sign out"><?= $icon('logout') ?></button>
                </form>
            </div>
            <div class="sidebar-resizer" data-sidebar-resizer role="separator" aria-orientation="vertical" aria-label="Resize sidebar" tabindex="0" title="Drag to resize. Double-click to reset."></div>
        </aside>
        <div class="sidebar-backdrop" data-sidebar-backdrop></div>

        <?php if ($modulePane !== null): ?>
            <aside class="module-pane module-pane-<?= e($moduleKey) ?>" id="app-module-pane" aria-label="<?= e($modulePane['label']) ?> navigation">
                <button class="module-pane-toggle" type="button" data-module-pane-toggle aria-controls="app-module-pane" aria-expanded="true" aria-label="Collapse window to icons" title="Collapse to icons"><?= $icon('sidebar') ?></button>
                <div class="module-pane-identity<?= !empty($modulePane['openApp']) ? ' is-open-app' : '' ?>">
                    <?php if (isset($modulePane['image'])): ?>
                        <img class="module-pane-app-image" src="<?= e($modulePane['image']) ?>" alt="" width="72" height="72">
                    <?php else: ?>
                        <?= icon_tile($modulePane['icon'], 'lg') ?>
                    <?php endif; ?>
                    <h2><?= e($modulePane['label']) ?></h2>
                    <?php if (isset($modulePane['subtitle'])): ?><p class="module-pane-subtitle"><?= e($modulePane['subtitle']) ?></p><?php endif; ?>
                </div>
                <?php if ($moduleKey === 'apps'): ?>
                    <form class="module-pane-upload-app" method="post" action="/apps/upload" enctype="multipart/form-data">
                        <input type="hidden" name="_token" value="<?= e(App\Support\Csrf::token()) ?>">
                        <input class="module-pane-upload-input" id="upload-app-file" type="file" name="package" accept=".app,.zip" required data-auto-submit>
                        <label class="module-pane-upload-button" for="upload-app-file" title="Install an .app file just for you"><?= $icon('upload') ?><span>Upload App</span></label>
                    </form>
                <?php endif; ?>
                <?php if ($moduleKey === 'calendar' && isset($month)): ?>
                    <section class="module-pane-calendar-form" id="event-form">
                        <div class="module-pane-form-heading">
                            <p class="eyebrow">YOUR CALENDARS</p>
                            <h3>Calendars</h3>
                        </div>
                        <nav class="module-pane-calendar-list" aria-label="Your calendars">
                            <?php foreach ($calendars as $calendar): ?>
                                <div class="module-pane-calendar-item">
                                    <a class="module-pane-link" href="/calendar?calendar=<?= (int) $calendar['id'] ?>&amp;month=<?= e($month) ?>"
                                       data-calendar-item data-calendar-id="<?= (int) $calendar['id'] ?>"
                                       data-calendar-name="<?= e($calendar['name']) ?>"
                                       data-can-edit="<?= $calendar['can_edit'] ? 'true' : 'false' ?>"
                                       data-can-manage="<?= $calendar['can_manage'] ? 'true' : 'false' ?>"
                                       data-shared-users="<?= e(json_encode($calendar['shared_user_ids'], JSON_THROW_ON_ERROR)) ?>"
                                       <?= $selectedCalendar['id'] === $calendar['id'] ? 'aria-current="page"' : '' ?>>
                                        <?= icon_tile($calendar['is_team'] ? 'team' : 'calendar', 'sm') ?>
                                        <span><?= e($calendar['name']) ?></span>
                                    </a>
                                    <button class="calendar-context-trigger" type="button" data-calendar-menu-trigger
                                            aria-label="Calendar options for <?= e($calendar['name']) ?>" title="Calendar options">···</button>
                                </div>
                            <?php endforeach; ?>
                        </nav>
                        <menu class="calendar-context-menu" data-calendar-context-menu aria-label="Calendar actions" hidden>
                            <li><button type="button" role="menuitem" data-calendar-action="cut">Cut</button></li>
                            <li><button type="button" role="menuitem" data-calendar-action="copy">Copy</button></li>
                            <li><button type="button" role="menuitem" data-calendar-action="paste">Paste</button></li>
                            <li class="calendar-menu-divider" aria-hidden="true"></li>
                            <li><button type="button" role="menuitem" data-calendar-action="duplicate">Duplicate</button></li>
                            <li><button type="button" role="menuitem" data-calendar-action="rename">Rename</button></li>
                            <li><button type="button" role="menuitem" data-calendar-action="delete">Delete</button></li>
                            <li><button type="button" role="menuitem" data-calendar-action="properties">Properties…</button></li>
                        </menu>
                        <?php if ($canCreatePersonalCalendar): ?>
                            <form class="settings-form module-pane-calendar-create" method="post" action="/calendar/calendars">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <label>
                                    New calendar
                                    <input type="text" name="name" maxlength="80" required placeholder="Calendar name">
                                </label>
                                <button class="button button-small" type="submit">Add calendar</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($selectedCalendar['can_edit']): ?>
                            <div class="module-pane-form-heading">
                                <p class="eyebrow"><?= $editingEvent === null ? 'PLAN AHEAD' : 'EDIT EVENT' ?></p>
                                <h3><?= $editingEvent === null ? 'Create an event' : 'Update event' ?></h3>
                            </div>
                            <form class="settings-form" method="post" action="/calendar/events">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="calendar_id" value="<?= (int) $selectedCalendar['id'] ?>">
                                <input type="hidden" name="month" value="<?= e($month) ?>">
                                <input type="hidden" name="event_id" value="<?= e((string) ($editingEvent['id'] ?? '')) ?>">
                                <label>
                                    Event title
                                    <input type="text" name="title" maxlength="120" required value="<?= e((string) ($editingEvent['title'] ?? '')) ?>">
                                </label>
                                <label>
                                    Description
                                    <textarea name="description" rows="3" maxlength="2000"><?= e((string) ($editingEvent['description'] ?? '')) ?></textarea>
                                </label>
                                <label>
                                    Starts (UTC)
                                    <input type="datetime-local" name="starts_at" required value="<?= e(isset($editingEvent['starts_at']) ? str_replace(' ', 'T', substr($editingEvent['starts_at'], 0, 16)) : '') ?>">
                                </label>
                                <label>
                                    Ends (UTC)
                                    <input type="datetime-local" name="ends_at" required value="<?= e(isset($editingEvent['ends_at']) ? str_replace(' ', 'T', substr($editingEvent['ends_at'], 0, 16)) : '') ?>">
                                </label>
                                <button class="button button-small" type="submit"><?= $editingEvent === null ? 'Create event' : 'Save changes' ?></button>
                            </form>
                            <?php if ($editingEvent !== null): ?>
                                <form class="calendar-delete-form" method="post" action="/calendar/events/delete" data-confirm="Delete this event?">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="calendar_id" value="<?= (int) $selectedCalendar['id'] ?>">
                                    <input type="hidden" name="month" value="<?= e($month) ?>">
                                    <input type="hidden" name="event_id" value="<?= e((string) $editingEvent['id']) ?>">
                                    <button class="button button-small button-danger" type="submit">Delete event</button>
                                </form>
                            <?php endif; ?>
                        <?php else: ?>
                            <p class="module-pane-calendar-readonly">
                                <?= $selectedCalendar['is_team']
                                    ? 'Only the Host Member can edit the Team Calendar.'
                                    : 'This calendar was shared with you and is read-only.' ?>
                            </p>
                        <?php endif; ?>
                    </section>
                    <form id="calendar-command-form" method="post" action="/calendar/calendars/manage" hidden>
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="calendar_action" value="">
                        <input type="hidden" name="calendar_id" value="">
                        <input type="hidden" name="return_calendar_id" value="<?= (int) $selectedCalendar['id'] ?>">
                        <input type="hidden" name="source_calendar_id" value="">
                        <input type="hidden" name="operation" value="">
                        <input type="hidden" name="name" value="">
                        <input type="hidden" name="month" value="<?= e($month) ?>">
                    </form>
                    <dialog class="calendar-properties-dialog" data-calendar-properties aria-labelledby="calendar-properties-title">
                        <div class="calendar-properties-header">
                            <h2 id="calendar-properties-title">Calendar properties</h2>
                            <button type="button" class="icon-button" data-calendar-properties-close aria-label="Close properties">×</button>
                        </div>
                        <div class="calendar-properties-tabs" role="tablist" aria-label="Calendar properties">
                            <button type="button" role="tab" id="calendar-team-tab" aria-controls="calendar-team-panel" aria-selected="true" data-properties-tab="team">Team Access</button>
                            <button type="button" role="tab" id="calendar-about-tab" aria-controls="calendar-about-panel" aria-selected="false" data-properties-tab="about">About</button>
                        </div>
                        <section id="calendar-team-panel" role="tabpanel" aria-labelledby="calendar-team-tab" data-properties-panel="team">
                            <form class="settings-form calendar-access-form" method="post" action="/calendar/calendars/access">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="calendar_id" value="">
                                <input type="hidden" name="month" value="<?= e($month) ?>">
                                <p class="field-hint">Select team members who can view this calendar. Shared calendars are read-only.</p>
                                <div class="calendar-access-members">
                                    <?php foreach ($teamMembers as $member): ?>
                                        <label class="checkbox-label">
                                            <input type="checkbox" name="team_member_ids[]" value="<?= (int) $member['id'] ?>">
                                            <span><?= e($member['first_name'] . ' ' . $member['last_name']) ?> <small><?= e($member['email']) ?></small></span>
                                        </label>
                                    <?php endforeach; ?>
                                    <?php if ($teamMembers === []): ?>
                                        <p class="field-hint">There are no eligible team members to share with.</p>
                                    <?php endif; ?>
                                </div>
                                <button class="button button-small" type="submit">Save team access</button>
                            </form>
                            <p class="field-hint calendar-access-readonly" data-access-readonly hidden>Only the calendar owner can change team access.</p>
                        </section>
                        <section id="calendar-about-panel" role="tabpanel" aria-labelledby="calendar-about-tab" data-properties-panel="about" hidden>
                            <dl class="calendar-about-details">
                                <div><dt>App Name</dt><dd>Calander</dd></div>
                                <div><dt>Developer</dt><dd>ONSLO AI</dd></div>
                                <div><dt>Copyright</dt><dd>(c) 2027 All Rights Reserved.</dd></div>
                            </dl>
                        </section>
                    </dialog>
                <?php elseif ($moduleKey === 'assistant' && isset($conversations, $projectFolders)): ?>
                    <nav class="module-pane-mini" aria-label="Assistant">
                        <a class="module-pane-link" href="/assistant" title="New chat"><?= icon_tile('plus', 'sm') ?><span class="module-pane-link-label">New chat</span></a>
                        <button class="module-pane-link" type="button" data-module-pane-toggle data-focus-after="#assistant-search" title="Search chats"><?= icon_tile('search', 'sm') ?><span class="module-pane-link-label">Search</span></button>
                        <button class="module-pane-link" type="button" data-module-pane-toggle title="Recent chats"><?= icon_tile('robot', 'sm') ?><span class="module-pane-link-label">Recent chats</span></button>
                        <button class="module-pane-link" type="button" data-module-pane-toggle title="Projects"><?= icon_tile('folder', 'sm') ?><span class="module-pane-link-label">Projects</span></button>
                    </nav>
                    <div class="module-pane-assistant">
                        <a class="assistant-new-chat" href="/assistant"><span aria-hidden="true">+</span> New chat</a>
                        <form class="assistant-history-search" method="get" action="/assistant" role="search">
                            <label class="sr-only" for="assistant-search">Search recent queries</label>
                            <input id="assistant-search" type="search" name="search" value="<?= e($searchTerm ?? '') ?>" placeholder="Search">
                        </form>
                        <h3 id="assistant-history"><?= isset($currentProject) && $currentProject !== null ? e($currentProject['name']) . ' chats' : 'Recent queries' ?></h3>
                        <?php if ($conversations === []): ?>
                            <p class="assistant-history-empty">Your conversations will appear here.</p>
                        <?php else: ?>
                            <nav class="assistant-query-list" aria-label="Recent queries">
                                <?php foreach ($conversations as $item): ?>
                                    <details class="assistant-query <?= $conversation !== null && (int) $conversation['id'] === (int) $item['id'] ? 'active' : '' ?>">
                                        <summary>
                                            <a class="assistant-history-link" href="/assistant?conversation=<?= (int) $item['id'] ?>" <?= $conversation !== null && (int) $conversation['id'] === (int) $item['id'] ? 'aria-current="page"' : '' ?>><?= e($item['title']) ?></a>
                                            <span class="assistant-query-more" title="Rename, move or delete" aria-label="Chat options">⋯</span>
                                        </summary>
                                        <div class="assistant-query-actions">
                                            <form method="post" action="/assistant/rename">
                                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                                <input type="hidden" name="conversation_id" value="<?= (int) $item['id'] ?>">
                                                <label class="sr-only" for="query-title-<?= (int) $item['id'] ?>">Rename query</label>
                                                <input id="query-title-<?= (int) $item['id'] ?>" type="text" name="title" value="<?= e($item['title']) ?>" maxlength="80" required>
                                                <button type="submit">Rename</button>
                                            </form>
                                            <?php if (($projects ?? []) !== []): ?>
                                                <form method="post" action="/assistant/projects/move">
                                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                                    <input type="hidden" name="conversation_id" value="<?= (int) $item['id'] ?>">
                                                    <label class="sr-only" for="query-project-<?= (int) $item['id'] ?>">Project</label>
                                                    <select id="query-project-<?= (int) $item['id'] ?>" name="project_id">
                                                        <option value="0">No project</option>
                                                        <?php foreach ($projects as $project): ?>
                                                            <option value="<?= $project['id'] ?>"<?= (int) ($item['project_id'] ?? 0) === $project['id'] ? ' selected' : '' ?>><?= e($project['name']) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <button type="submit">Move</button>
                                                </form>
                                            <?php endif; ?>
                                            <form method="post" action="/assistant/delete" data-confirm="Delete this conversation?">
                                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                                <input type="hidden" name="conversation_id" value="<?= (int) $item['id'] ?>">
                                                <button type="submit">Delete</button>
                                            </form>
                                        </div>
                                    </details>
                                <?php endforeach; ?>
                            </nav>
                        <?php endif; ?>
                        <?php $paneProjects = $projects ?? []; $paneProject = $currentProject ?? null; ?>
                        <h3 class="assistant-project-heading" id="assistant-projects">Projects</h3>
                        <nav class="assistant-project-list" aria-label="Projects">
                            <?php if ($paneProject !== null): ?>
                                <a class="assistant-project-all" href="/assistant">← All chats</a>
                            <?php endif; ?>
                            <?php foreach ($paneProjects as $project): ?>
                                <details class="assistant-query assistant-project<?= $paneProject !== null && (int) $paneProject['id'] === $project['id'] ? ' active' : '' ?>">
                                    <summary>
                                        <a class="assistant-history-link" href="/assistant?project=<?= $project['id'] ?>"<?= $paneProject !== null && (int) $paneProject['id'] === $project['id'] ? ' aria-current="page"' : '' ?>><?= icon_tile('folder', 'xs') ?><span class="assistant-project-name"><?= e($project['name']) ?></span><small><?= $project['chats'] ?></small></a>
                                        <span class="assistant-query-more" title="Rename or delete" aria-label="Project options">⋯</span>
                                    </summary>
                                    <div class="assistant-query-actions">
                                        <form method="post" action="/assistant/projects/rename">
                                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="project_id" value="<?= $project['id'] ?>">
                                            <label class="sr-only" for="project-name-<?= $project['id'] ?>">Rename project</label>
                                            <input id="project-name-<?= $project['id'] ?>" type="text" name="name" value="<?= e($project['name']) ?>" maxlength="60" required>
                                            <button type="submit">Rename</button>
                                        </form>
                                        <form method="post" action="/assistant/projects/delete" data-confirm="Delete the project <?= e($project['name']) ?>? Its chats are kept.">
                                            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="project_id" value="<?= $project['id'] ?>">
                                            <button type="submit">Delete project</button>
                                        </form>
                                    </div>
                                </details>
                            <?php endforeach; ?>
                            <details class="assistant-project-new">
                                <summary><span aria-hidden="true">+</span> New project</summary>
                                <form class="assistant-query-actions" method="post" action="/assistant/projects/create">
                                    <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                    <label class="sr-only" for="new-project-name">Project name</label>
                                    <input id="new-project-name" type="text" name="name" maxlength="60" placeholder="Project name" required>
                                    <button type="submit">Create</button>
                                </form>
                            </details>
                        </nav>
                    </div>
                <?php else: ?>
                    <?php if ($moduleKey === 'apps'): ?>
                        <div class="module-pane-app-search">
                            <label class="sr-only" for="module-pane-app-search">Search my apps</label>
                            <?= $icon('search') ?>
                            <input id="module-pane-app-search" type="search" placeholder="Search my apps" autocomplete="off" data-pane-app-search>
                        </div>
                    <?php endif; ?>
                    <nav class="module-pane-nav" aria-label="<?= e($modulePane['label']) ?> links"<?= $moduleKey === 'apps' ? ' data-pane-app-list' : '' ?>>
                        <?php foreach ($modulePane['links'] as $moduleLink): ?>
                            <?php if ($moduleKey === 'apps'): ?>
                                <?php $isOpenApp = $moduleLink['key'] === $currentAppKey; ?>
                                <div class="module-pane-app-row<?= $isOpenApp ? ' is-open' : '' ?>" data-pane-app-row data-name="<?= e(mb_strtolower($moduleLink['label'])) ?>">
                                    <a class="module-pane-link<?= $isOpenApp ? ' active' : '' ?>" href="<?= e($moduleLink['launchHref']) ?>" title="Launch <?= e($moduleLink['label']) ?>"<?= $isOpenApp ? ' aria-current="page"' : '' ?>>
                                        <?= icon_tile($moduleLink['icon'], 'sm') ?>
                                        <span class="module-pane-link-label"><?= e($moduleLink['label']) ?></span>
                                    </a>
                                    <a class="module-pane-app-action" href="/apps/settings?app=<?= e(rawurlencode($moduleLink['key'])) ?>"
                                       title="<?= e($moduleLink['label']) ?> settings" aria-label="<?= e($moduleLink['label']) ?> settings"><?= $icon('gear') ?></a>
                                    <a class="module-pane-app-action module-pane-app-launch" href="<?= e($moduleLink['launchHref']) ?>"
                                       title="Launch <?= e($moduleLink['label']) ?>" aria-label="Launch <?= e($moduleLink['label']) ?>"><?= $icon('play') ?></a>
                                </div>
                            <?php else: ?>
                                <a class="module-pane-link<?= $moduleKey === 'team' ? ' module-pane-team-link' : '' ?><?= !empty($moduleLink['active']) ? ' active' : '' ?>" href="<?= e($moduleLink['href']) ?>" title="<?= e($moduleLink['label']) ?>"<?= !empty($moduleLink['active']) ? ' aria-current="page"' : '' ?>>
                                    <?= icon_tile($moduleLink['icon'], 'sm') ?>
                                    <span class="module-pane-link-label"><?= e($moduleLink['label']) ?></span>
                                    <?php if (!empty($moduleLink['dot'])): ?><span class="health-dot health-<?= e((string) $moduleLink['dot']) ?>" aria-hidden="true"></span><?php endif; ?>
                                    <?php if (isset($moduleLink['count'])): ?><span class="module-pane-count"><?= e((string) $moduleLink['count']) ?></span><?php endif; ?>
                                </a>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php if ($moduleKey === 'apps'): ?>
                            <p class="module-pane-app-empty" data-pane-app-empty hidden>No apps match your search.</p>
                            <nav class="module-pane-app-pages" data-pane-app-pages aria-label="My Apps pages" hidden></nav>
                        <?php endif; ?>
                        <?php if ($moduleKey === 'team' && isset($teamSummary)): ?>
                            <?php $teamMembers = array_filter($teamSummary['members'], static fn (array $member): bool => $member['role_key'] !== 'host'); ?>
                            <?php if ($teamMembers !== []): ?>
                                <ul class="module-pane-team-members" aria-label="Team members">
                                    <?php foreach ($teamMembers as $member): ?>
                                        <?php $memberName = trim($member['first_name'] . ' ' . $member['last_name']); ?>
                                        <li title="<?= e($memberName) ?>"><?= e($memberName) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
                <div class="pane-resizer module-pane-resizer" data-pane-resizer data-pane-key="module" data-pane-property="--module-width" data-pane-side="left" data-pane-default="220" data-pane-min="175" data-pane-max="380" data-pane-main-min="360" data-pane-root="shell" data-pane-offset="0" role="separator" aria-orientation="vertical" aria-label="Resize module and main windows" aria-valuemin="175" aria-valuemax="380" aria-valuenow="220" tabindex="0" title="Drag to resize"></div>
            </aside>
            <div class="module-pane-backdrop" data-module-pane-backdrop></div>
        <?php endif; ?>

        <main class="main-content" id="app-main-content">
            <div class="main-pane-toolbar">
                <a class="mobile-brand" href="/assistant" aria-label="ONSLO AI home"><?= brand_logo('mobile-logo') ?></a>
                <button class="main-pane-toggle mobile-sidebar-toggle" type="button" data-sidebar-toggle aria-controls="app-sidebar" aria-expanded="false" aria-label="Open the menu" title="Menu"><?= $icon('sidebar') ?></button>
                <?php if ($modulePane !== null): ?>
                    <button class="main-pane-toggle mobile-module-toggle" type="button" data-module-pane-mobile-toggle aria-controls="app-module-pane" aria-expanded="false" aria-label="Open module navigation" title="Module navigation"><?= $icon('apps') ?></button>
                <?php endif; ?>
                <button class="main-pane-toggle theme-toggle" type="button" data-theme-toggle aria-label="Switch between dark and light mode" title="Switch to <?= $theme === 'dark' ? 'light' : 'dark' ?> mode">
                    <svg class="nav-icon theme-icon-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    <svg class="nav-icon theme-icon-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
                </button>
                <button class="main-pane-toggle" type="button" data-main-pane-toggle aria-controls="app-main-content" aria-expanded="true" aria-label="Minimize main window" title="Minimize main window"><?= $icon('sidebar') ?></button>
            </div>
            <?php $shellFlash = isset($flashMessage) ? null : take_flash_message(); ?>
            <div class="workspace"><?php if ($shellFlash !== null): ?><div class="admin-alert <?= e($shellFlash['type']) ?>" role="status"><?= e($shellFlash['message']) ?></div><?php endif; ?><?= $content ?></div>
        </main>
        <?php
        // Usage warnings (storage and Assistant tokens): at sign-in from 80%, on every Storage/Assistant visit from 90%,
        // a final warning from 98%, and the "blocked" message at 100%. See App\Services\UsageLimitService.
        $usageAlert = null;
        if (!isset($_SESSION['remote_view'])) {
            $justSignedIn = !empty($_SESSION['_usage_check_on_sign_in']);
            unset($_SESSION['_usage_check_on_sign_in']);
            $usageAreaHere = match (true) {
                $currentPath === '/storage' || str_starts_with($currentPath, '/storage/') => 'storage',
                $currentPath === '/assistant' || str_starts_with($currentPath, '/assistant/') => 'assistant',
                default => '',
            };
            try {
                $usageAlert = (new App\Services\UsageLimitService(app_db()))->alertFor($user, $justSignedIn, $usageAreaHere);
            } catch (Throwable) {
                $usageAlert = null;
            }
        }
        ?>
        <?php if ($usageAlert !== null): ?>
            <?php
            $isStorageAlert = $usageAlert['resource'] === 'storage';
            $alertPercent = $isStorageAlert ? $usageAlert['storage'] : $usageAlert['tokens'];
            $alertThing = $isStorageAlert ? 'storage' : 'Assistant tokens';
            $storageWarnClass = $usageAlert['level'] >= 100 ? 'is-full' : ($usageAlert['level'] >= 98 ? 'is-critical' : ($usageAlert['level'] >= 90 ? 'is-high' : 'is-low'));
            $storageWarnTitle = match (true) {
                $usageAlert['level'] >= 100 => $isStorageAlert ? 'Your storage is FULL' : 'Your Assistant tokens are used up',
                $usageAlert['level'] >= 98 => 'Final warning: ' . $alertThing . ' ' . $alertPercent . '% used',
                default => 'You\'ve used ' . $alertPercent . '% of your ' . $alertThing,
            };
            $storageWarnText = match (true) {
                $usageAlert['level'] >= 100 => ($isStorageAlert
                    ? 'Storage is blocked until you upgrade or add storage.'
                    : 'You\'ve run out of Assistant tokens. Upgrade your Membership Plan or add an AI Credit Pack to keep using the Assistant.')
                    . ' If you don\'t within 30 days, your account is marked for deletion.',
                $usageAlert['level'] >= 98 => 'You are about to run out. You may start losing files or access to your account. Upgrade now to keep everything.',
                $usageAlert['level'] >= 90 => 'You\'re running low. At 100% ' . ($isStorageAlert ? 'Storage' : 'the Assistant') . ' is blocked until you upgrade.',
                default => 'You\'re using most of your ' . $alertThing . '. Upgrade your plan for more room.',
            };
            ?>
            <dialog class="storage-alert <?= $storageWarnClass ?>" data-storage-alert data-level="<?= $usageAlert['level'] ?>" aria-labelledby="storage-alert-title">
                <div class="storage-alert-icon" aria-hidden="true">!</div>
                <h2 id="storage-alert-title"><?= e($storageWarnTitle) ?></h2>
                <div class="storage-alert-meter" aria-hidden="true"><progress max="100" value="<?= min(100, $alertPercent) ?>"></progress><span><?= min(100, $alertPercent) ?>%</span></div>
                <p><?= e($storageWarnText) ?></p>
                <div class="storage-alert-actions">
                    <a class="button storage-alert-buy" href="/upgrade">Upgrade Plan</a>
                    <?php if ($isStorageAlert): ?>
                        <a class="button button-secondary" href="/billing#storage-packages">Add storage</a>
                    <?php else: ?>
                        <a class="button button-secondary" href="/upgrade#ai-credit-packs">Buy AI Credits</a>
                    <?php endif; ?>
                </div>
                <button class="text-link link-button" type="button" data-storage-alert-close>Not now</button>
            </dialog>
        <?php endif; ?>
    </div>
<?php else: ?>
    <header class="public-header">
        <a class="brand public-brand" href="/" aria-label="ONSLO AI home"><?= brand_logo('onslo-logo-badge public-logo') ?></a>
        <nav aria-label="Account navigation">
            <a class="text-link header-login" href="/login">Login</a>
            <a class="button button-small header-cta" href="/register">Get Started FREE</a>
        </nav>
    </header>
    <main class="public-main"><?= $content ?></main>
    <footer class="public-footer">
        <span>© <?= gmdate('Y') ?> ONSLO AI</span>
        <span class="public-footer-links">
            <?php $legalPages = new App\Services\LegalPageService(app_db()); ?>
            <?php if ($legalPages->isPublished('terms')): ?><a href="/terms">Terms of Service</a><?php endif; ?>
            <?php if ($legalPages->isPublished('privacy')): ?><a href="/privacy">Privacy Policy</a><?php endif; ?>
            <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>
        </span>
    </footer>
<?php endif; ?>
<?php if ($user !== null): ?>
    <script src="/assets/js/shell.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/js/shell.js') ?>" defer></script>
<?php endif; ?>
<?php $remoteViewing = isset($_SESSION['remote_view']) && is_array($_SESSION['remote_view']) ? $_SESSION['remote_view'] : null; ?>
<?php if ($remoteViewing !== null): ?>
    <div class="remote-banner" role="alert">
        <span><?= icon_svg('eye', 'nav-icon') ?> Admin is currently viewing as <strong><?= e((string) $remoteViewing['target_public_id']) ?></strong> · read-only<?= !empty($remoteViewing['override']) ? ' · override' : '' ?></span>
        <form method="post" action="/remote-view/stop">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <button type="submit">Stop viewing</button>
        </form>
    </div>
<?php endif; ?>
<?php $notices = $user !== null && $remoteViewing === null ? (new App\Services\UserNotificationService(app_db()))->unread((int) $user['id']) : []; ?>
<?php if ($notices !== []): ?>
    <div class="notice-stack" role="region" aria-label="Notices">
        <?php foreach ($notices as $notice): ?>
            <section class="notice-card" role="alertdialog" aria-labelledby="notice-<?= (int) $notice['id'] ?>">
                <p class="eyebrow"><?= match ($notice['kind']) { 'admin_message', 'ticket_reply' => 'MESSAGE FROM ONSLO AI SUPPORT', 'remote_request' => 'PERMISSION REQUEST', default => 'NOTICE' } ?></p>
                <h3 id="notice-<?= (int) $notice['id'] ?>"><?= e((string) $notice['title']) ?></h3>
                <p><?= e((string) $notice['body']) ?></p>
                <?php if ($notice['kind'] === 'remote_request' && $notice['ref_id'] !== null): ?>
                    <form class="notice-answer" method="post" action="/remote-view/respond">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="id" value="<?= (int) $notice['ref_id'] ?>">
                        <input type="hidden" name="return" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? '/assistant')) ?>">
                        <button class="button" type="submit" name="answer" value="allow">Allow</button>
                        <button class="button button-secondary" type="submit" name="answer" value="deny">Deny</button>
                    </form>
                <?php else: ?>
                    <form method="post" action="/notifications/read">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="id" value="<?= (int) $notice['id'] ?>">
                        <input type="hidden" name="return" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? '/assistant')) ?>">
                        <button class="button" type="submit">OK</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if ($user !== null && str_starts_with((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/account/security')): ?>
    <script src="/assets/js/vendor/qrcode.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/js/vendor/qrcode.js') ?>" defer></script>
    <script src="/assets/js/security.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/js/security.js') ?>" defer></script>
<?php endif; ?>
<?php if ($user !== null && $user['is_admin']): ?>
    <script src="/assets/js/admin.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/js/admin.js') ?>" defer></script>
<?php elseif ($user !== null): ?>
    <script src="/assets/js/workspace.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/js/workspace.js') ?>" defer></script>
<?php endif; ?>
</body>
</html>
