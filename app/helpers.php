<?php

declare(strict_types=1);

use App\Support\Csrf;
use App\Support\Env;

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

function current_user(): ?array
{
    if (!isset($_SESSION['user_id']) || !is_int($_SESSION['user_id'])) {
        return null;
    }

    $pdo = app_db();
    $base = "SELECT u.id, u.user_id, u.email, u.first_name, u.last_name,
                    CASE WHEN a.role_key = 'super_admin' THEN 1 ELSE 0 END AS is_admin%s
             FROM users u
             LEFT JOIN admin_users a ON a.user_id = u.id
             WHERE u.id = :id LIMIT 1";
    try {
        $statement = $pdo->prepare(sprintf($base, ', u.account_status, u.last_seen_at'));
        $statement->execute(['id' => $_SESSION['user_id']]);
    } catch (PDOException) {
        // Before the Members database update: the status columns don't exist yet.
        $statement = $pdo->prepare(sprintf($base, ''));
        $statement->execute(['id' => $_SESSION['user_id']]);
    }
    $user = $statement->fetch(PDO::FETCH_ASSOC);

    if ($user === false) {
        return null;
    }
    $user['is_admin'] = (bool) $user['is_admin'];

    // Suspended members are signed out straight away (admins can't be suspended).
    if (($user['account_status'] ?? 'active') === 'suspended' && !$user['is_admin']) {
        unset($_SESSION['user_id']);

        return null;
    }

    // Sessions signed out from Account → Security (or by a password reset) end here, on their next request.
    // While an admin views as a member, the session belongs to the admin.
    $sessionOwner = isset($_SESSION['remote_view']['admin_id']) ? (int) $_SESSION['remote_view']['admin_id'] : (int) $user['id'];
    if (!(new App\Services\SessionService($pdo))->isValid($sessionOwner)) {
        $_SESSION = [];
        session_regenerate_id(true);

        return null;
    }

    // Remember when the member was last active (at most once a minute), for "Online" in Admin → Members.
    if (array_key_exists('last_seen_at', $user) && !isset($_SESSION['remote_view'])
        && (!is_string($user['last_seen_at']) || strtotime($user['last_seen_at'] . ' UTC') < time() - 60)) {
        try {
            $pdo->prepare('UPDATE users SET last_seen_at = :now WHERE id = :id')
                ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $user['id']]);
        } catch (PDOException) {
        }
    }
    unset($user['account_status'], $user['last_seen_at']);

    return $user;
}

function set_flash_message(string $type, string $message): void
{
    $_SESSION['_flash_message'] = ['type' => $type, 'message' => $message];
}

function take_flash_message(): ?array
{
    $message = $_SESSION['_flash_message'] ?? null;
    unset($_SESSION['_flash_message']);

    return is_array($message) ? $message : null;
}

function render(string $template, array $data = [], int $status = 200): void
{
    http_response_code($status);
    $viewPath = dirname(__DIR__) . '/resources/views/' . $template . '.php';
    if (!is_file($viewPath)) {
        throw new RuntimeException('Requested view does not exist.');
    }

    $data['user'] ??= current_user();
    $data['csrfToken'] = Csrf::token();
    $data['appName'] = Env::get('APP_NAME', 'ONSLO AI');
    $data['supportEmail'] = Env::get('SUPPORT_EMAIL', 'support@onslo.ai');
    extract($data, EXTR_SKIP);

    ob_start();
    require $viewPath;
    $content = (string) ob_get_clean();
    require dirname(__DIR__) . '/resources/views/layout.php';
}

/** Inner SVG markup for a named stroke icon (see resources/views/partials/icons.php). */
function icon_paths(string $name): string
{
    static $paths = null;
    $paths ??= require dirname(__DIR__) . '/resources/views/partials/icons.php';

    return $paths[$name] ?? $paths['app'];
}

/** A plain stroke icon. Used on the blue top bar and for small controls. */
function icon_svg(string $name, string $class = 'nav-icon'): string
{
    return '<svg class="' . e($class) . '" viewBox="0 0 24 24" aria-hidden="true">' . icon_paths($name) . '</svg>';
}

/** Each icon's own tile color. Anything unlisted falls back to slate. */
const ICON_TILE_COLORS = [
    'dashboard' => 'blue', 'assistant' => 'violet', 'robot' => 'violet', 'storage' => 'teal', 'drive' => 'cyan',
    'calendar' => 'red', 'messenger' => 'green', 'mail-new' => 'green', 'mail-read' => 'lime', 'priority' => 'orange',
    'compose' => 'sky', 'wordbase' => 'blue', 'spreadsheets' => 'cyan', 'codebase' => 'slate', 'appzone' => 'orange',
    'developer' => 'stone', 'billing' => 'amber', 'settings' => 'gray', 'gear' => 'gray', 'help' => 'sky',
    'bell' => 'amber', 'headset' => 'pink', 'overview' => 'purple', 'clock' => 'cyan', 'weather' => 'sky',
    'pages' => 'fuchsia', 'apps' => 'blue', 'widgets' => 'violet', 'more' => 'slate', 'copy' => 'teal',
    'trash' => 'rose', 'note' => 'stone', 'window' => 'indigo', 'link' => 'sky', 'home' => 'orange',
    'star' => 'amber', 'heart' => 'rose', 'globe' => 'emerald', 'folder' => 'cyan', 'users' => 'purple', 'team' => 'purple', 'contacts' => 'teal',
    'admin' => 'red', 'lock' => 'red', 'terminal' => 'slate', 'activity' => 'green', 'eye' => 'blue', 'search' => 'slate', 'welcome' => 'pink', 'app' => 'slate', 'logout' => 'gray',
];

