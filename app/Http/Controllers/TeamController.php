<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\TeamService;
use App\Support\Csrf;

final class TeamController
{
    public function index(): void
    {
        $user = $this->requireWorkspaceUser();
        $teams = new TeamService(app_db());
        $teams->ensurePaidTeam((int) $user['id']);
        render('team/index', [
            'title' => 'Team',
            'user' => $user,
            'teamSummary' => $teams->summaryForUser((int) $user['id']),
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function create(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        try {
            (new TeamService(app_db()))->createTeam((int) $user['id']);
            set_flash_message('success', 'Your team is ready. You can now invite members.');
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/team');
    }

    public function invite(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        try {
            $emailStatus = (new TeamService(app_db()))->invite(
                (int) $user['id'],
                is_string($_POST['email'] ?? null) ? $_POST['email'] : ''
            );
            set_flash_message('success', match (true) {
                $emailStatus === 'sent' => 'Invitation sent by email. They can accept it from Team after signing in with that address.',
                $emailStatus === 'email not set up' => 'Invitation created, but no email went out because email sending isn\'t set up yet (Super Admin → Settings → API Keys → Resend). They can still accept it from Team after signing in with that address.',
                default => 'Invitation created, but the email could not be sent (' . $emailStatus . '). They can still accept it from Team after signing in with that address.',
            });
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/team');
    }

    public function invitePhone(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $teams = new TeamService(app_db());
        $token = null;
        try {
            $token = $teams->createPhoneInvitation(
                (int) $user['id'],
                is_string($_POST['phone'] ?? null) ? $_POST['phone'] : ''
            );
            (new \App\Services\TwilioSmsService(new \App\Services\IntegrationConfigService(
                app_db(),
                new \App\Services\ApiSecretCipher()
            )))->sendTeamInvitation((string) $_POST['phone'], $token);
            set_flash_message('success', 'Team invitation sent by text message.');
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            if ($token !== null) {
                $teams->deletePhoneInvitationToken($token);
            }
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/team');
    }

    public function phoneInvitation(): void
    {
        $tokenInput = $_GET['token'] ?? ($_SESSION['pending_team_phone_invite'] ?? '');
        $token = is_string($tokenInput) ? $tokenInput : '';
        if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            set_flash_message('error', 'That phone invitation link is invalid or expired.');
            redirect('/team');
        }
        $_SESSION['pending_team_phone_invite'] = $token;
        if (current_user() === null) {
            redirect('/register');
        }

        $user = $this->requireWorkspaceUser();
        render('team/phone-invitation', [
            'title' => 'Join team',
            'user' => $user,
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function acceptPhoneInvitation(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $token = $_SESSION['pending_team_phone_invite'] ?? '';
        if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            unset($_SESSION['pending_team_phone_invite']);
            set_flash_message('error', 'That phone invitation link is invalid or expired.');
            redirect('/team');
        }

        try {
            (new TeamService(app_db()))->acceptPhoneInvitation((int) $user['id'], $token);
            unset($_SESSION['pending_team_phone_invite']);
            set_flash_message('success', 'You joined the team.');
            redirect('/team');
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/team/phone-invite');
        }
    }

    public function cancelPhoneInvitation(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $id = filter_var($_POST['invitation_id'] ?? null, FILTER_VALIDATE_INT);
        $cancelled = $id !== false && $id !== null && $id > 0
            && (new TeamService(app_db()))->cancelPhoneInvitation((int) $user['id'], (int) $id);
        set_flash_message($cancelled ? 'success' : 'error', $cancelled ? 'Phone invitation cancelled.' : 'That phone invitation could not be cancelled.');
        redirect('/team');
    }

    public function accept(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $invitationId = filter_var($_POST['invitation_id'] ?? null, FILTER_VALIDATE_INT);
        if ($invitationId === false || $invitationId === null || $invitationId < 1) {
            set_flash_message('error', 'That invitation could not be found.');
            redirect('/team');
        }

        try {
            (new TeamService(app_db()))->acceptInvitation((int) $user['id'], (int) $invitationId);
            set_flash_message('success', 'You joined the team.');
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/team');
    }

    public function cancelInvitation(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $invitationId = filter_var($_POST['invitation_id'] ?? null, FILTER_VALIDATE_INT);
        $cancelled = $invitationId !== false && $invitationId !== null && $invitationId > 0
            && (new TeamService(app_db()))->cancelInvitation((int) $user['id'], (int) $invitationId);
        set_flash_message($cancelled ? 'success' : 'error', $cancelled ? 'Invitation cancelled.' : 'That invitation could not be cancelled.');
        redirect('/team');
    }

    public function declineInvitation(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $invitationId = filter_var($_POST['invitation_id'] ?? null, FILTER_VALIDATE_INT);
        $declined = $invitationId !== false && $invitationId !== null && $invitationId > 0
            && (new TeamService(app_db()))->declineInvitation((int) $user['id'], (int) $invitationId);
        set_flash_message($declined ? 'success' : 'error', $declined ? 'Invitation declined.' : 'That invitation could not be declined.');
        redirect('/team');
    }

    private function validateCsrf(): bool
    {
        $token = $_POST['_token'] ?? null;
        if (Csrf::isValid(is_string($token) ? $token : null)) {
            return true;
        }

        http_response_code(419);
        echo 'Request expired. Refresh the page and try again.';

        return false;
    }

    private function requireWorkspaceUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        return $user;
    }
}
