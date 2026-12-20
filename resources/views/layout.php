<?php
// The theme is written on <html> by the server, so the first paint is already in the member's
// theme (no flash). Members default to dark; the home page is dark too; other signed-out pages use the light style.
$theme = $user !== null
    ? (new App\Services\ThemeService(app_db()))->forUser((int) $user['id'])
    : (!empty($isHome) ? App\Services\ThemeService::DARK : App\Services\ThemeService::LIGHT);
?>
<!doctype html>
<html lang="en" data-theme="<?= e($theme) ?>" data-bs-theme="<?= e($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="<?= $theme === 'dark' ? 'dark light' : 'light dark' ?>">
    <meta name="theme-color" content="<?= $theme === 'dark' ? '#080C13' : '#F5F7FB' ?>">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/favicon-32.png" sizes="32x32" type="image/png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <link rel="manifest" href="/site.webmanifest">
    <title><?= e(($title ?? 'Workspace') . ' · ' . $appName) ?></title>
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/css/app.css') ?>">
    <link rel="preload" href="/assets/fonts/inter-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="/assets/css/onslo.css?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/css/onslo.css') ?>">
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
// The platform shell reads every app from the AppRegistry: sidebar, app navigation, breadcrumbs.
$platformRegistry ??= new App\Platform\AppRegistry(app_db());
$currentApp = $platformRegistry->forPath($currentPath);
$shellPreferences = new App\Services\PreferenceService(app_db());
$sidebarCollapsed = (bool) $shellPreferences->get((int) $user['id'], 'shell.sidebar_collapsed', false);

