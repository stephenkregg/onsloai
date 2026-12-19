<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\PreferenceService;
use App\Services\SearchService;
use App\Services\UserNotificationService;
use App\Support\Csrf;
use App\View\Ui;

/**
 * Shared platform endpoints used by the shell on every page: global search (page + Ctrl+K data),
 * notifications (bell, page, read state, preferences) and shell preferences.
 */
final class PlatformController
{
    /** GET /search: full results page with per-source pagination (?type=files&page=2). */
    public function search(): void
    {
        $user = $this->requireUser();
        $query = $this->string($_GET['q'] ?? '');
        $type = $this->string($_GET['type'] ?? '');
        $search = $this->searchService();
        $type = array_key_exists($type, $search->types()) ? $type : null;
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $results = $search->search($user, $query, $type, $page, $type === null ? 5 : 20);

        render('search/index', [
            'title' => 'Search',
            'user' => $user,
            'query' => $results['query'],
            'type' => $type,
            'types' => $search->types(),
            'groups' => $results['groups'],
            'page' => $page,
        ]);
    }

    /** GET /search/api: JSON for the Ctrl+K search box. */
    public function searchApi(): void
    {
        $user = $this->requireUser(true);
        $type = $this->string($_GET['type'] ?? '');
        $search = $this->searchService();
        $results = $search->search(
            $user,
            $this->string($_GET['q'] ?? ''),
            array_key_exists($type, $search->types()) ? $type : null,
            max(1, (int) ($_GET['page'] ?? 1)),
            5
        );
        $this->json($results + ['min_length' => SearchService::MIN_LENGTH]);
    }

    /** GET /notifications: the full list, filterable by category, with preferences. */
    public function notifications(): void
    {
        $user = $this->requireUser();
        $service = new UserNotificationService(app_db());
        $category = $this->string($_GET['category'] ?? '');
        $category = isset(UserNotificationService::CATEGORIES[$category]) ? $category : null;
        $page = max(1, (int) ($_GET['page'] ?? 1));

        render('notifications/index', [
            'title' => 'Notifications',
            'user' => $user,
            'category' => $category,
            'page' => $page,
            'list' => $service->page((int) $user['id'], $page, 20, $category),
            'unread' => $service->unreadCount((int) $user['id']),
            'preferences' => $service->preferences((int) $user['id']),
        ]);
    }

    /** GET /notifications/api: unread count and the newest notifications for the bell. */
    public function notificationsApi(): void
    {
        $user = $this->requireUser(true);
        $service = new UserNotificationService(app_db());
        $list = $service->page((int) $user['id'], 1, 8);
        foreach ($list['items'] as &$item) {
            $item['ago'] = Ui::ago($item['created_at']);
        }
        unset($item);
        $this->json(['unread' => $service->unreadCount((int) $user['id'])] + $list);
    }

    /** POST /notifications/read (one, id) — also used by the pop-up notices. */
    public function markRead(): void
    {
        $user = $this->requireUser(true);
        if (!$this->validToken()) {
            return;
        }
        $service = new UserNotificationService(app_db());
        $service->markRead((int) $user['id'], (int) ($_POST['id'] ?? 0));
        if ($this->wantsJson()) {
            $this->json(['unread' => $service->unreadCount((int) $user['id'])]);
            return;
        }
        redirect($this->safeReturn($_POST['return'] ?? '/notifications'));
    }

    /** POST /notifications/read-all (optional category). */
    public function markAllRead(): void
    {
        $user = $this->requireUser(true);
        if (!$this->validToken()) {
            return;
        }
        $service = new UserNotificationService(app_db());
        $category = $this->string($_POST['category'] ?? '');
        $count = $service->markAllRead((int) $user['id'], isset(UserNotificationService::CATEGORIES[$category]) ? $category : null);
        if ($this->wantsJson()) {
            $this->json(['unread' => $service->unreadCount((int) $user['id']), 'marked' => $count]);
            return;
        }
        set_flash_message('success', $count === 0 ? 'No unread notifications.' : 'Marked ' . $count . ' notification' . ($count === 1 ? '' : 's') . ' as read.');
        redirect($this->safeReturn($_POST['return'] ?? '/notifications'));
    }

    /** POST /notifications/preferences: which categories the member receives. */
    public function savePreferences(): void
    {
        $user = $this->requireUser();
        if (!$this->validToken()) {
            return;
        }
        $choices = [];
        foreach (array_keys(UserNotificationService::CATEGORIES) as $category) {
            $choices[$category] = isset($_POST['categories'][$category]);
        }
        (new UserNotificationService(app_db()))->savePreferences((int) $user['id'], is_array($_POST['categories'] ?? null) ? $choices : array_map(static fn (): bool => false, $choices));
        set_flash_message('success', 'Notification preferences saved.');
        redirect('/notifications#preferences');
    }

    /** POST /preferences/shell: remembers the sidebar state across devices. */
    public function saveShellPreferences(): void
    {
        $user = $this->requireUser(true);
        if (!$this->validToken()) {
            return;
        }
        $collapsed = filter_var($_POST['sidebar_collapsed'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($collapsed === null) {
            http_response_code(422);
            $this->json(['error' => 'sidebar_collapsed must be true or false.']);
            return;
        }
        (new PreferenceService(app_db()))->set((int) $user['id'], ['shell.sidebar_collapsed' => $collapsed]);
        http_response_code(204);
    }

    private function searchService(): SearchService
    {
        return new SearchService(app_db(), dirname(__DIR__, 3));
    }

    private function requireUser(bool $api = false): array
    {
        $user = current_user();
        if ($user !== null) {
            return $user;
        }
        if ($api || $this->wantsJson()) {
            http_response_code(401);
            $this->json(['error' => 'Sign in again.']);
            exit;
        }
        redirect('/login');
    }

    private function validToken(): bool
    {
        $token = $_POST['_token'] ?? null;
        if (Csrf::isValid(is_string($token) ? $token : null)) {
            return true;
        }
        http_response_code(419);
        if ($this->wantsJson()) {
            $this->json(['error' => 'Request expired. Refresh the page and try again.']);
        } else {
            render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);
        }

        return false;
    }

    private function wantsJson(): bool
    {
        return str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    }

    private function json(array $data): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_THROW_ON_ERROR);
    }

    private function string(mixed $value): string
    {
        return is_string($value) ? trim(mb_substr($value, 0, 200)) : '';
    }

    private function safeReturn(mixed $return): string
    {
        return is_string($return) && str_starts_with($return, '/') && !str_starts_with($return, '//') && !str_contains($return, '\\') ? $return : '/notifications';
    }
}
