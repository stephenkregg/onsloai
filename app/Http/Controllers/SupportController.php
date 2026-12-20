<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\SupportTicketService;
use App\Support\Csrf;
use InvalidArgumentException;

/** Members' side of support tickets: Help → Contact support / My tickets. */
final class SupportController
{
    public function index(): void
    {
        $user = $this->requireUser();
        $tickets = $this->service();
        try {
            $ticket = isset($_GET['id']) ? $tickets->memberTicket((int) $user['id'], (int) $_GET['id']) : null;
            $list = $tickets->forMember((int) $user['id']);
            $ready = true;
        } catch (\PDOException) {
            $ticket = null;
            $list = [];
            $ready = false;
        }
        render('help/tickets', [
            'title' => 'Support',
            'user' => $user,
            'ready' => $ready,
            'tickets' => $list,
            'ticket' => $ticket,
            'categories' => SupportTicketService::CATEGORIES,
            'statuses' => SupportTicketService::STATUSES,
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function create(): void
    {
        $user = $this->requireUser();
        if (!$this->validCsrf()) {
            return;
        }
        if (!(new \App\Services\MembershipPlanService(app_db()))->allows((int) $user['id'], 'support')) {
            set_flash_message('error', 'Your plan does not include customer support. Upgrade on the Billing page to contact support.');
            redirect('/help/tickets');
        }
        try {
            $id = $this->service()->create(
                (int) $user['id'],
                (string) ($_POST['subject'] ?? ''),
                (string) ($_POST['category'] ?? 'general'),
                (string) ($_POST['body'] ?? '')
            );
            set_flash_message('success', 'Thanks! Your ticket was sent. We\'ll reply here and you\'ll get a notice when we do.');
            redirect('/help/tickets?id=' . $id);
        } catch (InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/help/tickets#new');
    }

    public function reply(): void
    {
        $user = $this->requireUser();
        if (!$this->validCsrf()) {
            return;
        }
        $id = (int) ($_POST['id'] ?? 0);
        try {
            $this->service()->memberReply((int) $user['id'], $id, (string) ($_POST['body'] ?? ''));
            set_flash_message('success', 'Reply sent.');
        } catch (InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/help/tickets?id=' . $id);
    }

    private function service(): SupportTicketService
    {
        return new SupportTicketService(app_db());
    }

    private function requireUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        return $user;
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