/** One primary navigation destination: icon + label, with optional pin and expand controls. */
$navRow = static function (string $href, string $label, string $iconName, ?string $pinKey = null, ?string $treeId = null, bool $active = false, ?string $tileColor = null) use ($icon, $navigation, $csrfToken, $currentUri): string {
    $html = '<div class="nav-row">';
    $html .= '<a class="nav-link' . ($active ? ' active' : '') . '" href="' . e($href) . '" aria-label="' . e($label) . '" data-tooltip="' . e($label) . '" data-tooltip-pos="right"' . ($active ? ' aria-current="page"' : '') . '>'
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
if ($navigation !== null) {
    $moduleKey = $currentApp['key'] ?? null;
    // AppZone shows your My Apps list beside the store; installed apps in "window" mode do too.
    if ($currentPath === '/appzone' || ($currentPath === '/appzone/app' && (int) ($appWindowMode ?? 1) === 2)) {
        $moduleKey = 'apps';
    }
    $paneCounts = [
        'messages.new' => $navigation['messageCounts']['new'],
        'messages.read' => $navigation['messageCounts']['read'],
        'messages.priority' => $navigation['messageCounts']['priority'],
        'messages.sent' => $navigation['messageCounts']['sent'],
        'messages.trash' => $navigation['messageCounts']['trash'],
        'team.members' => '(' . ($teamSummary['memberCount'] ?? 0) . '/' . ($teamSummary['seatLimit'] ?? 0) . ')',
    ];
    $modulePaneConfig = [];
    foreach ($platformRegistry->all() as $registryApp) {
        if (!is_array($registryApp['module'])) {
            continue; // This app fills the window itself.
        }
        $links = [];
        foreach ($registryApp['module'] as $link) {
            if (isset($link['count'])) {
                $link['count'] = $paneCounts[$link['count']] ?? null;
            }
            $links[] = $link;
        }
        if ($registryApp['settings'] !== null) {
            $links[] = ['label' => $registryApp['name'] . ' settings', 'href' => $registryApp['settings'], 'icon' => 'settings'];
        }
        $modulePaneConfig[$registryApp['key']] = ['label' => $registryApp['name'], 'icon' => $registryApp['icon'], 'links' => $links];
    }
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
        $modulePaneConfig['admin'] = ['label' => 'Super Admin', 'icon' => 'lock', 'links' => $adminLinks];
    }
    $modulePane = $moduleKey !== null ? ($modulePaneConfig[$moduleKey] ?? null) : null;
    if ($moduleKey === 'apps') {
        $installedLinks = [];
        $modulePane['label'] = 'My Apps';
        foreach (($installedApps ?? []) as $app) {
            $key = (string) ($app['key'] ?? '');
            $isDefaultApp = in_array($key, ['wordbase', 'spreadsheets', 'notes'], true);
            $isInstalledAppZoneApp = $key === 'developer' || str_starts_with($key, 'appzone-');
            if (!empty($app['active']) && ($isDefaultApp || $isInstalledAppZoneApp)) {
                $installedLinks[] = [
                    'label' => (string) $app['label'],
                    'href' => (string) $app['href'],
                    'launchHref' => (string) ($app['launchHref'] ?? $app['href']),
                    'icon' => (string) $app['icon'],
                    'key' => $key,
                ];
            }
        }
        $modulePane['links'] = $installedLinks;
    }
    if ($moduleKey === 'calendar' && ($calendarSetup ?? null) !== null) {
        $modulePane = null;
    }
    if ($currentPath === '/storage'
        || ($currentPath === '/appzone/app' && (int) ($appWindowMode ?? 1) !== 2)
        || in_array($currentPath, ['/media-player', '/image-viewer', '/pdf-viewer'], true)) {
        // Apps home and Storage fill the big window, so no narrow pane.
        $modulePane = null;
    }
    if ($currentPath === '/assistant' && ($conversation ?? null) === null) {
        $modulePane = null;
    }
}
?>
    <div class="app-shell<?= $sidebarCollapsed ? ' sidebar-collapsed' : '' ?><?= $modulePane !== null ? ' has-module-pane' : '' ?><?= (int) ($appWindowMode ?? 0) === 3 ? ' is-app-fullscreen' : '' ?>" data-app-shell data-sidebar-collapsed="<?= $sidebarCollapsed ? 'true' : 'false' ?>" data-csrf="<?= e($csrfToken) ?>">
        <aside class="sidebar" id="app-sidebar" aria-label="Main navigation">
            <div class="sidebar-head">
                <a class="brand sidebar-brand" href="/assistant" aria-label="ONSLO AI home"><?php $brandSize = 'sm'; require __DIR__ . '/partials/brand.php'; ?></a>
                <button class="sidebar-toggle" type="button" data-sidebar-toggle aria-controls="app-sidebar" aria-expanded="true" aria-label="Collapse the sidebar to icons" title="Collapse to icons"><?= $icon('sidebar') ?></button>
            </div>
            <nav class="sidebar-nav" aria-label="Apps">
                <?php foreach ($platformRegistry->sidebar($user) as $sidebarIndex => $sidebarApp): ?>
                    <?php if (!$platformRegistry->isTurnedOn((int) $user['id'], $sidebarApp)) { continue; } ?>
                    <?php $sidebarActive = $currentApp !== null && $currentApp['id'] === $sidebarApp['id']; ?>
                    <?= $sidebarApp['key'] === 'team'
                        ? $item('team', $sidebarActive)
                        : $navRow($sidebarApp['route'], $sidebarApp['name'], $sidebarApp['icon'], null, null, $sidebarActive) ?>
                    <?php if ($sidebarApp['key'] === 'dashboard'): ?>
                        <div class="sidebar-create"><?php require __DIR__ . '/partials/create-menu.php'; ?></div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav>
            <div class="sidebar-resizer" data-sidebar-resizer role="separator" aria-orientation="vertical" aria-label="Resize sidebar" tabindex="0" title="Drag to resize. Double-click to reset."></div>
        </aside>
        <div class="sidebar-backdrop" data-sidebar-backdrop></div>

        <?php if ($modulePane !== null): ?>
            <aside class="module-pane module-pane-<?= e($moduleKey) ?>" id="app-module-pane" aria-label="<?= e($modulePane['label']) ?> navigation">
                <button class="module-pane-toggle" type="button" data-module-pane-toggle aria-controls="app-module-pane" aria-expanded="true" aria-label="Minimize module window" title="Minimize window"><?= $icon('close') ?></button>
                <div class="module-pane-identity">
                    <?= icon_tile($modulePane['icon'], 'lg') ?>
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
                    <div class="module-pane-assistant">
                        <a class="assistant-new-chat" href="/assistant"><span aria-hidden="true">+</span> New chat</a>
                        <form class="assistant-history-search" method="get" action="/assistant" role="search">
                            <label class="sr-only" for="assistant-search">Search recent queries</label>
                            <input id="assistant-search" type="search" name="search" value="<?= e($searchTerm ?? '') ?>" placeholder="Search">
                        </form>
                        <h3 id="assistant-history">Recent queries</h3>
                        <?php if ($conversations === []): ?>
                            <p class="assistant-history-empty">Your conversations will appear here.</p>
                        <?php else: ?>
                            <nav class="assistant-query-list" aria-label="Recent queries">
                                <?php foreach ($conversations as $item): ?>
                                    <details class="assistant-query <?= $conversation !== null && (int) $conversation['id'] === (int) $item['id'] ? 'active' : '' ?>">
                                        <summary>
                                            <a class="assistant-history-link" href="/assistant?conversation=<?= (int) $item['id'] ?>" <?= $conversation !== null && (int) $conversation['id'] === (int) $item['id'] ? 'aria-current="page"' : '' ?>><?= e($item['title']) ?></a>
                                        </summary>
                                        <div class="assistant-query-actions">
                                            <form method="post" action="/assistant/rename">
                                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                                <input type="hidden" name="conversation_id" value="<?= (int) $item['id'] ?>">
                                                <label class="sr-only" for="query-title-<?= (int) $item['id'] ?>">Rename query</label>
                                                <input id="query-title-<?= (int) $item['id'] ?>" type="text" name="title" value="<?= e($item['title']) ?>" maxlength="80" required>
                                                <button type="submit">Rename</button>
                                            </form>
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
                        <h3 class="assistant-project-heading" id="assistant-projects">Project folders</h3>
                        <?php if ($projectFolders === []): ?>
                            <p class="assistant-history-empty">Create a folder in Storage to organize projects.</p>
                        <?php else: ?>
                            <nav class="assistant-project-list" aria-label="Project folders">
                                <?php foreach ($projectFolders as $folder): ?>
                                    <a href="/storage?folder=<?= rawurlencode((string) $folder) ?>"><?= icon_tile('folder', 'xs') ?><span><?= e($folder) ?></span></a>
                                <?php endforeach; ?>
                            </nav>
                        <?php endif; ?>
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
                                <div class="module-pane-app-row" data-pane-app-row data-name="<?= e(mb_strtolower($moduleLink['label'])) ?>">
                                    <a class="module-pane-link" href="<?= e($moduleLink['launchHref']) ?>" title="Launch <?= e($moduleLink['label']) ?>">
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
            <?php
            $shell = new App\Platform\ShellContext(app_db());
            $shellPlan = $shell->planName((int) $user['id']);
            $shellUnread = !isset($_SESSION['remote_view']) ? $shell->unreadNotifications((int) $user['id']) : 0;
            $shellMessages = (int) ($navigation['messageCounts']['new'] ?? 0);
            $shellName = trim($user['first_name'] . ' ' . $user['last_name']);
            ?>
            <header class="app-header" data-app-header>
                <div class="app-header-start">
                    <button class="main-pane-toggle mobile-sidebar-toggle" type="button" data-sidebar-toggle aria-controls="app-sidebar" aria-expanded="false" aria-label="Open the menu" title="Menu"><?= $icon('menu') ?></button>
                    <?php if ($modulePane !== null): ?>
                        <button class="main-pane-toggle mobile-module-toggle" type="button" data-module-pane-mobile-toggle aria-controls="app-module-pane" aria-expanded="false" aria-label="Open <?= e($modulePane['label']) ?> navigation" title="<?= e($modulePane['label']) ?> navigation"><?= $icon('apps') ?></button>
                    <?php endif; ?>
                    <nav class="app-breadcrumbs" aria-label="Breadcrumb">
                        <ol>
                            <?php foreach (App\Platform\ShellContext::breadcrumbs($currentApp, $title ?? null) as $crumb): ?>
                                <li><?= $crumb['href'] !== null ? '<a href="' . e($crumb['href']) . '">' . e($crumb['label']) . '</a>' : '<span aria-current="page">' . e($crumb['label']) . '</span>' ?></li>
                            <?php endforeach; ?>
                        </ol>
                    </nav>
                </div>
                <button class="app-search-trigger" type="button" data-command-open aria-haspopup="dialog" aria-label="Search ONSLO (Ctrl+K)">
                    <?= App\View\Ui::icon('search') ?><span>Search ONSLO</span><kbd data-shortcut-label>Ctrl K</kbd>
                </button>
                <div class="app-header-end">
                    <a class="app-header-icon" href="/messenger?view=new" aria-label="Messages<?= $shellMessages > 0 ? ', ' . $shellMessages . ' unread' : '' ?>" data-tooltip="Messages" data-tooltip-pos="bottom">
                        <?= App\View\Ui::icon('messenger') ?><?php if ($shellMessages > 0): ?><span class="app-header-badge"><?= $shellMessages > 99 ? '99+' : $shellMessages ?></span><?php endif; ?>
                    </a>
                    <div class="app-notifications" data-notifications>
                        <button class="app-header-icon" type="button" data-notifications-toggle aria-expanded="false" aria-controls="app-notifications-panel" aria-label="Notifications<?= $shellUnread > 0 ? ', ' . $shellUnread . ' unread' : '' ?>" data-tooltip="Notifications" data-tooltip-pos="bottom">
                            <?= App\View\Ui::icon('bell') ?><span class="app-header-badge" data-notifications-count<?= $shellUnread === 0 ? ' hidden' : '' ?>><?= $shellUnread > 99 ? '99+' : $shellUnread ?></span>
                        </button>
                        <section class="app-notifications-panel" id="app-notifications-panel" aria-label="Notifications" hidden>
                            <header class="app-notifications-head">
                                <h2>Notifications</h2>
                                <button class="ui-link" type="button" data-notifications-read-all>Mark all as read</button>
                            </header>
                            <div class="app-notifications-list" data-notifications-list aria-live="polite"><?= App\View\Ui::skeleton('list', 3) ?></div>
                            <footer class="app-notifications-foot"><a class="ui-link" href="/notifications">See all notifications</a><a class="ui-link" href="/notifications#preferences">Preferences</a></footer>
                        </section>
                    </div>
                    <form method="post" action="/settings/theme" class="theme-toggle-form">
                        <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="theme" value="<?= $theme === 'dark' ? 'light' : 'dark' ?>">
                        <input type="hidden" name="return" value="<?= e($currentUri) ?>">
                        <button class="app-header-icon theme-toggle" type="submit" data-theme-toggle data-csrf="<?= e($csrfToken) ?>" aria-pressed="<?= $theme === 'light' ? 'true' : 'false' ?>"
                                aria-label="<?= $theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode' ?>" data-tooltip="Theme" data-tooltip-pos="bottom">
                            <?= App\View\Ui::icon('sun', 'theme-icon-dark') ?><?= App\View\Ui::icon('moon', 'theme-icon-light') ?>
                        </button>
                    </form>
                    <div class="ui-dropdown app-account" data-ui-dropdown>
                        <button class="app-account-trigger" type="button" data-ui-dropdown-trigger aria-haspopup="menu" aria-expanded="false" aria-controls="app-account-menu">
                            <?= App\View\Ui::avatar((int) $user['id'], $shellName, 'sm') ?>
                            <span class="app-account-text"><strong><?= e($shellName) ?></strong><?php if ($shellPlan !== null): ?><small><?= e($shellPlan) ?> plan</small><?php endif; ?></span>
                            <?= App\View\Ui::icon('down', 'ui-icon-sm') ?>
                        </button>
                        <div class="ui-dropdown__menu app-account-menu" id="app-account-menu" role="menu" hidden>
                            <div class="app-account-card">
                                <?= App\View\Ui::avatar((int) $user['id'], $shellName, 'lg') ?>
                                <div><strong><?= e($shellName) ?></strong><span><?= e($user['email']) ?></span><span>ID <?= e($user['user_id']) ?><?= $shellPlan !== null ? ' · ' . e($shellPlan) . ' plan' : '' ?></span></div>
                            </div>
                            <div class="ui-dropdown__divider" role="separator"></div>
                            <a class="ui-dropdown__item" role="menuitem" href="/profile"><?= App\View\Ui::icon('users') ?><span>Account profile</span></a>
                            <a class="ui-dropdown__item" role="menuitem" href="/settings"><?= App\View\Ui::icon('settings') ?><span>Settings</span></a>
                            <a class="ui-dropdown__item" role="menuitem" href="/notifications"><?= App\View\Ui::icon('bell') ?><span>Notifications</span></a>
                            <a class="ui-dropdown__item" role="menuitem" href="/billing"><?= App\View\Ui::icon('billing') ?><span>Billing and plan</span></a>
                            <a class="ui-dropdown__item" role="menuitem" href="/help"><?= App\View\Ui::icon('help') ?><span>Help</span></a>
                            <div class="ui-dropdown__divider" role="separator"></div>
                            <form method="post" action="/logout">
                                <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                                <button class="ui-dropdown__item" role="menuitem" type="submit"><?= App\View\Ui::icon('logout') ?><span>Sign out</span></button>
                            </form>
                        </div>
                    </div>
                    <button class="main-pane-toggle" type="button" data-main-pane-toggle aria-controls="app-main-content" aria-expanded="true" aria-label="Minimize main window" title="Minimize main window"><?= $icon('sidebar') ?></button>
                </div>
            </header>
            <?php $shellFlash = isset($flashMessage) ? null : take_flash_message(); ?>
            <div class="workspace"><?php if ($shellFlash !== null): ?><div class="admin-alert <?= e($shellFlash['type']) ?>" role="status"><?= e($shellFlash['message']) ?></div><?php endif; ?><?= $content ?></div>
        </main>
        <?php
        // Storage warnings at 80, 87, 92, 96, 98, 99 and 100% full.
        $storageWarnLevel = 0;
        $storageWarnPercent = 0;
        try {
            $storageWarnStatement = app_db()->prepare('SELECT used_bytes, quota_bytes FROM storage_accounts WHERE user_id = :user_id');
            $storageWarnStatement->execute(['user_id' => $user['id']]);
            $storageWarnRow = $storageWarnStatement->fetch(PDO::FETCH_ASSOC);
            if (is_array($storageWarnRow) && (int) $storageWarnRow['quota_bytes'] > 0) {
                $storageWarnPercent = (int) floor((int) $storageWarnRow['used_bytes'] / (int) $storageWarnRow['quota_bytes'] * 100);
                foreach ([100, 99, 98, 96, 92, 87, 80] as $storageWarnStep) {
                    if ($storageWarnPercent >= $storageWarnStep) {
                        $storageWarnLevel = $storageWarnStep;
                        break;
                    }
                }
            }
        } catch (Throwable) {
        }
        ?>
        <?php if ($storageWarnLevel > 0): ?>
            <?php
            $storageWarnClass = $storageWarnLevel >= 100 ? 'is-full' : ($storageWarnLevel >= 98 ? 'is-critical' : ($storageWarnLevel >= 92 ? 'is-high' : 'is-low'));
            $storageWarnTitle = $storageWarnLevel >= 100 ? 'Your storage is FULL' : 'Your storage is ' . $storageWarnPercent . '% full';
            $storageWarnText = match (true) {
                $storageWarnLevel >= 100 => 'You have no space left. New uploads, saves and app data will fail, and you could start losing files and work. Add storage immediately.',
                $storageWarnLevel >= 98 => 'You are almost out of space. Uploads and saves will soon stop working. Add storage now to avoid losing work.',
                $storageWarnLevel >= 92 => 'You are running low on space. Purchase more storage soon so your files and apps keep working.',
                default => 'You are using most of your storage. Purchase more storage or free up space in the Trash Bin.',
            };
            ?>
            <dialog class="storage-alert <?= $storageWarnClass ?>" data-storage-alert data-level="<?= $storageWarnLevel ?>" aria-labelledby="storage-alert-title">
                <div class="storage-alert-icon" aria-hidden="true">!</div>
                <h2 id="storage-alert-title"><?= e($storageWarnTitle) ?></h2>
                <div class="storage-alert-meter" aria-hidden="true"><progress max="100" value="<?= min(100, $storageWarnPercent) ?>"></progress><span><?= min(100, $storageWarnPercent) ?>%</span></div>
                <p><?= e($storageWarnText) ?></p>
                <div class="storage-alert-actions">
                    <a class="button storage-alert-buy" href="/billing">Purchase more Storage</a>
                    <button class="button button-secondary" type="button" data-storage-alert-close><?= $storageWarnLevel >= 100 ? 'Remind me later' : 'Not now' ?></button>
                </div>
            </dialog>
        <?php endif; ?>
    </div>
