<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\NavigationService;
use App\Support\Csrf;
use PDO;
use PDOException;

/** The Apps menu (turn apps on or off, open their settings) and workspace search. */
final class AppsController
{
    public function toggle(): void
    {
        $user = $this->requireUser();
        $this->requireToken();
        $key = $_POST['key'] ?? '';
        $navigation = new NavigationService(app_db());
        if (!is_string($key) || !$navigation->toggleActive((int) $user['id'], $key)) {
            set_flash_message('error', 'That app could not be changed.');
        } else {
            $app = $navigation->findApp((int) $user['id'], $key);
            set_flash_message('success', $app['label'] . ($app['active'] ? ' is on.' : ' is off. Turn it back on from Apps.'));
        }

        redirect($this->safeReturn($_POST['return'] ?? null));
    }

    public function saveMenuLink(): void
    {
        $user = $this->requireUser();
        $this->requireToken();
        $id = $_POST['link_id'] ?? null;
        $fields = [];
        foreach (['label', 'url', 'icon', 'color'] as $field) {
            $fields[$field] = is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
        }
        $error = (new NavigationService(app_db()))->saveMenuLink(
            (int) $user['id'],
            is_string($id) && $id !== '' ? $id : null,
            $fields['label'],
            $fields['url'],
            $fields['icon'],
            $fields['color']
        );
        set_flash_message($error === null ? 'success' : 'error', $error ?? (is_string($id) && $id !== '' ? 'Menu link updated.' : 'Link added to your menu.'));
        redirect($this->safeReturn($_POST['return'] ?? null));
    }

    public function moveMenuLink(): void
    {
        $user = $this->requireUser();
        $this->requireToken();
        $id = $_POST['link_id'] ?? '';
        if (is_string($id)) {
            (new NavigationService(app_db()))->moveMenuLink((int) $user['id'], $id, ($_POST['direction'] ?? '') === 'up' ? -1 : 1);
        }
        redirect($this->safeReturn($_POST['return'] ?? null));
    }

    public function deleteMenuLink(): void
    {
        $user = $this->requireUser();
        $this->requireToken();
        $id = $_POST['link_id'] ?? '';
        $deleted = is_string($id) && (new NavigationService(app_db()))->deleteMenuLink((int) $user['id'], $id);
        set_flash_message($deleted ? 'success' : 'error', $deleted ? 'Menu link removed.' : 'That link could not be removed.');
        redirect($this->safeReturn($_POST['return'] ?? null));
    }

    public function settings(): void
    {
        $user = $this->requireUser();
        $key = $_GET['app'] ?? '';
        $app = is_string($key) ? (new NavigationService(app_db()))->findApp((int) $user['id'], $key) : null;
        if ($app === null) {
            set_flash_message('error', 'That app could not be found.');
            redirect('/dashboard');
        }

        render('apps/settings', [
            'title' => $app['label'] . ' settings',
            'user' => $user,
            'app' => $app,
            'flashMessage' => take_flash_message(),
            'pinCount' => count((new NavigationService(app_db()))->pinnedKeys((int) $user['id'])),
        ]);
    }

    private function safeReturn(mixed $return): string
    {
        return is_string($return) && str_starts_with($return, '/') && !str_starts_with($return, '//')
            && !preg_match('/[\r\n\\\\]/', $return) ? $return : '/dashboard';
    }

    private function requireUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        return $user;
    }

    private function requireToken(): void
    {
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            http_response_code(419);
            render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);
            exit;
        }
    }
}
