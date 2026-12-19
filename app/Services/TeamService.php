<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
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

        return max(0, (int) $seats);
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
             WHERE tm.user_id = :user_id AND m.status = :status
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
            'SELECT t.id, t.host_user_id, tm.role_key, h.first_name AS host_first_name,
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
                'SELECT u.id, u.first_name, u.last_name, u.email, tm.role_key, tm.joined_at
                 FROM team_members tm JOIN users u ON u.id = tm.user_id
                 WHERE tm.team_id = :team_id
                 ORDER BY CASE WHEN tm.role_key = \'host\' THEN 0 ELSE 1 END, u.first_name, u.last_name'
            );
            $memberStatement->execute(['team_id' => $team['id']]);
            $members = $memberStatement->fetchAll(PDO::FETCH_ASSOC);
            $memberCount = max(0, count($members) - 1);
            if ($team['role_key'] === 'host') {
                $inviteStatement = $this->pdo->prepare(
                    'SELECT id, email, created_at, emailed_at, email_status FROM team_invitations
                     WHERE team_id = :team_id ORDER BY created_at, id'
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
             )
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
        $invitation = $this->pdo->prepare('SELECT 1 FROM team_invitations WHERE LOWER(email) = :email LIMIT 1');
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

    /** Creates the invitation and returns its id (the caller emails it with TeamInviteMailer). */
    public function invite(int $hostUserId, string $email): int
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

            $isPostgres = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
            $insert = $this->pdo->prepare(
                'INSERT INTO team_invitations (team_id, email, invited_by, created_at)
                 VALUES (:team_id, :email, :invited_by, :created_at)' . ($isPostgres ? ' RETURNING id' : '')
            );
            $insert->execute([
                'team_id' => $teamId,
                'email' => $email,
                'invited_by' => $hostUserId,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $invitationId = (int) ($isPostgres ? $insert->fetchColumn() : $this->pdo->lastInsertId());
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        if ($invitedUserId !== false) {
            $this->notifySafely((int) $invitedUserId, 'You\'re invited to join ' . $this->displayName($hostUserId) . '\'s team', 'Open Team to accept or decline.', '/team', $hostUserId);
        }

        return $invitationId;
    }

    /** The host's own pending invitation (for Resend email). Throws if it isn't theirs. */
    public function hostInvitation(int $hostUserId, int $invitationId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT i.id, i.email FROM team_invitations i JOIN teams t ON t.id = i.team_id
             WHERE i.id = :id AND t.host_user_id = :host_user_id'
        );
        $statement->execute(['id' => $invitationId, 'host_user_id' => $hostUserId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \InvalidArgumentException('That invitation is no longer pending.');
        }

        return $row;
    }

    /** True when this email has a pending team invitation (sends new sign-ups straight to Team). */
    public function hasPendingInvitation(string $email): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM team_invitations WHERE LOWER(email) = :email');
        $statement->execute(['email' => strtolower(trim($email))]);

        return $statement->fetchColumn() !== false;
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

    public function acceptInvitation(int $userId, int $invitationId): void
    {
        $emailStatement = $this->pdo->prepare('SELECT email FROM users WHERE id = :user_id');
        $emailStatement->execute(['user_id' => $userId]);
        $email = $emailStatement->fetchColumn();
        if (!is_string($email)) {
            throw new RuntimeException('The signed-in account could not be found.');
        }

        $this->pdo->beginTransaction();
        try {
            $invitationStatement = $this->pdo->prepare(
                'SELECT id, team_id FROM team_invitations
                 WHERE id = :id AND LOWER(email) = :email LIMIT 1'
            );
            $invitationStatement->execute(['id' => $invitationId, 'email' => strtolower($email)]);
            $invitation = $invitationStatement->fetch(PDO::FETCH_ASSOC);
            if ($invitation === false) {
                throw new \InvalidArgumentException('That invitation is no longer available for your account.');
            }

            $alreadyMember = $this->pdo->prepare('SELECT 1 FROM team_members WHERE user_id = :user_id');
            $alreadyMember->execute(['user_id' => $userId]);
            if ($alreadyMember->fetchColumn() !== false) {
                throw new \InvalidArgumentException('You already belong to a team.');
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

            $this->pdo->prepare(
                'INSERT INTO team_members (team_id, user_id, role_key, joined_at)
                 VALUES (:team_id, :user_id, :role_key, :joined_at)'
            )->execute([
                'team_id' => $teamId,
                'user_id' => $userId,
                'role_key' => 'member',
                'joined_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->pdo->prepare('DELETE FROM team_invitations WHERE id = :id')->execute(['id' => $invitationId]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        $this->notifySafely((int) $hostUserId, $this->displayName($userId) . ' joined your team', 'They accepted your invitation.', '/team', $userId);
    }

    /** Team notifications never block the team change itself. */
    private function notifySafely(int $userId, string $title, string $body, string $link, ?int $senderId): void
    {
        try {
            (new UserNotificationService($this->pdo))->notify($userId, 'team', $title, $body, $link, $senderId);
        } catch (\Throwable) {
            // Before the platform database update, or notifications unavailable: the team change still stands.
        }
    }

    private function displayName(int $userId): string
    {
        $statement = $this->pdo->prepare('SELECT first_name, last_name FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? trim($row['first_name'] . ' ' . $row['last_name']) : 'A member';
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
             WHERE first_member.user_id = :first_user_id AND second_member.user_id = :second_user_id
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

    private function teamIdForUser(int $userId): ?int
    {
        $statement = $this->pdo->prepare('SELECT team_id FROM team_members WHERE user_id = :user_id LIMIT 1');
        $statement->execute(['user_id' => $userId]);
        $teamId = $statement->fetchColumn();

        return $teamId === false ? null : (int) $teamId;
    }

    private function hostTeamId(int $hostUserId): int
    {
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

    private function countInvitees(int $teamId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM team_members WHERE team_id = :team_id AND role_key <> :role_key'
        );
        $statement->execute(['team_id' => $teamId, 'role_key' => 'host']);

        return (int) $statement->fetchColumn();
    }

    private function countInvitations(int $teamId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM team_invitations WHERE team_id = :team_id');
        $statement->execute(['team_id' => $teamId]);
        $emailCount = (int) $statement->fetchColumn();
        $phoneStatement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM team_phone_invitations
             WHERE team_id = :team_id AND accepted_at IS NULL AND expires_at > :now'
        );
        $phoneStatement->execute(['team_id' => $teamId, 'now' => gmdate('Y-m-d H:i:s')]);

        return $emailCount + (int) $phoneStatement->fetchColumn();
    }

    private function lockTeam(int $teamId): void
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
