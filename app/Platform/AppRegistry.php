<?php

declare(strict_types=1);

namespace App\Platform;

use App\Services\NavigationService;
use PDO;
use PDOException;

/**
 * The one list of ONSLO applications. The sidebar, each app's own navigation, breadcrumbs,
 * search, the access gate and the Apps pages all read it, so an app is described in one place.
 *
 * Identity: `id` (e.g. "onslo.messenger") is permanent and is what code, preferences, activity
 * and notifications store. `name` is only for display; renaming an app never breaks anything.
 *
 * Fields per app:
 *   id, name, description, icon, version, route (home URL), paths (URL prefixes the app owns),
 *   status (active|beta|coming_soon), install (core = always on; default = on unless the member
 *   turns it off; appzone = installed from AppZone), permissions (member|admin|installed),
 *   nav (sidebar order or null), module (app-specific navigation; null = the app fills the
 *   window), settings (URL of the app's settings or null).
 */
final class AppRegistry
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_BETA = 'beta';

    /** Permission keys understood by AppGate. */
    public const PERMISSION_MEMBER = 'member';
    public const PERMISSION_ADMIN = 'admin';
    public const PERMISSION_INSTALLED = 'installed';

    /** @var array<string, array<string, mixed>> */
    private const APPS = [
        'onslo.dashboard' => [
            'key' => 'dashboard', 'name' => 'Dashboard', 'icon' => 'dashboard', 'version' => '1.0.0',
            'description' => 'Your workspace at a glance.',
            'route' => '/dashboard', 'paths' => ['/dashboard'],
            'install' => 'core', 'permissions' => ['member'], 'nav' => 10, 'module' => null,
        ],
        'onslo.assistant' => [
            'key' => 'assistant', 'name' => 'Assistant', 'icon' => 'assistant', 'version' => '1.0.0',
            'description' => 'Chat with Assistant.',
            'route' => '/assistant', 'paths' => ['/assistant'],
            'install' => 'core', 'permissions' => ['member'], 'nav' => 20,
            'module' => [
                ['label' => 'New chat', 'href' => '/assistant', 'icon' => 'robot'],
                ['label' => 'Recent queries', 'href' => '/assistant#assistant-history', 'icon' => 'robot'],
                ['label' => 'Project folders', 'href' => '/assistant#assistant-projects', 'icon' => 'folder'],
            ],
        ],
        'onslo.messenger' => [
            'key' => 'messenger', 'name' => 'Messenger', 'icon' => 'messenger', 'version' => '1.0.0',
            'description' => 'Messages with other users.',
            'route' => '/messenger', 'paths' => ['/messenger'],
            'install' => 'core', 'permissions' => ['member'], 'nav' => 30,
            'module' => [
                ['label' => 'Unread', 'href' => '/messenger?view=new', 'icon' => 'mail-new', 'count' => 'messages.new'],
                ['label' => 'Read', 'href' => '/messenger?view=read', 'icon' => 'mail-read', 'count' => 'messages.read'],
                ['label' => 'Important', 'href' => '/messenger?view=priority', 'icon' => 'priority', 'count' => 'messages.priority'],
                ['label' => 'Sent', 'href' => '/messenger?view=sent', 'icon' => 'mail-read', 'count' => 'messages.sent'],
                ['label' => 'Trash', 'href' => '/messenger?view=trash', 'icon' => 'trash', 'count' => 'messages.trash'],
                ['label' => 'Compose', 'href' => '/messenger/compose', 'icon' => 'compose'],
            ],
        ],
        'onslo.calendar' => [
            'key' => 'calendar', 'name' => 'Calendar', 'icon' => 'calendar', 'version' => '1.0.0',
            'description' => 'Events and your schedule.',
            'route' => '/calendar', 'paths' => ['/calendar'],
            'install' => 'core', 'permissions' => ['member'], 'nav' => 40,
            'module' => [
                ['label' => 'Calendar view', 'href' => '/calendar', 'icon' => 'calendar'],
                ['label' => 'Add event', 'href' => '/calendar#event-form', 'icon' => 'calendar'],
            ],
        ],
        'onslo.apps' => [
            'key' => 'apps', 'name' => 'Apps', 'icon' => 'apps', 'version' => '1.0.0',
            'description' => 'Every app you have, in one place.',
            'route' => '/apps', 'paths' => ['/apps'],
            'install' => 'core', 'permissions' => ['member'], 'nav' => 50,
            'module' => [], // Filled with the member's installed apps by the layout.
        ],
        'onslo.appzone' => [
            'key' => 'appzone', 'name' => 'AppZone', 'icon' => 'appzone', 'version' => '1.0.0',
            'description' => 'Find and install more apps.',
            'route' => '/appzone', 'paths' => ['/appzone'],
            'install' => 'core', 'permissions' => ['member'], 'nav' => 60,
            'module' => [], // Shows your My Apps list beside the store (filled by the layout).
        ],
        'onslo.developer' => [
            'key' => 'developer', 'name' => 'Developer', 'icon' => 'developer', 'version' => '1.0.0',
            'description' => 'Build apps, widgets and themes.',
            'route' => '/developer', 'paths' => ['/developer'],
            'install' => 'appzone', 'install_url' => '/developer',
            'permissions' => ['member', 'installed'], 'nav' => 70,
            'module' => [
                ['label' => 'Developer tools', 'href' => '/developer', 'icon' => 'developer'],
            ],
        ],
        'onslo.storage' => [
            'key' => 'storage', 'name' => 'Storage', 'icon' => 'storage', 'version' => '1.0.0',
            'description' => 'Your private files and folders.',
            'route' => '/storage', 'paths' => ['/storage'],
            'install' => 'core', 'permissions' => ['member'], 'nav' => 80, 'module' => null,
        ],
        'onslo.team' => [
            'key' => 'team', 'name' => 'Team', 'icon' => 'team', 'version' => '1.0.0',
            'description' => 'Your team members and invitations.',
            'route' => '/team', 'paths' => ['/team'],
            'install' => 'core', 'permissions' => ['member'], 'nav' => 90,
            'module' => [
                ['label' => 'Team Members', 'href' => '/team', 'icon' => 'team', 'count' => 'team.members'],
            ],
        ],
        'onslo.help' => [
            'key' => 'help', 'name' => 'Help', 'icon' => 'help', 'version' => '1.0.0',
            'description' => 'Documentation and support.',
            'route' => '/help', 'paths' => ['/help'],
            'install' => 'core', 'permissions' => ['member'], 'nav' => 100,
            'module' => [
                ['label' => 'Documentation', 'href' => '/help#documentation', 'icon' => 'pages'],
                ['label' => 'Contact support', 'href' => '/help/tickets#new', 'icon' => 'headset'],
                ['label' => 'My tickets', 'href' => '/help/tickets#my-tickets', 'icon' => 'mail-read'],
            ],
        ],
        'onslo.settings' => [
            'key' => 'settings', 'name' => 'Settings', 'icon' => 'settings', 'version' => '1.0.0',
            'description' => 'Appearance, notifications, billing and your account.',
            'route' => '/settings', 'paths' => ['/settings', '/billing', '/profile', '/notifications'],
            'install' => 'core', 'permissions' => ['member'], 'nav' => 110,
            'module' => [
                ['label' => 'Workspace settings', 'href' => '/settings', 'icon' => 'settings'],
                ['label' => 'Notifications', 'href' => '/notifications', 'icon' => 'bell'],
                ['label' => 'Billing', 'href' => '/billing', 'icon' => 'billing'],
                ['label' => 'Account profile', 'href' => '/profile', 'icon' => 'users'],
            ],
        ],
        'onslo.admin' => [
            'key' => 'admin', 'name' => 'Admin', 'icon' => 'admin', 'version' => '1.0.0',
            'description' => 'Run the platform: health, members, support, money and storage.',
            'route' => '/admin', 'paths' => ['/admin', '/design-system'],
            'install' => 'core', 'permissions' => ['admin'], 'nav' => 120,
            'module' => [], // Filled with the admin sections by the layout.
        ],
        'onslo.wordbase' => [
            'key' => 'wordbase', 'name' => 'Wordbase', 'icon' => 'wordbase', 'version' => '1.0.0',
            'description' => 'Write docs, notes and plans.',
            'route' => '/wordbase', 'paths' => ['/wordbase'],
            'install' => 'default', 'permissions' => ['member'], 'nav' => null,
            'module' => [
                ['label' => 'Documents', 'href' => '/wordbase', 'icon' => 'wordbase'],
                ['label' => 'Notes', 'href' => '/wordbase?view=notes', 'icon' => 'note'],
            ],
        ],
        'onslo.spreadsheets' => [
            'key' => 'spreadsheets', 'name' => 'Spreadsheets', 'icon' => 'spreadsheets', 'version' => '1.0.0',
            'description' => 'Tables, budgets and formulas.',
            'route' => '/spreadsheets', 'paths' => ['/spreadsheets'],
            'install' => 'default', 'permissions' => ['member'], 'nav' => null,
            'module' => [['label' => 'Open Spreadsheets', 'href' => '/spreadsheets', 'icon' => 'spreadsheets']],
        ],
        'onslo.codebase' => [
            'key' => 'codebase', 'name' => 'Codebase', 'icon' => 'codebase', 'version' => '1.0.0',
            'description' => 'Write and organize code.',
            'route' => '/codebase', 'paths' => ['/codebase'],
            'install' => 'default', 'permissions' => ['member'], 'nav' => null,
            'module' => [['label' => 'Open Codebase', 'href' => '/codebase', 'icon' => 'codebase']],
        ],
    ];

    /** @var array<int, list<string>> per-request cache of AppZone install URLs per member */
    private array $installed = [];

    public function __construct(private readonly ?PDO $pdo = null)
    {
    }

    /** @return array<string, array<string, mixed>> every app, keyed by permanent id */
    public function all(): array
    {
        $apps = [];
        foreach (self::APPS as $id => $app) {
            $apps[$id] = ['id' => $id, 'status' => self::STATUS_ACTIVE, 'settings' => null] + $app;
        }

        return $apps;
    }

    /** @return array<string, mixed>|null */
    public function get(string $id): ?array
    {
        return $this->all()[$id] ?? null;
    }

    /** Find an app by its short key (the old NavigationService keys), e.g. "messenger". */
    public function byKey(string $key): ?array
    {
        foreach ($this->all() as $app) {
            if ($app['key'] === $key) {
                return $app;
            }
        }

        return null;
    }

    /** The app that owns a URL path (longest matching prefix wins), or null. */
    public function forPath(string $path): ?array
    {
        $best = null;
        $bestLength = -1;
        foreach ($this->all() as $app) {
            foreach ($app['paths'] as $prefix) {
                if (($path === $prefix || str_starts_with($path, rtrim($prefix, '/') . '/')) && strlen($prefix) > $bestLength) {
                    $best = $app;
                    $bestLength = strlen($prefix);
                }
            }
        }

        return $best;
    }

    /**
     * Sidebar destinations this member may use, in order.
     *
     * @return list<array<string, mixed>>
     */
    public function sidebar(array $user): array
    {
        $items = array_filter($this->all(), fn (array $app): bool => $app['nav'] !== null && $this->canUse($user, $app));
        uasort($items, static fn (array $a, array $b): int => $a['nav'] <=> $b['nav']);

        return array_values($items);
    }

    /** Can this member open the app? (Backend check; AppGate uses it on every request.) */
    public function canUse(array $user, array $app): bool
    {
        foreach ($app['permissions'] as $permission) {
            $allowed = match ($permission) {
                self::PERMISSION_MEMBER => isset($user['id']),
                self::PERMISSION_ADMIN => !empty($user['is_admin']),
                self::PERMISSION_INSTALLED => $this->isInstalled((int) $user['id'], $app),
                default => false, // Unknown permission: deny.
            };
            if (!$allowed) {
                return false;
            }
        }

        return true;
    }

    /** Installation status: core and default apps are always installed; AppZone apps when installed. */
    public function isInstalled(int $userId, array $app): bool
    {
        if ($app['install'] !== 'appzone') {
            return true;
        }
        if ($this->pdo === null) {
            return false;
        }
        if (!isset($this->installed[$userId])) {
            try {
                $statement = $this->pdo->prepare(
                    'SELECT i.launch_url FROM appzone_installs x JOIN appzone_items i ON i.id = x.app_id WHERE x.user_id = :user_id'
                );
                $statement->execute(['user_id' => $userId]);
                $this->installed[$userId] = array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
            } catch (PDOException) {
                $this->installed[$userId] = [];
            }
        }

        return in_array($app['install_url'] ?? $app['route'], $this->installed[$userId], true);
    }

    /** Apps the member turned off in My Apps (only "default" apps can be turned off). */
    public function isTurnedOn(int $userId, array $app): bool
    {
        if ($app['install'] !== 'default' || $this->pdo === null) {
            return true;
        }

        return !in_array($app['key'], (new NavigationService($this->pdo))->inactiveKeys($userId), true);
    }
}
