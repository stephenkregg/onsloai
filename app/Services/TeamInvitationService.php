<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Email invitation links for Team Members.
 *
 * Each pending invitation (a row in team_invitations) has its own 256-bit random token. Only the token's
 * SHA-256 hash is stored; the raw token exists in the emailed link and nowhere else. A link works for
 * seven days, once, and only for an account signed in with the invited email address. Resending issues a
 * new token, so the previous link stops working. Accepted invitations move to team_invitation_acceptances.
 *
 * Seats follow the existing ONSLO policy: a pending invitation reserves a seat (see TeamService::invite),
 * an expired one does not, and acceptance re-checks the Host's seat limit (plan seats + Seat Packs).
 */
final class TeamInvitationService
{
    public const TTL_SECONDS = 7 * 86400;
    public const TOKEN_PATTERN = '/\A[a-f0-9]{64}\z/';
    public const ACCEPT_PATH = '/team/invitations/accept/';

    /** Per Host: new invitations per hour, and resends per invitation per hour. */
    private const INVITES_PER_HOUR = 30;
    private const RESENDS_PER_HOUR = 3;
    private const RESEND_COOLDOWN_SECONDS = 60;

    private readonly TeamService $teams;

    public function __construct(private readonly PDO $pdo)
    {
        $this->teams = new TeamService($pdo);
    }

    public static function url(string $token): string
    {
        return AccountEmailService::url(self::ACCEPT_PATH . $token);
    }

