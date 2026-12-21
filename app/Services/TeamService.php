<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use PDO;
use PDOException;
use RuntimeException;

final class TeamService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function seatLimit(int $userId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT p.team_seats FROM memberships m
             JOIN membership_plans p ON p.plan_key = m.plan_key
             WHERE m.user_id = :user_id LIMIT 1'
        );
        $statement->execute(['user_id' => $userId]);
        $seats = $statement->fetchColumn();
        if ($seats === false) {
            throw new RuntimeException('Membership plan records are incomplete.');
        }

        // Plan seats plus any active Team Member Seat Packs.
        return max(0, (int) $seats) + (new AddonPackService($this->pdo))->activeQuantity($userId, AddonPackService::SEATS);
    }

    public function isPaidHost(int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM memberships m
             JOIN membership_plans p ON p.plan_key = m.plan_key
             WHERE m.user_id = :user_id AND m.status = :status
               AND (m.plan_key = \'admin\' OR (m.plan_key <> :free_plan AND p.price_cents > 0)) LIMIT 1'
        );
        $statement->execute(['user_id' => $userId, 'status' => 'active', 'free_plan' => 'free']);

        return $statement->fetchColumn() !== false;
    }

    public function belongsToTeam(int $userId): bool
    {
        return $this->teamIdForUser($userId) !== null;
    }

    public function activeTeamHostIdForUser(int $userId): ?int
    {
        $statement = $this->pdo->prepare(
            'SELECT t.host_user_id
             FROM team_members tm JOIN teams t ON t.id = tm.team_id
             JOIN memberships m ON m.user_id = t.host_user_id
             JOIN membership_plans p ON p.plan_key = m.plan_key
             WHERE tm.user_id = :user_id AND m.status = :status' . self::activeMemberSql($this->pdo, 'tm') . '
               AND (m.plan_key = \'admin\' OR (m.plan_key <> :free_plan AND p.price_cents > 0)) LIMIT 1'
        );
        $statement->execute(['user_id' => $userId, 'status' => 'active', 'free_plan' => 'free']);
        $hostId = $statement->fetchColumn();

        return $hostId === false ? null : (int) $hostId;
    }

    public function ensurePaidTeam(int $userId): void
    {
        if ($this->isPaidHost($userId) && $this->teamIdForUser($userId) === null) {
            $this->createTeam($userId);
        }
    }

    /** @return array{team: ?array, members: list<array>, invitations: list<array>, phoneInvitations: list<array>, incomingInvitations: list<array>, memberCount: int, seatLimit: int, canHost: bool, teamActive: bool} */
    public function summaryForUser(int $userId): array
    {
        $seatLimit = $this->seatLimit($userId);
        $teamStatement = $this->pdo->prepare(
            'SELECT t.id, t.host_user_id, tm.role_key' . (self::hasRoleColumns($this->pdo) ? ', tm.member_role, tm.status AS member_status' : ", 'member' AS member_role, 'active' AS member_status") . ', h.first_name AS host_first_name,
                    h.last_name AS host_last_name, h.email AS host_email, h.id AS host_id,
                    hm.plan_key AS host_plan_key, hm.status AS host_status, hp.price_cents AS host_price_cents
             FROM team_members tm
             JOIN teams t ON t.id = tm.team_id
             JOIN users h ON h.id = t.host_user_id
             JOIN memberships hm ON hm.user_id = t.host_user_id
             JOIN membership_plans hp ON hp.plan_key = hm.plan_key
             WHERE tm.user_id = :user_id LIMIT 1'
        );
        $teamStatement->execute(['user_id' => $userId]);
        $team = $teamStatement->fetch(PDO::FETCH_ASSOC);
        $members = [];
        $invitations = [];
        $phoneInvitations = [];
        $memberCount = 0;
        if ($team !== false) {
            $seatLimit = $this->seatLimit((int) $team['host_user_id']);
            $memberStatement = $this->pdo->prepare(
                'SELECT u.id, u.first_name, u.last_name, u.email, tm.role_key, tm.joined_at' . (self::hasRoleColumns($this->pdo) ? ', tm.member_role, tm.status' : ", 'member' AS member_role, 'active' AS status") . '
                 FROM team_members tm JOIN users u ON u.id = tm.user_id
                 WHERE tm.team_id = :team_id
                 ORDER BY CASE WHEN tm.role_key = \'host\' THEN 0 ELSE 1 END, u.first_name, u.last_name'
            );
            $memberStatement->execute(['team_id' => $team['id']]);
            $members = $memberStatement->fetchAll(PDO::FETCH_ASSOC);
            $memberCount = max(0, count($members) - 1);
            if ($team['role_key'] === 'host' || ($team['member_role'] === 'manager' && $team['member_status'] === 'active')) {
                $inviteStatement = $this->pdo->prepare(
                    self::hasInvitationLinkColumns($this->pdo)
                        ? 'SELECT i.id, i.email, i.created_at, i.expires_at, i.last_sent_at, i.send_count,
                                  CASE WHEN i.token_hash IS NULL THEN 0 ELSE 1 END AS has_link,
                                  u.first_name AS inviter_first_name, u.last_name AS inviter_last_name
                           FROM team_invitations i LEFT JOIN users u ON u.id = i.invited_by
                           WHERE i.team_id = :team_id ORDER BY i.created_at, i.id'
                        : 'SELECT id, email, created_at, NULL AS expires_at, NULL AS last_sent_at, 0 AS send_count,
                                  0 AS has_link, NULL AS inviter_first_name, NULL AS inviter_last_name
                           FROM team_invitations WHERE team_id = :team_id ORDER BY created_at, id'
                );
                $inviteStatement->execute(['team_id' => $team['id']]);
                $invitations = $inviteStatement->fetchAll(PDO::FETCH_ASSOC);
                $phoneInviteStatement = $this->pdo->prepare(
                    'SELECT id, phone, created_at, expires_at FROM team_phone_invitations
                     WHERE team_id = :team_id AND accepted_at IS NULL AND expires_at > :now
                     ORDER BY created_at, id'
                );
                $phoneInviteStatement->execute(['team_id' => $team['id'], 'now' => gmdate('Y-m-d H:i:s')]);
                $phoneInvitations = $phoneInviteStatement->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        $userStatement = $this->pdo->prepare('SELECT email FROM users WHERE id = :user_id');
        $userStatement->execute(['user_id' => $userId]);
        $email = $userStatement->fetchColumn();
        if (!is_string($email)) {
            throw new RuntimeException('The signed-in account could not be found.');
        }

        $incomingStatement = $this->pdo->prepare(
            'SELECT i.id, i.email, i.created_at, h.first_name AS host_first_name,
                    h.last_name AS host_last_name, h.email AS host_email, h.id AS host_id
             FROM team_invitations i
             JOIN teams t ON t.id = i.team_id
             JOIN users h ON h.id = t.host_user_id
             WHERE LOWER(i.email) = :email AND NOT EXISTS (
                 SELECT 1 FROM team_members tm WHERE tm.user_id = :user_id
             )' . $this->unexpiredInvitationSql('i') . '
             ORDER BY i.created_at, i.id'
        );
        $incomingStatement->execute(['email' => strtolower($email), 'user_id' => $userId]);

        $teamActive = $team !== false
            && (string) $team['host_status'] === 'active'
            && ((string) $team['host_plan_key'] === 'admin'
                || ((string) $team['host_plan_key'] !== 'free' && (int) $team['host_price_cents'] > 0));

        return [
            'team' => $team === false ? null : $team,
            'members' => $members,
            'invitations' => $invitations,
            'phoneInvitations' => $phoneInvitations,
            'incomingInvitations' => $incomingStatement->fetchAll(PDO::FETCH_ASSOC),
            'memberCount' => $memberCount,
            'seatLimit' => $seatLimit,
            'canHost' => $this->isPaidHost($userId),
            'teamActive' => $teamActive,
        ];
    }

    public function createTeam(int $hostUserId): void
    {
        if (!$this->isPaidHost($hostUserId)) {
            throw new \InvalidArgumentException('An active paid plan is required to host a team.');
        }
        $existing = $this->teamIdForUser($hostUserId);
        if ($existing !== null) {
            throw new \InvalidArgumentException('You already belong to a team.');
        }
        $emailStatement = $this->pdo->prepare('SELECT email FROM users WHERE id = :user_id');
        $emailStatement->execute(['user_id' => $hostUserId]);
        $email = $emailStatement->fetchColumn();
        $invitation = $this->pdo->prepare('SELECT 1 FROM team_invitations WHERE LOWER(email) = :email' . $this->unexpiredInvitationSql() . ' LIMIT 1');
        $invitation->execute(['email' => strtolower((string) $email)]);
        if ($invitation->fetchColumn() !== false) {
            throw new \InvalidArgumentException('Accept or decline your pending team invitation before creating a team.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $insertSql = 'INSERT INTO teams (host_user_id, created_at, updated_at)
                          VALUES (:host_user_id, :created_at, :updated_at)';
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $insertSql .= ' RETURNING id';
            }
            $insert = $this->pdo->prepare($insertSql);
            $insert->execute(['host_user_id' => $hostUserId, 'created_at' => $now, 'updated_at' => $now]);
            $teamId = (int) ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                ? $insert->fetchColumn()
                : $this->pdo->lastInsertId());
            $this->pdo->prepare(
                'INSERT INTO team_members (team_id, user_id, role_key, joined_at)
                 VALUES (:team_id, :user_id, :role_key, :joined_at)'
            )->execute([
                'team_id' => $teamId,
                'user_id' => $hostUserId,
                'role_key' => 'host',
                'joined_at' => $now,
            ]);
            $this->pdo->prepare(
                'INSERT INTO user_calendars (owner_user_id, team_id, name, name_confirmed, created_at, updated_at)
                 VALUES (NULL, :team_id, :name, :name_confirmed, :created_at, :updated_at)'
            )->execute([
                'team_id' => $teamId,
                'name' => 'Team Calendar',
                'name_confirmed' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        $calendarStatement = $this->pdo->prepare(
            'SELECT id FROM user_calendars WHERE team_id = :team_id'
        );
        $calendarStatement->execute(['team_id' => $teamId]);
        $calendarId = $calendarStatement->fetchColumn();
        if ($calendarId === false) {
            throw new RuntimeException('The team calendar could not be initialized.');
        }
        (new CalendarService($this->pdo))->syncCalendar((int) $calendarId);
    }

    public function invite(int $hostUserId, string $email): void
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            throw new \InvalidArgumentException('Enter a valid email address for the invite.');
        }

        $teamId = $this->hostTeamId($hostUserId);
        $userEmailStatement = $this->pdo->prepare('SELECT email FROM users WHERE id = :user_id');
        $userEmailStatement->execute(['user_id' => $hostUserId]);
        if (strtolower((string) $userEmailStatement->fetchColumn()) === $email) {
            throw new \InvalidArgumentException('You cannot invite yourself.');
        }

        $invitedUser = $this->pdo->prepare('SELECT id FROM users WHERE LOWER(email) = :email');
        $invitedUser->execute(['email' => $email]);
        $invitedUserId = $invitedUser->fetchColumn();
        if ($invitedUserId !== false) {
            $admin = $this->pdo->prepare("SELECT 1 FROM admin_users WHERE user_id = :user_id AND role_key = 'super_admin'");
            $admin->execute(['user_id' => $invitedUserId]);
            if ($admin->fetchColumn() !== false) {
                throw new \InvalidArgumentException('That email cannot be invited to a workspace team.');
            }
            $membership = $this->pdo->prepare('SELECT 1 FROM team_members WHERE user_id = :user_id');
            $membership->execute(['user_id' => $invitedUserId]);
            if ($membership->fetchColumn() !== false) {
                throw new \InvalidArgumentException('That account already belongs to a team.');
            }
        }

        $this->pdo->beginTransaction();
        try {
            $this->lockTeam($teamId);
            $occupiedSeats = $this->countInvitees($teamId) + $this->countInvitations($teamId);
            if ($occupiedSeats >= $this->seatLimit($hostUserId)) {
                throw new \InvalidArgumentException('Your team has reached its member limit. Change your plan to add more seats.');
            }
            $exists = $this->pdo->prepare('SELECT 1 FROM team_invitations WHERE email = :email');
            $exists->execute(['email' => $email]);
            if ($exists->fetchColumn() !== false) {
                throw new \InvalidArgumentException('An invitation for that email is already pending.');
            }

            $this->pdo->prepare(
                'INSERT INTO team_invitations (team_id, email, invited_by, created_at)
                 VALUES (:team_id, :email, :invited_by, :created_at)'
            )->execute([
                'team_id' => $teamId,
                'email' => $email,
                'invited_by' => $hostUserId,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Emails a pending team invitation through Resend.
     * Returns MailService's status ("sent", "email not set up", "failed: …"). Never throws.
     */
    public function sendInvitationEmail(int $hostUserId, string $email): string
    {
        $email = strtolower(trim($email));
        $host = $this->pdo->prepare('SELECT first_name, last_name, email FROM users WHERE id = :user_id');
        $host->execute(['user_id' => $hostUserId]);
        $hostRow = $host->fetch(PDO::FETCH_ASSOC) ?: [];
        $hostName = trim(preg_replace('/\s+/', ' ', ($hostRow['first_name'] ?? '') . ' ' . ($hostRow['last_name'] ?? '')) ?? '');
        if ($hostName === '') {
            $hostName = (string) ($hostRow['email'] ?? 'Someone');
        }

        $appUrl = rtrim((string) Env::get('APP_URL', ''), '/');
        $text = "Hi,\n\n{$hostName} has invited you to join their team on ONSLO AI.\n\n";
        if ($appUrl !== '') {
            $text .= "To accept, sign in with this email address ({$email}) and open Team:\n{$appUrl}/team\n\n"
                . "New to ONSLO AI? Create your account with this email address first:\n{$appUrl}/register\n\n";
        } else {
            $text .= "To accept, sign in to ONSLO AI with this email address ({$email}) and open Team.\n\n";
        }
        $text .= "If you weren't expecting this, you can ignore this email.\n\n— ONSLO AI";

        return (new MailService($this->pdo))->send($email, $hostName . ' invited you to their ONSLO AI team', $text);
    }

        public function createPhoneInvitation(int $hostUserId, string $phone): string
        {
            $phone = trim($phone);
            if (!preg_match('/\A\+[1-9][0-9]{7,14}\z/', $phone)) {
                throw new \InvalidArgumentException('Enter a phone number in international format, such as +14155550123.');
            }

            $teamId = $this->hostTeamId($hostUserId);
            $token = bin2hex(random_bytes(32));
            $this->pdo->beginTransaction();
            try {
                $this->lockTeam($teamId);
                if ($this->countInvitees($teamId) + $this->countInvitations($teamId) >= $this->seatLimit($hostUserId)) {
                    throw new \InvalidArgumentException('Your team has reached its member limit. Change your plan to add more seats.');
                }
                $now = gmdate('Y-m-d H:i:s');
                $this->pdo->prepare(
                    'DELETE FROM team_phone_invitations
                     WHERE team_id = :team_id AND phone = :phone AND accepted_at IS NULL AND expires_at <= :now'
                )->execute(['team_id' => $teamId, 'phone' => $phone, 'now' => $now]);
                $this->pdo->prepare(
                    'INSERT INTO team_phone_invitations
                     (team_id, invited_by, phone, token_hash, created_at, expires_at)
                     VALUES (:team_id, :invited_by, :phone, :token_hash, :created_at, :expires_at)'
                )->execute([
                    'team_id' => $teamId,
                    'invited_by' => $hostUserId,
                    'phone' => $phone,
                    'token_hash' => hash('sha256', $token),
                    'created_at' => $now,
                    'expires_at' => gmdate('Y-m-d H:i:s', time() + 604800),
                ]);
                $this->pdo->commit();
            } catch (\Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                if ($exception instanceof PDOException && $this->isUniqueConstraintViolation($exception)) {
                    throw new \InvalidArgumentException('A phone invitation for that number is already pending.');
                }
                throw $exception;
            }

            return $token;
        }

        public function cancelPhoneInvitation(int $hostUserId, int $invitationId): bool
        {
            $statement = $this->pdo->prepare(
                'DELETE FROM team_phone_invitations WHERE id = :id AND accepted_at IS NULL
                 AND team_id = (
                     SELECT team_id FROM team_members WHERE user_id = :user_id AND role_key = :role_key
                 )'
            );
            $statement->execute(['id' => $invitationId, 'user_id' => $hostUserId, 'role_key' => 'host']);

            return $statement->rowCount() > 0;
        }

        public function deletePhoneInvitationToken(string $token): void
        {
            $this->pdo->prepare('DELETE FROM team_phone_invitations WHERE token_hash = :token_hash AND accepted_at IS NULL')
                ->execute(['token_hash' => hash('sha256', $token)]);
        }

        public function acceptPhoneInvitation(int $userId, string $token): void
        {
            if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
                throw new \InvalidArgumentException('That phone invitation link is invalid or expired.');
            }
            $now = gmdate('Y-m-d H:i:s');
            $this->pdo->beginTransaction();
            try {
                $invitationStatement = $this->pdo->prepare(
                    'SELECT id, team_id FROM team_phone_invitations
                     WHERE token_hash = :token_hash AND accepted_at IS NULL AND expires_at > :now LIMIT 1'
                );
                $invitationStatement->execute(['token_hash' => hash('sha256', $token), 'now' => $now]);
                $invitation = $invitationStatement->fetch(PDO::FETCH_ASSOC);
                if ($invitation === false) {
                    throw new \InvalidArgumentException('That phone invitation link is invalid or expired.');
                }

                $teamId = (int) $invitation['team_id'];
                $this->lockTeam($teamId);
                $hostStatement = $this->pdo->prepare('SELECT host_user_id FROM teams WHERE id = :team_id');
                $hostStatement->execute(['team_id' => $teamId]);
                $hostUserId = $hostStatement->fetchColumn();
                if ($hostUserId === false || !$this->isPaidHost((int) $hostUserId)) {
                    throw new \InvalidArgumentException('This team is suspended until its host has an active paid plan.');
                }
                if ($this->countInvitees($teamId) >= $this->seatLimit((int) $hostUserId)) {
                    throw new \InvalidArgumentException('This team has no available seats for your plan.');
                }
                if ($this->teamIdForUser($userId) !== null) {
                    throw new \InvalidArgumentException('You already belong to a team.');
                }

                $this->pdo->prepare(
                    'INSERT INTO team_members (team_id, user_id, role_key, joined_at)
                     VALUES (:team_id, :user_id, :role_key, :joined_at)'
                )->execute([
                    'team_id' => $teamId,
                    'user_id' => $userId,
                    'role_key' => 'member',
                    'joined_at' => $now,
                ]);
                $update = $this->pdo->prepare(
                    'UPDATE team_phone_invitations SET accepted_at = :accepted_at, accepted_by = :accepted_by
                     WHERE id = :id AND accepted_at IS NULL'
                );
                $update->execute(['accepted_at' => $now, 'accepted_by' => $userId, 'id' => $invitation['id']]);
                if ($update->rowCount() !== 1) {
                    throw new \InvalidArgumentException('That phone invitation has already been used.');
                }
                $this->pdo->commit();
            } catch (\Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $exception;
            }
        }

    /**
     * Accepts an email invitation from the Team page (the signed-in email must match the invite).
     * The same checks as an invitation link apply: see TeamInvitationService::acceptById().
     */
    public function acceptInvitation(int $userId, int $invitationId): void
    {
        (new TeamInvitationService($this->pdo))->acceptById($userId, $invitationId);
    }

    public function cancelInvitation(int $hostUserId, int $invitationId): bool
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM team_invitations WHERE id = :id AND team_id = (
                SELECT team_id FROM team_members WHERE user_id = :user_id AND role_key = :role_key
             )'
        );
        $statement->execute(['id' => $invitationId, 'user_id' => $hostUserId, 'role_key' => 'host']);

        return $statement->rowCount() > 0;
    }

    public function declineInvitation(int $userId, int $invitationId): bool
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM team_invitations WHERE id = :id AND LOWER(email) = (
                SELECT LOWER(email) FROM users WHERE id = :user_id
             ) AND NOT EXISTS (
                SELECT 1 FROM team_members WHERE user_id = :user_id2
             )'
        );
        $statement->execute(['id' => $invitationId, 'user_id' => $userId, 'user_id2' => $userId]);

        return $statement->rowCount() > 0;
    }

    public function sameTeam(int $firstUserId, int $secondUserId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM team_members first_member
             JOIN team_members second_member ON second_member.team_id = first_member.team_id
             JOIN teams t ON t.id = first_member.team_id
             JOIN memberships m ON m.user_id = t.host_user_id
             JOIN membership_plans p ON p.plan_key = m.plan_key
             WHERE first_member.user_id = :first_user_id AND second_member.user_id = :second_user_id' . self::activeMemberSql($this->pdo, 'first_member') . self::activeMemberSql($this->pdo, 'second_member') . '
               AND m.status = :status AND (m.plan_key = \'admin\' OR (m.plan_key <> :free_plan AND p.price_cents > 0))
             LIMIT 1'
        );
        $statement->execute([
            'first_user_id' => $firstUserId,
            'second_user_id' => $secondUserId,
            'status' => 'active',
            'free_plan' => 'free',
        ]);

        return $statement->fetchColumn() !== false;
    }

    /** @return list<array{id: int, first_name: string, last_name: string, email: string, role_key: string}> */
    public function membersForUser(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.first_name, u.last_name, u.email, tm.role_key
             FROM team_members current_member
             JOIN team_members tm ON tm.team_id = current_member.team_id
             JOIN users u ON u.id = tm.user_id
             JOIN teams t ON t.id = current_member.team_id
             JOIN memberships m ON m.user_id = t.host_user_id
             JOIN membership_plans p ON p.plan_key = m.plan_key
             WHERE current_member.user_id = :user_id AND tm.user_id <> :user_id2
               AND m.status = :status AND (m.plan_key = \'admin\' OR (m.plan_key <> :free_plan AND p.price_cents > 0))
             ORDER BY u.first_name, u.last_name'
        );
        $statement->execute([
            'user_id' => $userId,
            'user_id2' => $userId,
            'status' => 'active',
            'free_plan' => 'free',
        ]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{memberCount: int, seatLimit: int, showTeam: bool} */
    public function navigationSummary(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM team_members
             WHERE team_id = (SELECT team_id FROM team_members WHERE user_id = :user_id LIMIT 1)
               AND role_key <> :role_key'
        );
        $statement->execute(['user_id' => $userId, 'role_key' => 'host']);
        $memberCount = (int) $statement->fetchColumn();
        $teamHost = $this->pdo->prepare(
            'SELECT t.host_user_id FROM team_members tm JOIN teams t ON t.id = tm.team_id
             WHERE tm.user_id = :user_id LIMIT 1'
        );
        $teamHost->execute(['user_id' => $userId]);
        $hostUserId = $teamHost->fetchColumn();

        return [
            'memberCount' => $memberCount,
            'seatLimit' => $this->seatLimit($hostUserId === false ? $userId : (int) $hostUserId),
            'showTeam' => $hostUserId !== false || $this->isPaidHost($userId),
        ];
    }

    /** The user's place on a team, or null. @return array{team_id: int, host_user_id: int, user_id: int, role_key: string, member_role: string, status: string}|null */
    public function membership(int $userId): ?array
    {
        $roles = self::hasRoleColumns($this->pdo) ? 'tm.member_role, tm.status' : "'member' AS member_role, 'active' AS status";
        $statement = $this->pdo->prepare(
            "SELECT tm.team_id, t.host_user_id, tm.user_id, tm.role_key, {$roles}
             FROM team_members tm JOIN teams t ON t.id = tm.team_id WHERE tm.user_id = :user_id LIMIT 1"
        );
        $statement->execute(['user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::castMember($row);
    }

    /** A member of a specific team (null when they are not on that team). @return array<string, mixed>|null */
    public function member(int $teamId, int $userId): ?array
    {
        $membership = $this->membership($userId);

        return $membership !== null && $membership['team_id'] === $teamId ? $membership : null;
    }

    public function setMemberRole(int $actorId, int $teamId, int $memberId, string $role): void
    {
        $this->requireRoleColumns();
        $this->pdo->prepare('UPDATE team_members SET member_role = :role WHERE team_id = :team_id AND user_id = :user_id AND role_key = :member')
            ->execute(['role' => $role, 'team_id' => $teamId, 'user_id' => $memberId, 'member' => 'member']);
        $this->logActivity($teamId, $actorId, 'member.role', $memberId, $role);
    }

    /** Suspended members keep their seat but lose access to every team resource until resumed. */
    public function setSuspended(int $actorId, int $teamId, int $memberId, bool $suspended): void
    {
        $this->requireRoleColumns();
        $this->pdo->prepare(
            'UPDATE team_members SET status = :status, suspended_at = :at WHERE team_id = :team_id AND user_id = :user_id AND role_key = :member'
        )->execute([
            'status' => $suspended ? 'suspended' : 'active',
            'at' => $suspended ? gmdate('Y-m-d H:i:s') : null,
            'team_id' => $teamId,
            'user_id' => $memberId,
            'member' => 'member',
        ]);
        $this->logActivity($teamId, $actorId, $suspended ? 'member.suspended' : 'member.resumed', $memberId);
    }

    /** Removes a member and every permission they had on the team's drives, folders and calendars. */
    public function removeMember(int $actorId, int $teamId, int $memberId): void
    {
        $hostStatement = $this->pdo->prepare('SELECT host_user_id FROM teams WHERE id = :team_id');
        $hostStatement->execute(['team_id' => $teamId]);
        $hostId = (int) $hostStatement->fetchColumn();
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'DELETE FROM storage_drive_access WHERE user_id = :user_id AND drive_id IN (SELECT id FROM storage_drives WHERE owner_user_id = :host_id)'
            )->execute(['user_id' => $memberId, 'host_id' => $hostId]);
            $this->pdo->prepare(
                'DELETE FROM storage_folder_permissions WHERE user_id = :user_id AND drive_id IN (SELECT id FROM storage_drives WHERE owner_user_id = :host_id)'
            )->execute(['user_id' => $memberId, 'host_id' => $hostId]);
            $this->pdo->prepare(
                'DELETE FROM calendar_access WHERE user_id = :user_id AND calendar_id IN (
                     SELECT id FROM user_calendars WHERE team_id = :team_id
                     OR owner_user_id IN (SELECT user_id FROM team_members WHERE team_id = :team_id_owner))'
            )->execute(['user_id' => $memberId, 'team_id' => $teamId, 'team_id_owner' => $teamId]);
            $this->pdo->prepare(
                'DELETE FROM calendar_access WHERE calendar_id IN (SELECT id FROM user_calendars WHERE owner_user_id = :member_id)
                 AND user_id IN (SELECT user_id FROM team_members WHERE team_id = :team_id)'
            )->execute(['member_id' => $memberId, 'team_id' => $teamId]);
            $delete = $this->pdo->prepare('DELETE FROM team_members WHERE team_id = :team_id AND user_id = :user_id AND role_key = :member');
            $delete->execute(['team_id' => $teamId, 'user_id' => $memberId, 'member' => 'member']);
            if ($delete->rowCount() !== 1) {
                throw new \InvalidArgumentException('That person is not a member of this team.');
            }
            $this->logActivity($teamId, $actorId, 'member.removed', $memberId);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function logActivity(int $teamId, ?int $actorId, string $action, ?int $targetId = null, string $detail = ''): void
    {
        try {
            $this->pdo->prepare(
                'INSERT INTO team_activity (team_id, actor_user_id, action, target_user_id, detail, created_at)
                 VALUES (:team_id, :actor, :action, :target, :detail, :now)'
            )->execute([
                'team_id' => $teamId, 'actor' => $actorId, 'action' => $action, 'target' => $targetId,
                'detail' => mb_substr($detail, 0, 250), 'now' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\PDOException) {
        }
    }

    /** @return list<array<string, mixed>> */
    public function activity(int $teamId, int $limit = 30): array
    {
        try {
            $statement = $this->pdo->prepare(
                'SELECT a.action, a.detail, a.created_at, actor.first_name AS actor_first_name, actor.last_name AS actor_last_name,
                        target.first_name AS target_first_name, target.last_name AS target_last_name, target.email AS target_email
                 FROM team_activity a
                 LEFT JOIN users actor ON actor.id = a.actor_user_id
                 LEFT JOIN users target ON target.id = a.target_user_id
                 WHERE a.team_id = :team_id ORDER BY a.id DESC LIMIT ' . max(1, min(200, $limit))
            );
            $statement->execute(['team_id' => $teamId]);

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return [];
        }
    }

    /**
     * Seats for a Host's team. Members hold seats permanently; pending (unexpired) invitations reserve
     * one each, so a Host can never send more invitations than they have seats. Acceptance checks again.
     *
     * @return array{limit: int, occupied: int, reserved: int, available: int}
     */
    public function seatSummary(int $hostUserId): array
    {
        $limit = $this->seatLimit($hostUserId);
        $teamStatement = $this->pdo->prepare('SELECT id FROM teams WHERE host_user_id = :host_user_id');
        $teamStatement->execute(['host_user_id' => $hostUserId]);
        $teamId = $teamStatement->fetchColumn();
        $occupied = $teamId === false ? 0 : $this->countInvitees((int) $teamId);
        $reserved = $teamId === false ? 0 : $this->countInvitations((int) $teamId);

        return [
            'limit' => $limit,
            'occupied' => $occupied,
            'reserved' => $reserved,
            'available' => max(0, $limit - $occupied - $reserved),
        ];
    }

    /** Whether the invitation-link migration (047) has run. */
    public static function hasInvitationLinkColumns(PDO $pdo): bool
    {
        static $known = [];
        $key = spl_object_id($pdo);
        if (!isset($known[$key])) {
            try {
                $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $columns = array_column($pdo->query('PRAGMA table_info(team_invitations)')->fetchAll(PDO::FETCH_ASSOC), 'name');
                } else {
                    $columns = $pdo->query(
                        "SELECT column_name FROM information_schema.columns WHERE table_name = 'team_invitations'"
                        . ($driver === 'mysql' ? ' AND table_schema = DATABASE()' : '')
                    )->fetchAll(PDO::FETCH_COLUMN);
                    $columns = array_map('strtolower', array_map('strval', $columns));
                }
                $known[$key] = in_array('token_hash', $columns, true) && in_array('expires_at', $columns, true);
            } catch (\PDOException) {
                $known[$key] = false;
            }
        }

        return $known[$key];
    }

    /** " AND <alias>.expires_at > now" once the link migration has run (no expiry before it). */
    public function unexpiredInvitationSql(string $alias = ''): string
    {
        if (!self::hasInvitationLinkColumns($this->pdo)) {
            return '';
        }
        $column = ($alias !== '' ? $alias . '.' : '') . 'expires_at';

        return " AND ({$column} IS NULL OR {$column} > " . $this->pdo->quote(gmdate('Y-m-d H:i:s')) . ')';
    }

    /** SQL that keeps suspended members out, or nothing before the team-roles migration runs. */
    public static function activeMemberSql(PDO $pdo, string $alias): string
    {
        return self::hasRoleColumns($pdo) ? " AND {$alias}.status <> 'suspended'" : '';
    }

    public static function hasRoleColumns(PDO $pdo): bool
    {
        static $known = [];
        $key = spl_object_id($pdo);
        if (!isset($known[$key])) {
            // Read the schema catalog instead of trying a query: a failed query would break an open
            // transaction on PostgreSQL.
            try {
                $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $columns = array_column($pdo->query('PRAGMA table_info(team_members)')->fetchAll(PDO::FETCH_ASSOC), 'name');
                } else {
                    $columns = $pdo->query(
                        "SELECT column_name FROM information_schema.columns WHERE table_name = 'team_members'"
                        . ($driver === 'mysql' ? ' AND table_schema = DATABASE()' : '')
                    )->fetchAll(PDO::FETCH_COLUMN);
                    $columns = array_map('strtolower', array_map('strval', $columns));
                }
                $known[$key] = in_array('member_role', $columns, true) && in_array('status', $columns, true);
            } catch (\PDOException) {
                $known[$key] = false;
            }
        }

        return $known[$key];
    }

    private function requireRoleColumns(): void
    {
        if (!self::hasRoleColumns($this->pdo)) {
            throw new \InvalidArgumentException('Ask the site admin to finish the database update (Admin → System Overview → Fix).');
        }
    }

    /** @return array{team_id: int, host_user_id: int, user_id: int, role_key: string, member_role: string, status: string} */
    private static function castMember(array $row): array
    {
        return [
            'team_id' => (int) $row['team_id'],
            'host_user_id' => (int) $row['host_user_id'],
            'user_id' => (int) $row['user_id'],
            'role_key' => (string) $row['role_key'],
            'member_role' => (string) $row['member_role'],
            'status' => (string) $row['status'],
        ];
    }

    public function teamIdForUser(int $userId): ?int
    {
        $statement = $this->pdo->prepare('SELECT team_id FROM team_members WHERE user_id = :user_id LIMIT 1');
        $statement->execute(['user_id' => $userId]);
        $teamId = $statement->fetchColumn();

        return $teamId === false ? null : (int) $teamId;
    }

    public function hostTeamId(int $hostUserId): int
    {
        $own = $this->membership($hostUserId);
        if ($own !== null && $own['role_key'] !== 'host') {
            throw new \InvalidArgumentException('Only the Host Member or a Team Manager can manage invitations.');
        }
        if (!$this->isPaidHost($hostUserId)) {
            throw new \InvalidArgumentException('An active paid plan is required to manage a team.');
        }
        $statement = $this->pdo->prepare(
            'SELECT team_id FROM team_members WHERE user_id = :user_id AND role_key = :role_key LIMIT 1'
        );
        $statement->execute(['user_id' => $hostUserId, 'role_key' => 'host']);
        $teamId = $statement->fetchColumn();
        if ($teamId === false) {
            throw new \InvalidArgumentException('Only a Team Host can invite members. Create your team first.');
        }

        return (int) $teamId;
    }

    public function countInvitees(int $teamId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM team_members WHERE team_id = :team_id AND role_key <> :role_key'
        );
        $statement->execute(['team_id' => $teamId, 'role_key' => 'host']);

        return (int) $statement->fetchColumn();
    }

    public function countInvitations(int $teamId): int
    {
        // Pending email invites reserve a seat until they are accepted, cancelled or expire.
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM team_invitations WHERE team_id = :team_id' . $this->unexpiredInvitationSql());
        $statement->execute(['team_id' => $teamId]);
        $emailCount = (int) $statement->fetchColumn();
        $phoneStatement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM team_phone_invitations
             WHERE team_id = :team_id AND accepted_at IS NULL AND expires_at > :now'
        );
        $phoneStatement->execute(['team_id' => $teamId, 'now' => gmdate('Y-m-d H:i:s')]);

        return $emailCount + (int) $phoneStatement->fetchColumn();
    }

    public function lockTeam(int $teamId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE teams SET updated_at = :updated_at WHERE id = :team_id'
        );
        $statement->execute(['updated_at' => gmdate('Y-m-d H:i:s'), 'team_id' => $teamId]);
    }

    private function isUniqueConstraintViolation(PDOException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains(strtolower($exception->getMessage()), 'unique')
            || str_contains(strtolower($exception->getMessage()), 'duplicate');
    }
}