const ICON_TILE_PALETTE = ['blue', 'violet', 'teal', 'cyan', 'red', 'green', 'lime', 'orange', 'sky', 'indigo', 'emerald',
    'slate', 'stone', 'amber', 'gray', 'pink', 'purple', 'fuchsia', 'rose', 'yellow'];

/** A square tile in the icon's own color with a white icon. Pass $color to override. */
function icon_tile(string $name, string $size = '', ?string $color = null): string
{
    $color = in_array($color, ICON_TILE_PALETTE, true) ? $color : (ICON_TILE_COLORS[$name] ?? 'slate');

    // Wordbase, Notes and Spreadsheets always use their own app colours (see .app-icon-* in app.css).
    $appIcon = in_array($name, ['wordbase', 'note', 'spreadsheets'], true) ? ' app-icon-' . $name : '';

    return '<span class="icon-tile tile-' . $color . $appIcon . ($size !== '' ? ' icon-tile-' . e($size) : '') . '" aria-hidden="true">'
        . icon_svg($name, 'icon-tile-svg') . '</span>';
}

/** [public id, picture version] for a member with a profile picture, or null. Looked up once per request. */
function user_avatar_info(int $userId): ?array
{
    static $cache = [];
    if (!array_key_exists($userId, $cache)) {
        try {
            $statement = app_db()->prepare('SELECT user_id, avatar_updated_at FROM users WHERE id = :id');
            $statement->execute(['id' => $userId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            $cache[$userId] = is_array($row) && is_string($row['avatar_updated_at'] ?? null) ? [(string) $row['user_id'], (string) $row['avatar_updated_at']] : null;
        } catch (PDOException) {
            $cache[$userId] = null; // before the profile-picture migration runs
        }
    }

    return $cache[$userId];
}

function user_avatar_version(int $userId): ?string
{
    return user_avatar_info($userId)[1] ?? null;
}

function user_avatar(int|string $userId, string $name, string $size = ''): string
{
    $picture = is_numeric($userId) ? user_avatar_info((int) $userId) : null;
    if ($picture !== null) {
        $class = 'avatar user-avatar avatar-picture' . ($size !== '' ? ' avatar-' . e($size) : '');

        return '<img class="' . $class . '" src="/account/avatar?u=' . rawurlencode($picture[0]) . '&amp;v=' . rawurlencode((string) strtotime($picture[1] . ' UTC'))
            . '" alt="' . e($name) . '" title="' . e($name) . '" width="40" height="40">';
    }
    $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $initials = $parts === [] ? '?' : mb_strtoupper(mb_substr($parts[0], 0, 1));
    if (count($parts) > 1) {
        $initials .= mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1));
    }
    $color = hexdec(substr(hash('sha256', (string) $userId), 0, 8)) % 8;
    $class = 'avatar user-avatar avatar-color-' . $color . ($size !== '' ? ' avatar-' . e($size) : '');

    return '<span class="' . $class . '" title="' . e($name) . '" aria-label="' . e($name) . '">' . e($initials) . '</span>';
}

/** A safe AppZone picture path: a built-in AppZone image or an uploaded .app listing image. */
function appzone_image_url(mixed $path, string $fallback = '/assets/images/appzone/default.svg'): string
{
    if (!is_string($path) || str_contains($path, '..') || preg_match('/[\s"<>\\\\]/', $path) === 1) {
        return $fallback;
    }

    return str_starts_with($path, '/assets/images/appzone/') || str_starts_with($path, '/uploads/appzone/') ? $path : $fallback;
}


/**
 * ONSLO AI brand assets, all in public/assets/ (see docs/brand.md). Every page uses these helpers so the
 * logo and icons come from one place. URLs carry the file's modification time so browsers pick up changes.
 */
function brand_asset_url(string $file): string
{
    $file = ltrim($file, '/');

    return '/assets/' . $file . '?v=' . (int) @filemtime(dirname(__DIR__) . '/public/assets/' . $file);
}

/**
 * The full ONSLO AI logo (transparent web copy of public/assets/onslo-ai-logo.png). Its white letters need a
 * dark surface: add the "onslo-logo-badge" class on light backgrounds to sit it on the logo's own black.
 */
function brand_logo(string $class = '', string $alt = 'ONSLO AI'): string
{
    return '<img class="onslo-logo' . ($class !== '' ? ' ' . e($class) : '') . '" src="' . e(brand_asset_url('onslo-ai-logo-web.png'))
        . '" alt="' . e($alt) . '" width="1200" height="209" decoding="async">';
}

/** The ONSLO symbol on its black tile (collapsed menus, small spaces). */
function brand_icon(string $class = '', int $size = 64, string $alt = 'ONSLO AI'): string
{
    $file = in_array($size, [16, 32, 48, 64, 128, 256], true) ? 'onslo-icon-' . $size . '.png' : 'onslo-icon-64.png';

    return '<img class="onslo-icon' . ($class !== '' ? ' ' . e($class) : '') . '" src="' . e(brand_asset_url($file))
        . '" alt="' . e($alt) . '" width="' . $size . '" height="' . $size . '" decoding="async">';
}