    public static function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false || $at < 1) {
            return '***';
        }
        $local = substr($email, 0, $at);

        return substr($local, 0, 1) . str_repeat('*', max(2, min(6, strlen($local) - 1))) . substr($email, $at);
    }

    /**
     * Creates an invitation, emails its link, and returns the link so a Host can share it when email is not set up.
     *
     * @return array{id: int, url: string, emailStatus: string}
     */
    public function create(int $actorUserId, int $hostUserId, string $email): array
    {
        $this->requireColumns();
        $email = strtolower(trim($email));
        if (!(new RateLimiter($this->pdo))->attempt('team-invite:host:' . $hostUserId, self::INVITES_PER_HOUR, 3600)) {
            throw new \InvalidArgumentException('You have sent a lot of invitations in the last hour. Please wait a while and try again.');
        }
        $teamId = $this->teams->hostTeamId($hostUserId);

        $existing = $this->pdo->prepare('SELECT id, team_id, expires_at FROM team_invitations WHERE LOWER(email) = :email');
        $existing->execute(['email' => $email]);
        foreach ($existing->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $expired = self::isExpired($row['expires_at']);
            if ((int) $row['team_id'] === $teamId) {
                if (!$expired) {
                    throw new \InvalidArgumentException('An invitation for that email is already pending. Use Resend to email it again.');
                }
                // Same team, expired: send a fresh link rather than a second row.
                return $this->resend($actorUserId, $hostUserId, (int) $row['id']);
            }
            if ($expired) {
                // Another team's expired invite no longer holds this address.
                $this->pdo->prepare('DELETE FROM team_invitations WHERE id = :id')->execute(['id' => $row['id']]);
            } else {
                throw new \InvalidArgumentException('That person already has a pending invitation to another team.');
            }
        }

        $this->teams->invite($hostUserId, $email); // validation, duplicate-member check and seat check
        $idStatement = $this->pdo->prepare('SELECT id FROM team_invitations WHERE team_id = :team_id AND email = :email');
        $idStatement->execute(['team_id' => $teamId, 'email' => $email]);
        $invitationId = (int) $idStatement->fetchColumn();
        $token = $this->issueToken($invitationId);
        $status = $this->sendEmail($invitationId, $token);
        $this->teams->logActivity($teamId, $actorUserId, 'invite.email', null, $email);

        return ['id' => $invitationId, 'url' => self::url($token), 'emailStatus' => $status];
    }

    /**
     * Emails a new link for a pending or expired invitation. The previous link stops working.
     *
     * @return array{id: int, url: string, emailStatus: string}
     */
    public function resend(int $actorUserId, int $hostUserId, int $invitationId): array
    {
        $this->requireColumns();
        $teamId = $this->teams->hostTeamId($hostUserId);
        $limiter = new RateLimiter($this->pdo);
        if (!$limiter->attempt('team-invite:resend:' . $invitationId, self::RESENDS_PER_HOUR, 3600)) {
            throw new \InvalidArgumentException('That invitation was resent several times in the last hour. Please try again later.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->teams->lockTeam($teamId);
            $statement = $this->pdo->prepare('SELECT id, email, expires_at, last_sent_at FROM team_invitations WHERE id = :id AND team_id = :team_id');
            $statement->execute(['id' => $invitationId, 'team_id' => $teamId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                throw new \InvalidArgumentException('That invitation could not be found. It may have been accepted or cancelled.');
            }
            if (is_string($row['last_sent_at']) && strtotime($row['last_sent_at'] . ' UTC') > time() - self::RESEND_COOLDOWN_SECONDS) {
                throw new \InvalidArgumentException('That invitation was just sent. Wait a minute before resending it.');
            }
            // An expired invite gave its seat back, so it needs a free seat again.
            if (self::isExpired($row['expires_at'])) {
                $used = $this->teams->countInvitees($teamId) + $this->teams->countInvitations($teamId);
                if ($used >= $this->teams->seatLimit($hostUserId)) {
                    throw new \InvalidArgumentException('Your team has no free seats for this invitation. Add seats or cancel another invitation first.');
                }
            }
            $token = $this->issueToken($invitationId);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $status = $this->sendEmail($invitationId, $token);
        $this->teams->logActivity($teamId, $actorUserId, 'invite.resent', null, (string) $row['email']);

        return ['id' => $invitationId, 'url' => self::url($token), 'emailStatus' => $status];
    }

    /**
     * What a link points to, for the acceptance page. Never reveals anything for an unknown token.
     *
     * @return array{status: string, id?: int, team_id?: int, email?: string, masked_email?: string, host_name?: string, expires_at?: string}
     *   status is pending, expired, accepted or invalid.
     */
    public function lookup(string $token): array
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1 || !TeamService::hasInvitationLinkColumns($this->pdo)) {
            return ['status' => 'invalid'];
        }
        $hash = hash('sha256', $token);
        $statement = $this->pdo->prepare(
            'SELECT i.id, i.team_id, i.email, i.expires_at, h.first_name, h.last_name, h.email AS host_email
             FROM team_invitations i
             JOIN teams t ON t.id = i.team_id
             JOIN users h ON h.id = t.host_user_id
             WHERE i.token_hash = :hash LIMIT 1'
        );
        $statement->execute(['hash' => $hash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            $accepted = $this->pdo->prepare('SELECT 1 FROM team_invitation_acceptances WHERE token_hash = :hash LIMIT 1');
            $accepted->execute(['hash' => $hash]);

            return ['status' => $accepted->fetchColumn() !== false ? 'accepted' : 'invalid'];
        }

        return [
            'status' => self::isExpired($row['expires_at']) ? 'expired' : 'pending',
            'id' => (int) $row['id'],
            'team_id' => (int) $row['team_id'],
            'email' => (string) $row['email'],
            'masked_email' => self::maskEmail((string) $row['email']),
            'host_name' => self::displayName($row['first_name'], $row['last_name'], (string) $row['host_email']),
            'expires_at' => (string) $row['expires_at'],
        ];
    }

    /** Accepts through the emailed link. Following the link proves the invitee controls the inbox. */
    public function acceptByToken(int $userId, string $token): void
    {
        $this->requireColumns();
        $found = $this->lookup($token);
        match ($found['status']) {
            'pending' => null,
            'expired' => throw new \InvalidArgumentException('This invitation has expired. Ask the Host Member to send you a new one.'),
            'accepted' => throw new \InvalidArgumentException('This invitation has already been accepted. Each invitation link works once.'),
            default => throw new \InvalidArgumentException('This invitation link is invalid. It may have been cancelled or replaced by a newer email.'),
        };
        $this->accept($userId, 'token_hash = :key', hash('sha256', $token), true);
    }

    /** Accepts from the Team page, where the signed-in account's email must match the invite. */
    public function acceptById(int $userId, int $invitationId): void
    {
        $this->accept($userId, 'id = :key', $invitationId, false);
    }

    private function accept(int $userId, string $where, int|string $key, bool $viaLink): void
    {
        $userStatement = $this->pdo->prepare(
            "SELECT u.email, CASE WHEN a.role_key = 'super_admin' THEN 1 ELSE 0 END AS is_admin
             FROM users u LEFT JOIN admin_users a ON a.user_id = u.id WHERE u.id = :id"
        );
        $userStatement->execute(['id' => $userId]);
        $account = $userStatement->fetch(PDO::FETCH_ASSOC);
        if ($account === false) {
            throw new RuntimeException('The signed-in account could not be found.');
        }
        $accountEmail = strtolower((string) $account['email']);
        $hasLinks = TeamService::hasInvitationLinkColumns($this->pdo);
        $now = gmdate('Y-m-d H:i:s');

        $this->pdo->beginTransaction();
        try {
            $columns = $hasLinks ? 'id, team_id, email, invited_by, created_at, token_hash, expires_at'
                : 'id, team_id, email, invited_by, created_at, NULL AS token_hash, NULL AS expires_at';
            $statement = $this->pdo->prepare("SELECT {$columns} FROM team_invitations WHERE {$where} LIMIT 1");
            $statement->execute(['key' => $key]);
            $invitation = $statement->fetch(PDO::FETCH_ASSOC);
            if ($invitation === false || (!$viaLink && strtolower((string) $invitation['email']) !== $accountEmail)) {
                throw new \InvalidArgumentException('That invitation is no longer available for your account.');
            }
            if (self::isExpired($invitation['expires_at'])) {
                throw new \InvalidArgumentException('This invitation has expired. Ask the Host Member to send you a new one.');
            }
            if (strtolower((string) $invitation['email']) !== $accountEmail) {
                throw new \InvalidArgumentException('This invitation was sent to ' . self::maskEmail((string) $invitation['email'])
                    . '. Sign out, then sign in or create an account with that email address to accept it.');
            }
            if ((int) $account['is_admin'] === 1) {
                throw new \InvalidArgumentException('The Super Admin account cannot join a workspace team.');
            }

            $teamId = (int) $invitation['team_id'];
            $currentTeam = $this->teams->teamIdForUser($userId);
            if ($currentTeam === $teamId) {
                throw new \InvalidArgumentException('You are already a member of this team.');
            }
            if ($currentTeam !== null) {
                throw new \InvalidArgumentException('You already belong to another team. You can belong to one team at a time.');
            }

            $this->teams->lockTeam($teamId);
            $hostStatement = $this->pdo->prepare('SELECT host_user_id FROM teams WHERE id = :team_id');
            $hostStatement->execute(['team_id' => $teamId]);
            $hostUserId = $hostStatement->fetchColumn();
            if ($hostUserId === false || !$this->teams->isPaidHost((int) $hostUserId)) {
                throw new \InvalidArgumentException('This team is unavailable until its Host Member has an active paid plan.');
            }
            if ($this->teams->countInvitees($teamId) >= $this->teams->seatLimit((int) $hostUserId)) {
                throw new \InvalidArgumentException('This team has no available seats right now. Ask the Host Member to add seats, then try again.');
            }

            // Team Member role, active. member_role and status take their column defaults (member / active).
            $this->pdo->prepare(
                'INSERT INTO team_members (team_id, user_id, role_key, joined_at) VALUES (:team_id, :user_id, :role_key, :joined_at)'
            )->execute(['team_id' => $teamId, 'user_id' => $userId, 'role_key' => 'member', 'joined_at' => $now]);

            if ($hasLinks) {
                $this->pdo->prepare(
                    'INSERT INTO team_invitation_acceptances (team_id, email, invited_by, accepted_by, token_hash, invited_at, accepted_at)
                     VALUES (:team_id, :email, :invited_by, :accepted_by, :token_hash, :invited_at, :accepted_at)'
                )->execute([
                    'team_id' => $teamId,
                    'email' => (string) $invitation['email'],
                    'invited_by' => $invitation['invited_by'],
                    'accepted_by' => $userId,
                    'token_hash' => $invitation['token_hash'],
                    'invited_at' => (string) $invitation['created_at'],
                    'accepted_at' => $now,
                ]);
            }
            $delete = $this->pdo->prepare('DELETE FROM team_invitations WHERE id = :id');
            $delete->execute(['id' => $invitation['id']]);
            if ($delete->rowCount() !== 1) {
                throw new \InvalidArgumentException('This invitation has already been used.');
            }
            if ($viaLink) {
                try {
                    $this->pdo->prepare('UPDATE users SET email_verified_at = COALESCE(email_verified_at, :now) WHERE id = :id')
                        ->execute(['now' => $now, 'id' => $userId]);
                } catch (PDOException) {
                }
            }
            $this->pdo->commit();
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // team_members.user_id is unique: a second, simultaneous acceptance lands here.
            if ((string) $exception->getCode() === '23505' || (string) $exception->getCode() === '23000'
                || str_contains(strtolower($exception->getMessage()), 'unique')) {
                throw new \InvalidArgumentException('You already belong to a team.');
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        if ($viaLink) {
            // Team-page acceptances are logged by TeamController::accept(), as before.
            $this->teams->logActivity($teamId, $userId, 'member.joined', $userId);
        }
        try {
            $name = $this->userName($userId);
            (new AccountProfileService($this->pdo, dirname(__DIR__, 2)))->notify(
                (int) $hostUserId,
                'notify_team_email',
                $name . ' joined your team',
                $name . ' (' . $accountEmail . ') accepted your invitation and is now a Team Member. Choose which drives they can use in Storage → Manage access.'
            );
        } catch (\Throwable) {
            // A notification problem never undoes a completed acceptance.
        }
    }

    /** Stores a new token hash with a fresh 7-day window and returns the raw token. */
    private function issueToken(int $invitationId): string
    {
        $token = bin2hex(random_bytes(32));
        $now = time();
        $this->pdo->prepare(
            'UPDATE team_invitations SET token_hash = :hash, expires_at = :expires, last_sent_at = :sent, send_count = send_count + 1 WHERE id = :id'
        )->execute([
            'hash' => hash('sha256', $token),
            'expires' => gmdate('Y-m-d H:i:s', $now + self::TTL_SECONDS),
            'sent' => gmdate('Y-m-d H:i:s', $now),
            'id' => $invitationId,
        ]);

        return $token;
    }

    /** Returns MailService's status ("sent", "email not set up", "failed: …"). Never throws. */
    private function sendEmail(int $invitationId, string $token): string
    {
        try {
            $statement = $this->pdo->prepare(
                'SELECT i.email, i.expires_at, h.first_name, h.last_name, h.email AS host_email
                 FROM team_invitations i JOIN teams t ON t.id = i.team_id JOIN users h ON h.id = t.host_user_id
                 WHERE i.id = :id'
            );
            $statement->execute(['id' => $invitationId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                return 'failed: the invitation could not be found';
            }
            if (!AccountEmailService::canSendLinks()) {
                return 'email not set up (APP_URL is missing)';
            }
            $email = self::renderEmail(
                self::displayName($row['first_name'], $row['last_name'], (string) $row['host_email']),
                (string) $row['email'],
                self::url($token),
                gmdate('F j, Y', (int) strtotime((string) $row['expires_at'] . ' UTC'))
            );

            return (new MailService($this->pdo))->send((string) $row['email'], $email['subject'], $email['text'], $email['html']);
        } catch (\Throwable $exception) {
            error_log('Team invitation email failed: ' . $exception->getMessage());

            return 'failed: the email could not be prepared';
        }
    }

    /** @return array{subject: string, text: string, html: string} */
    public static function renderEmail(string $hostName, string $inviteeEmail, string $acceptUrl, string $expiresOn): array
    {
        $subject = $hostName . ' invited you to join their team on ONSLO AI';
        $text = "Hi,\n\n{$hostName} has invited you to join their team on ONSLO AI as a Team Member.\n\n"
            . "Accept the invitation:\n{$acceptUrl}\n\n"
            . "Use this email address ({$inviteeEmail}) to sign in, or to create your free ONSLO AI account if you don't have one yet.\n"
            . "This link works once and expires on {$expiresOn}.\n\n"
            . "If you weren't expecting this invitation, you can ignore this email.\n\n— ONSLO AI";
        $logoUrl = AccountEmailService::url('/assets/brand/app-icon-180.png');
        ob_start();
        require dirname(__DIR__, 2) . '/resources/views/emails/team-invitation.php';
        $html = (string) ob_get_clean();

        return ['subject' => $subject, 'text' => $text, 'html' => $html];
    }

    private function requireColumns(): void
    {
        if (!TeamService::hasInvitationLinkColumns($this->pdo)) {
            throw new \InvalidArgumentException('Invitation links need a database update. Ask the site admin to run it (Admin → System Overview → Fix).');
        }
    }

    private static function isExpired(mixed $expiresAt): bool
    {
        return is_string($expiresAt) && $expiresAt !== '' && strtotime($expiresAt . ' UTC') <= time();
    }

    private static function displayName(mixed $first, mixed $last, string $fallback): string
    {
        $name = trim(preg_replace('/\s+/', ' ', (string) $first . ' ' . (string) $last) ?? '');

        return $name !== '' ? $name : $fallback;
    }

    private function userName(int $userId): string
    {
        $statement = $this->pdo->prepare('SELECT first_name, last_name, email FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC) ?: [];

        return self::displayName($row['first_name'] ?? '', $row['last_name'] ?? '', (string) ($row['email'] ?? 'A new member'));
    }
}
