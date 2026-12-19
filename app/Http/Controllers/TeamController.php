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
            $email = strtolower(trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : ''));
            $invitationId = (new TeamService(app_db()))->invite((int) $user['id'], $email);
            [$type, $message] = \App\Services\TeamInviteMailer::hostMessage($email, (new \App\Services\TeamInviteMailer(app_db()))->send($invitationId));
            set_flash_message($type, $message);
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect('/team');
    }

    /** Pending invites → Resend email. */
    public function resendInvitation(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        try {
            $invitation = (new TeamService(app_db()))->hostInvitation((int) $user['id'], (int) ($_POST['invitation_id'] ?? 0));
            $mailer = new \App\Services\TeamInviteMailer(app_db());
            $wait = $mailer->waitSeconds((int) $invitation['id']);
            if ($wait > 0) {
                set_flash_message('error', 'That invitation was just emailed. You can send it again in ' . max(1, (int) ceil($wait / 60)) . ' min.');
            } else {
                $result = $mailer->send((int) $invitation['id']);
                if ($result === 'sent') {
                    set_flash_message('success', 'Invitation emailed to ' . $invitation['email'] . '.');
                } elseif ($result === 'email not set up') {
                    set_flash_message('warning', 'Couldn\'t email it: email isn\'t set up on ONSLO yet. ' . $invitation['email'] . ' can still accept it from Team after signing up with that email.');
                } else {
                    set_flash_message('warning', 'The email to ' . $invitation['email'] . ' did not go through (' . $result . '). Try again in a few minutes.');
                }
            }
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
