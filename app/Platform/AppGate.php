<?php

declare(strict_types=1);

namespace App\Platform;

/**
 * Server-side access check for every request, before any controller runs. If the URL belongs
 * to an app in the AppRegistry and the signed-in member may not use it, the request stops here,
 * whatever the navigation shows. Signed-out visitors are left to each controller (which sends
 * them to the login page). Record-level checks (whose file, whose event) stay in the services.
 */
final class AppGate
{
    public function __construct(private readonly AppRegistry $registry)
    {
    }

    /**
     * @return array{allowed: bool, app: ?array, reason: ?string, redirect: ?string}
     */
    public function check(?array $user, string $path): array
    {
        $app = $this->registry->forPath($path);
        if ($app === null || $user === null) {
            return ['allowed' => true, 'app' => $app, 'reason' => null, 'redirect' => null];
        }
        if ($this->registry->canUse($user, $app)) {
            return ['allowed' => true, 'app' => $app, 'reason' => null, 'redirect' => null];
        }
        if (in_array(AppRegistry::PERMISSION_INSTALLED, $app['permissions'], true) && !$this->registry->isInstalled((int) $user['id'], $app)) {
            return ['allowed' => false, 'app' => $app, 'reason' => 'Install ' . $app['name'] . ' from AppZone to open it.', 'redirect' => '/appzone'];
        }

        return ['allowed' => false, 'app' => $app, 'reason' => 'You don\'t have access to ' . $app['name'] . '.', 'redirect' => null];
    }

    /** Stops the request when access is denied: a redirect for missing installs, otherwise 403. */
    public function enforce(?array $user, string $path, string $method): bool
    {
        $result = $this->check($user, $path);
        if ($result['allowed']) {
            return true;
        }
        $wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if ($wantsJson) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['error' => $result['reason']]);

            return false;
        }
        if ($result['redirect'] !== null && $method === 'GET') {
            set_flash_message('error', (string) $result['reason']);
            redirect($result['redirect']);
        }
        render('error', ['title' => 'Not available', 'message' => (string) $result['reason']], 403);

        return false;
    }
}
