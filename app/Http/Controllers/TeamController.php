<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Gate;
use App\Services\RateLimiter;
use App\Services\TeamInvitationService;
use App\Services\TeamService;
use App\Support\Csrf;

final class TeamController
{
    public function index(): void
    {
        $this->renderTeamPage('/team', 'Team');
    }

    /** Settings → Team Members: the same team management, inside Settings. */
    public function settings(): void
    {
        $this->renderTeamPage('/settings/team', 'Team Members');
    }

    private function renderTeamPage(string $basePath, string $title): void
    {
        $user = $this->requireWorkspaceUser();
        $teams = new TeamService(app_db());
        $teams->ensurePaidTeam((int) $user['id']);
        $summary = $teams->summaryForUser((int) $user['id']);
        // A link is shown to the Host once, right after it is created, only when the email could not be sent.
        $inviteLink = $_SESSION['_team_invite_link'] ?? null;
        unset($_SESSION['_team_invite_link']);
        render('team/index', [
            'title' => $title,
            'user' => $user,
            'teamBasePath' => $basePath,
            'inSettings' => $basePath === '/settings/team',
            'seatSummary' => $summary['team'] !== null ? $teams->seatSummary((int) $summary['team']['host_user_id']) : null,
            'inviteLink' => is_array($inviteLink) ? $inviteLink : null,
            'invitationLinksReady' => TeamService::hasInvitationLinkColumns(app_db()),
            'teamSummary' => $summary,
            'canManageTeam' => $summary['team'] !== null && Gate::allows($user, 'team.manage', (int) $summary['team']['id']),
            'isTeamHost' => $summary['team'] !== null && Gate::allows($user, 'team.host', (int) $summary['team']['id']),
            'teamActivity' => $summary['team'] !== null && Gate::allows($user, 'team.activity.view', (int) $summary['team']['id'])
                ? $teams->activity((int) $summary['team']['id']) : [],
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
        redirect($this->returnPath());
    }

    public function invite(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        try {
            $email = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
            $result = (new TeamInvitationService(app_db()))->create((int) $user['id'], $this->actingHostId($user), $email);
            $this->reportInvitation($result, strtolower(trim($email)), false);
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($this->returnPath());
    }

    /** Emails a fresh link for a pending or expired invitation; the old link stops working. */
    public function resendInvitation(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $invitationId = filter_var($_POST['invitation_id'] ?? null, FILTER_VALIDATE_INT);
        try {
            if ($invitationId === false || $invitationId === null || $invitationId < 1) {
                throw new \InvalidArgumentException('That invitation could not be found.');
            }
            $result = (new TeamInvitationService(app_db()))->resend((int) $user['id'], $this->actingHostId($user), (int) $invitationId);
            $this->reportInvitation($result, (string) ($_POST['email'] ?? ''), true);
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($this->returnPath());
    }

    /**
     * GET /team/invitations/accept/{token}: open to everyone. Shows the invitation, and stores the token in the
     * session so it survives sign-in or registration. Nothing is accepted without a signed-in POST.
     */
    public function showInvitationLink(string $token): void
    {
        $pdo = app_db();
        if (!(new RateLimiter($pdo))->attempt(RateLimiter::key('team-invite:view:ip', (string) ($_SERVER['REMOTE_ADDR'] ?? '')), 60, 900)) {
            render('team/invitation', ['title' => 'Team invitation', 'invitation' => ['status' => 'limited'], 'token' => '', 'flashMessage' => null, 'accountExists' => false], 429);

            return;
        }
        $invitation = (new TeamInvitationService($pdo))->lookup($token);
        if ($invitation['status'] === 'pending') {
            $_SESSION['pending_team_invite'] = $token;
        } elseif (($_SESSION['pending_team_invite'] ?? null) === $token) {
            unset($_SESSION['pending_team_invite']);
        }
        $user = current_user();
        $accountExists = false;
        if ($user === null && $invitation['status'] === 'pending') {
            $exists = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(email) = :email');
            $exists->execute(['email' => strtolower((string) $invitation['email'])]);
            $accountExists = $exists->fetchColumn() !== false;
        }
        $status = match ($invitation['status']) {
            'pending' => 200,
            'expired', 'accepted' => 410,
            default => 404,
        };
        render('team/invitation', [
            'title' => 'Team invitation',
            'user' => $user,
            'invitation' => $invitation,
            'token' => $invitation['status'] === 'pending' ? $token : '',
            'accountExists' => $accountExists,
            'emailMatches' => $user !== null && isset($invitation['email'])
                && strtolower((string) $user['email']) === strtolower((string) $invitation['email']),
            'flashMessage' => take_flash_message(),
        ], $status);
    }

    /** POST /team/invitations/accept: the signed-in invitee accepts the link they opened. */
    public function acceptInvitationLink(): void
    {
        $user = current_user();
        $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : (string) ($_SESSION['pending_team_invite'] ?? '');
        if (preg_match(TeamInvitationService::TOKEN_PATTERN, $token) !== 1) {
            set_flash_message('error', 'This invitation link is invalid.');
            redirect($user === null ? '/login' : '/team');
        }
        if ($user === null) {
            $_SESSION['pending_team_invite'] = $token;
            set_flash_message('error', 'Sign in to accept your invitation.');
            redirect('/login');
        }
        if (!$this->validateCsrf()) {
            return;
        }
        if (!(new RateLimiter(app_db()))->attempt('team-invite:accept:user:' . (int) $user['id'], 10, 900)) {
            set_flash_message('error', 'Too many attempts. Please wait a few minutes and try again.');
            redirect(TeamInvitationService::ACCEPT_PATH . $token);
        }
        try {
            (new TeamInvitationService(app_db()))->acceptByToken((int) $user['id'], $token);
            unset($_SESSION['pending_team_invite']);
            set_flash_message('success', 'Welcome to the team! Your Team Member access is active.');
            redirect($this->returnPath());
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect(TeamInvitationService::ACCEPT_PATH . $token);
        }
    }

    /** @param array{id: int, url: string, emailStatus: string} $result */
    private function reportInvitation(array $result, string $email, bool $resent): void
    {
        if ($result['emailStatus'] === 'sent') {
            set_flash_message('success', ($resent ? 'Invitation resent' : 'Invitation sent') . ' to ' . $email
                . '. The link works once and expires in 7 days.' . ($resent ? ' The previous link no longer works.' : ''));

            return;
        }
        $_SESSION['_team_invite_link'] = ['url' => $result['url'], 'email' => $email];
        set_flash_message('error', 'The invitation was ' . ($resent ? 'renewed' : 'created') . ', but the email was not sent ('
            . $result['emailStatus'] . '). Copy the invitation link below and send it yourself. It is shown only once.');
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
                $this->actingHostId($user),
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
        redirect($this->returnPath());
    }

    public function phoneInvitation(): void
    {
        $tokenInput = $_GET['token'] ?? ($_SESSION['pending_team_phone_invite'] ?? '');
        $token = is_string($tokenInput) ? $tokenInput : '';
        if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            set_flash_message('error', 'That phone invitation link is invalid or expired.');
            redirect($this->returnPath());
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
            redirect($this->returnPath());
        }

        try {
            (new TeamService(app_db()))->acceptPhoneInvitation((int) $user['id'], $token);
            $this->log($user, 'member.joined', (int) $user['id']);
            unset($_SESSION['pending_team_phone_invite']);
            set_flash_message('success', 'You joined the team.');
            redirect($this->returnPath());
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
            && (new TeamService(app_db()))->cancelPhoneInvitation($this->actingHostId($user), (int) $id);
        set_flash_message($cancelled ? 'success' : 'error', $cancelled ? 'Phone invitation cancelled.' : 'That phone invitation could not be cancelled.');
        redirect($this->returnPath());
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
            redirect($this->returnPath());
        }

        try {
            (new TeamService(app_db()))->acceptInvitation((int) $user['id'], (int) $invitationId);
            $this->log($user, 'member.joined', (int) $user['id']);
            set_flash_message('success', 'You joined the team.');
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($this->returnPath());
    }

    /** Change a member's team role: Manager, Member or Viewer. */
    public function updateMemberRole(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $role = is_string($_POST['member_role'] ?? null) ? $_POST['member_role'] : '';
        $this->withMember($user, function (array $member, TeamService $teams) use ($user, $role): string {
            Gate::authorize($user, 'team.member.role', $member, $role);
            $teams->setMemberRole((int) $user['id'], $member['team_id'], $member['user_id'], $role);
            $this->tellMember($member['user_id'], 'Your team role changed', 'Your role on your ONSLO AI team is now ' . \App\Auth\Policies\TeamPolicy::ROLES[$role] . '.');

            return 'Role changed to ' . \App\Auth\Policies\TeamPolicy::ROLES[$role] . '.';
        });
    }

    /** Suspend or resume a member. Suspended members keep their seat but can't open anything shared. */
    public function setMemberStatus(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $suspend = ($_POST['status'] ?? '') === 'suspended';
        $this->withMember($user, function (array $member, TeamService $teams) use ($user, $suspend): string {
            Gate::authorize($user, 'team.member.manage', $member);
            $teams->setSuspended((int) $user['id'], $member['team_id'], $member['user_id'], $suspend);
            $this->tellMember($member['user_id'], $suspend ? 'Your team access is paused' : 'Your team access is back',
                $suspend ? 'Your Host paused your access to their team\'s drives, calendars and messages.' : 'Your Host resumed your access to their team.');

            return $suspend ? 'Access suspended. They can\'t open your drives, calendars or messages until you resume them.' : 'Access resumed.';
        });
    }

    public function removeMember(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $this->withMember($user, function (array $member, TeamService $teams) use ($user): string {
            Gate::authorize($user, 'team.member.manage', $member);
            $teams->removeMember((int) $user['id'], $member['team_id'], $member['user_id']);
            $this->tellMember($member['user_id'], 'You were removed from a team', 'You are no longer on your ONSLO AI team, and its shared drives and calendars are no longer available to you. Your own account and files are unchanged.');

            return 'Member removed, along with their access to your drives and calendars.';
        });
    }

    /**
     * Looks the member up inside the signed-in user's own team, so an id from another team never matches,
     * runs the action and shows its message. Every refusal gives the same answer.
     */
    private function withMember(array $user, callable $action): void
    {
        $teams = new TeamService(app_db());
        $memberId = filter_var($_POST['member_id'] ?? null, FILTER_VALIDATE_INT);
        $own = $teams->membership((int) $user['id']);
        $member = $own !== null && $memberId !== false && $memberId !== null ? $teams->member($own['team_id'], (int) $memberId) : null;
        try {
            if ($member === null) {
                throw new \App\Auth\AuthorizationException();
            }
            set_flash_message('success', $action($member, $teams));
        } catch (\App\Auth\AuthorizationException | \InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($this->returnPath());
    }

    private function tellMember(int $memberId, string $subject, string $body): void
    {
        (new \App\Services\AccountProfileService(app_db(), dirname(__DIR__, 3)))->notify($memberId, 'notify_team_email', $subject, $body);
    }

    /** Hosts act for themselves; Team Managers act on behalf of their Host. */
    private function actingHostId(array $user): int
    {
        $membership = (new TeamService(app_db()))->membership((int) $user['id']);
        if ($membership !== null && $membership['role_key'] !== 'host' && Gate::allows($user, 'team.manage', $membership['team_id'])) {
            return $membership['host_user_id'];
        }

        return (int) $user['id'];
    }

    private function log(array $user, string $action, ?int $targetId = null, string $detail = ''): void
    {
        $teams = new TeamService(app_db());
        $membership = $teams->membership((int) $user['id']);
        if ($membership !== null) {
            $teams->logActivity($membership['team_id'], (int) $user['id'], $action, $targetId, $detail);
        }
    }

    public function cancelInvitation(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $invitationId = filter_var($_POST['invitation_id'] ?? null, FILTER_VALIDATE_INT);
        $cancelled = $invitationId !== false && $invitationId !== null && $invitationId > 0
            && (new TeamService(app_db()))->cancelInvitation($this->actingHostId($user), (int) $invitationId);
        if ($cancelled) {
            $this->log($user, 'invite.cancelled', null, is_string($_POST['email'] ?? null) ? mb_substr(strtolower(trim($_POST['email'])), 0, 255) : '');
        }
        set_flash_message($cancelled ? 'success' : 'error', $cancelled ? 'Invitation cancelled. Its link no longer works.' : 'That invitation could not be cancelled. It may already have been accepted.');
        redirect($this->returnPath());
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
        redirect($this->returnPath());
    }

    /** Management forms post back to the page they came from: Team, or Settings → Team Members. */
    private function returnPath(): string
    {
        return ($_POST['return_to'] ?? '') === '/settings/team' ? '/settings/team' : '/team';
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