<?php else: ?>
    <header class="public-header<?= !empty($isHome) ? ' public-header--home' : '' ?>">
        <a class="brand" href="/" aria-label="ONSLO AI home"><?php $brandSize = !empty($isHome) ? 'lg' : 'md'; require __DIR__ . '/partials/brand.php'; ?></a>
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
    <script src="/assets/js/ui.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/js/ui.js') ?>" defer></script>
    <script src="/assets/js/platform.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/js/platform.js') ?>" defer></script>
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
<?php if ($user !== null): ?>
    <dialog class="command-palette" id="command-palette" aria-label="Search ONSLO" data-command-palette>
        <form class="command-palette-form" method="get" action="/search" role="search">
            <?= App\View\Ui::icon('search') ?>
            <input class="command-palette-input" type="search" name="q" placeholder="Search apps, files, members, conversations, docs and events…" autocomplete="off" spellcheck="false"
                   role="combobox" aria-expanded="false" aria-controls="command-palette-results" aria-autocomplete="list" aria-label="Search ONSLO" data-command-input>
            <kbd>Esc</kbd>
        </form>
        <div class="command-palette-results" id="command-palette-results" role="listbox" aria-label="Results" data-command-results>
            <p class="command-palette-hint">Type at least 2 letters. Use ↑ ↓ to move, Enter to open.</p>
        </div>
        <footer class="command-palette-foot"><span><kbd>↵</kbd> open</span><span><kbd>↑</kbd><kbd>↓</kbd> move</span><span><kbd>Esc</kbd> close</span><a class="ui-link" href="/search" data-command-all>See all results</a></footer>
    </dialog>
<?php endif; ?>
<?php $notices = $user !== null && $remoteViewing === null ? (new App\Services\UserNotificationService(app_db()))->popups((int) $user['id']) : []; ?>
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
<?php if ($user !== null && $user['is_admin']): ?>
    <script src="/assets/js/admin.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/js/admin.js') ?>" defer></script>
<?php elseif ($user !== null): ?>
    <script src="/assets/js/workspace.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/public/assets/js/workspace.js') ?>" defer></script>
<?php endif; ?>
</body>
</html>
