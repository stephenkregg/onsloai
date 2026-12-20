<?php

declare(strict_types=1);

namespace App\Http\Controllers;

final class HomeController
{
    public function index(): void
    {
        if (current_user() !== null) {
            redirect('/assistant');
        }

        render('home', ['title' => 'AI workspace for modern teams', 'isHome' => true]);
    }

    public function terms(): void
    {
        $this->legal('terms');
    }

    public function privacy(): void
    {
        $this->legal('privacy');
    }

    private function legal(string $page): void
    {
        $legal = (new \App\Services\LegalPageService(app_db()))->get($page);
        if ($legal['published_at'] === null) {
            render('error', ['title' => $legal['title'], 'message' => 'The ' . $legal['title'] . ' is being written and will be published here soon.'], 404);

            return;
        }
        render('legal', ['title' => $legal['title'], 'legal' => $legal, 'blocks' => \App\Services\LegalPageService::blocks($legal['text'])]);
    }
}
