<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RemoteViewService;
use App\Support\Csrf;
use InvalidArgumentException;

/** Member answers to Remote View requests, and ending a Remote View session. */
final class RemoteViewController
{
    /** Allow / Deny on the member's pop-up. */
    public function respond(): void
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }
        if (!$this->validCsrf()) {
            return;
        }
        $allow = ($_POST['answer'] ?? '') === 'allow';
        try {
            (new RemoteViewService(app_db()))->respond((int) $user['id'], (int) ($_POST['id'] ?? 0), $allow);
            set_flash_message('success', $allow ? 'Thanks. Support can now view your account (read-only) for the next hour.' : 'OK. Support will not view your account.');
        } catch (InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        $back = (string) ($_POST['return'] ?? '/assistant');
        redirect(str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : '/assistant');
    }

    /** Leaves Remote View and switches back to the admin's own account. */
    public function stop(): void
    {
        if (!$this->validCsrf()) {
            return;
        }
        self::end('Stopped viewing');
        redirect('/admin?section=remote');
    }

    /** Ends a Remote View session (if any) and restores the admin. */
    public static function end(string $why): void
    {
        $session = $_SESSION['remote_view'] ?? null;
        if (!is_array($session) || !isset($session['admin_id'])) {
            return;
        }
        $minutes = max(0, (int) round((time() - (int) ($session['started'] ?? time())) / 60));
        try {
            app_db()->prepare(
                'INSERT INTO admin_audit_log (admin_user_id, action, target_user_id, detail, created_at) VALUES (:admin, :action, :target, :detail, :now)'
            )->execute([
                'admin' => (int) $session['admin_id'],
                'action' => 'remote.stop',
                'target' => (string) ($session['target_public_id'] ?? ''),
                'detail' => $why . ' after ' . $minutes . ' min',
                'now' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\PDOException) {
        }
        unset($_SESSION['remote_view']);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $session['admin_id'];
    }

    private function validCsrf(): bool
    {
        if (Csrf::isValid(isset($_POST['_token']) ? (string) $_POST['_token'] : null)) {
            return true;
        }
        render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);

        return false;
    }
}
