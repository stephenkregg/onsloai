<?php

declare(strict_types=1);

namespace App\Http\Controllers;

/** /design-system: a living reference of every ONSLO component in the current theme. Super Admins only. */
final class DesignSystemController
{
    public function index(): void
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }
        if (!$user['is_admin']) {
            render('error', ['title' => 'Not available', 'message' => 'The design system reference is for ONSLO administrators.'], 403);
            return;
        }

        render('design-system/index', ['title' => 'Design system', 'user' => $user]);
    }
}
