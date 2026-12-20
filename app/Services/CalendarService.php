<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class CalendarService
{
    private readonly StorageProvisioner $storage;

    public function __construct(private readonly PDO $pdo, ?StorageProvisioner $storage = null)
    {
        $this->storage = $storage ?? new StorageProvisioner(dirname(__DIR__, 2), $pdo);
    }

    /** @return list<array{id: int, owner_user_id: ?int, team_id: ?int, name: string, name_confirmed: bool, is_team: bool, can_edit: bool, can_manage: bool}> */
    public function calendarsForUser(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, owner_user_id, team_id, name, name_confirmed
             FROM user_calendars WHERE owner_user_id = :user_id ORDER BY id'
        );
        $statement->execute(['user_id' => $userId]);
        $calendars = array_map(static fn (array $calendar): array => [
            'id' => (int) $calendar['id'],
            'owner_user_id' => (int) $calendar['owner_user_id'],
            'team_id' => null,
            'name' => (string) $calendar['name'],
            'name_confirmed' => (bool) $calendar['name_confirmed'],
            'is_team' => false,
            'can_edit' => true,
            'can_manage' => true,
        ], $statement->fetchAll(PDO::FETCH_ASSOC));

        $sharedCalendars = $this->pdo->prepare(
            'SELECT c.id, c.owner_user_id, c.name, c.name_confirmed
             FROM calendar_access a
             JOIN user_calendars c ON c.id = a.calendar_id
             JOIN team_members tm ON tm.user_id = a.user_id
             JOIN team_members owner_member ON owner_member.team_id = tm.team_id
                                           AND owner_member.user_id = c.owner_user_id
             JOIN teams t ON t.id = tm.team_id
             JOIN memberships m ON m.user_id = t.host_user_id
             JOIN membership_plans p ON p.plan_key = m.plan_key
             WHERE a.user_id = :user_id AND c.owner_user_id <> :owner_user_id' . TeamService::activeMemberSql($this->pdo, 'tm') . '
               AND m.status = :status AND (m.plan_key = \'admin\' OR (m.plan_key <> :free_plan AND p.price_cents > 0))
             ORDER BY c.id'
        );
        $sharedCalendars->execute([
            'user_id' => $userId,
            'owner_user_id' => $userId,
            'status' => 'active',
            'free_plan' => 'free',
        ]);
        foreach ($sharedCalendars->fetchAll(PDO::FETCH_ASSOC) as $calendar) {
            $calendars[] = [
                'id' => (int) $calendar['id'],
                'owner_user_id' => (int) $calendar['owner_user_id'],
                'team_id' => null,
                'name' => (string) $calendar['name'],
                'name_confirmed' => (bool) $calendar['name_confirmed'],
                'is_team' => false,
                'can_edit' => false,
                'can_manage' => false,
            ];
        }

        $hostId = (new TeamService($this->pdo))->activeTeamHostIdForUser($userId);
        if ($hostId === null) {
            return $calendars;
        }

        $teamCalendar = $this->pdo->prepare(
            'SELECT c.id, c.team_id, c.name, c.name_confirmed
             FROM user_calendars c
             JOIN team_members tm ON tm.team_id = c.team_id
             WHERE tm.user_id = :user_id' . TeamService::activeMemberSql($this->pdo, 'tm')
        );
        $teamCalendar->execute(['user_id' => $userId]);
        $shared = $teamCalendar->fetch(PDO::FETCH_ASSOC);
        if ($shared === false) {
            throw new RuntimeException('The team calendar is missing. Run the latest database migrations.');
        }
        $calendars[] = [
            'id' => (int) $shared['id'],
            'owner_user_id' => null,
            'team_id' => (int) $shared['team_id'],
            'name' => (string) $shared['name'],
            'name_confirmed' => (bool) $shared['name_confirmed'],
            'is_team' => true,
            'can_edit' => $hostId === $userId,
            'can_manage' => false,
        ];

        return $calendars;
    }

    public function pendingCalendarName(int $userId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, name FROM user_calendars
             WHERE owner_user_id = :user_id AND name_confirmed = :name_confirmed
             ORDER BY id LIMIT 1'
        );
        $statement->execute(['user_id' => $userId, 'name_confirmed' => 0]);
        $calendar = $statement->fetch(PDO::FETCH_ASSOC);

        return $calendar === false ? null : $calendar;
    }

    public function personalCalendarLimit(int $userId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT p.price_cents, m.status, m.plan_key
             FROM memberships m JOIN membership_plans p ON p.plan_key = m.plan_key
             WHERE m.user_id = :user_id'
        );
        $statement->execute(['user_id' => $userId]);
        $membership = $statement->fetch(PDO::FETCH_ASSOC);
        if ($membership === false) {
            throw new RuntimeException('The account membership plan is missing.');
        }

        return $membership['status'] === 'active'
            && ((int) $membership['price_cents'] > 0 || $membership['plan_key'] === 'admin') ? 5 : 1;
    }

    public function createPersonalCalendar(int $userId, string $name): int
    {
        $name = self::validateName($name);
        $this->pdo->beginTransaction();
        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                $this->pdo->prepare('SELECT user_id FROM memberships WHERE user_id = :user_id FOR UPDATE')
                    ->execute(['user_id' => $userId]);
            }
            $limit = $this->personalCalendarLimit($userId);
            $count = $this->pdo->prepare(
                'SELECT COUNT(*) FROM user_calendars WHERE owner_user_id = :user_id'
            );
            $count->execute(['user_id' => $userId]);
            if ((int) $count->fetchColumn() >= $limit) {
                throw new InvalidArgumentException('Your plan has reached its personal calendar limit.');
            }
            $this->ensureUniqueName($userId, $name);
            $now = gmdate('Y-m-d H:i:s');
            $insertSql = 'INSERT INTO user_calendars (owner_user_id, team_id, name, name_confirmed, created_at, updated_at)
                          VALUES (:user_id, NULL, :name, :name_confirmed, :created_at, :updated_at)';
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $insertSql .= ' RETURNING id';
            }
            $insert = $this->pdo->prepare($insertSql);
            $insert->execute([
                'user_id' => $userId,
                'name' => $name,
                'name_confirmed' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $id = (int) ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                ? $insert->fetchColumn()
                : $this->pdo->lastInsertId());
            $this->pdo->commit();

            return $id;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function namePendingCalendar(int $userId, int $calendarId, string $name): void
    {
        $name = self::validateName($name);
        $pending = $this->pdo->prepare(
            'SELECT 1 FROM user_calendars
             WHERE id = :id AND owner_user_id = :user_id AND name_confirmed = :name_confirmed'
        );
        $pending->execute(['id' => $calendarId, 'user_id' => $userId, 'name_confirmed' => 0]);
        if ($pending->fetchColumn() === false) {
            throw new InvalidArgumentException('That calendar is not waiting for a name.');
        }
        $this->ensureUniqueName($userId, $name, $calendarId);
        $update = $this->pdo->prepare(
            'UPDATE user_calendars SET name = :name, name_confirmed = :name_confirmed, updated_at = :updated_at
             WHERE id = :id AND owner_user_id = :user_id'
        );
        $update->execute([
            'name' => $name,
            'name_confirmed' => 1,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'id' => $calendarId,
            'user_id' => $userId,
        ]);
    }

    /** @return array{id: int, owner_user_id: ?int, team_id: ?int, name: string, name_confirmed: bool, is_team: bool, can_edit: bool, can_manage: bool}|null */
    public function calendarForUser(int $userId, int $calendarId): ?array
    {
        foreach ($this->calendarsForUser($userId) as $calendar) {
            if ($calendar['id'] === $calendarId) {
                return $calendar;
            }
        }

        return null;
    }

    /** @return list<int> */
    public function sharedUserIds(int $userId, int $calendarId): array
    {
        $this->requireOwnedCalendar($userId, $calendarId);
        $statement = $this->pdo->prepare(
            'SELECT user_id FROM calendar_access WHERE calendar_id = :calendar_id ORDER BY user_id'
        );
        $statement->execute(['calendar_id' => $calendarId]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<int> $memberIds */
    public function updateTeamAccess(int $userId, int $calendarId, array $memberIds): void
    {
        $this->requireOwnedCalendar($userId, $calendarId);
        $teamMembers = (new TeamService($this->pdo))->membersForUser($userId);
        $validIds = array_map(static fn (array $member): int => (int) $member['id'], $teamMembers);
        foreach ($memberIds as $memberId) {
            if (!in_array($memberId, $validIds, true)) {
                throw new InvalidArgumentException('Choose only current team members.');
            }
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM calendar_access WHERE calendar_id = :calendar_id')
                ->execute(['calendar_id' => $calendarId]);
            $insert = $this->pdo->prepare(
                'INSERT INTO calendar_access (calendar_id, user_id, created_at)
                 VALUES (:calendar_id, :user_id, :created_at)'
            );
            foreach (array_unique($memberIds) as $memberId) {
                $insert->execute([
                    'calendar_id' => $calendarId,
                    'user_id' => $memberId,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function renamePersonalCalendar(int $userId, int $calendarId, string $name): void
    {
        $name = self::validateName($name);
        $this->requireOwnedCalendar($userId, $calendarId);
        $this->ensureUniqueName($userId, $name, $calendarId);
        $statement = $this->pdo->prepare(
            'UPDATE user_calendars SET name = :name, updated_at = :updated_at
             WHERE id = :id AND owner_user_id = :user_id AND team_id IS NULL'
        );
        $statement->execute([
            'name' => $name,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'id' => $calendarId,
            'user_id' => $userId,
        ]);
    }

    public function duplicateCalendar(int $userId, int $calendarId): int
    {
        $source = $this->calendarForUser($userId, $calendarId);
        if ($source === null || !$source['can_edit'] || !$source['name_confirmed']) {
            throw new InvalidArgumentException('That calendar cannot be duplicated.');
        }

        $this->pdo->beginTransaction();
        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                $this->pdo->prepare('SELECT user_id FROM memberships WHERE user_id = :user_id FOR UPDATE')
                    ->execute(['user_id' => $userId]);
            }
            $limit = $this->personalCalendarLimit($userId);
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM user_calendars WHERE owner_user_id = :user_id');
            $count->execute(['user_id' => $userId]);
            if ((int) $count->fetchColumn() >= $limit) {
                throw new InvalidArgumentException('Your plan has reached its personal calendar limit.');
            }

            $suffix = 1;
            do {
                $copyLabel = $suffix === 1 ? ' copy' : ' copy ' . $suffix;
                $name = mb_substr($source['name'], 0, 80 - mb_strlen($copyLabel)) . $copyLabel;
                $suffix++;
            } while ($this->nameExists($userId, $name));

            $now = gmdate('Y-m-d H:i:s');
            $insertSql = 'INSERT INTO user_calendars
                (owner_user_id, team_id, name, name_confirmed, created_at, updated_at)
                VALUES (:user_id, NULL, :name, :confirmed, :created_at, :updated_at)';
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $insertSql .= ' RETURNING id';
            }
            $insert = $this->pdo->prepare($insertSql);
            $insert->execute([
                'user_id' => $userId,
                'name' => $name,
                'confirmed' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $newCalendarId = (int) ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                ? $insert->fetchColumn()
                : $this->pdo->lastInsertId());
            $copyEvents = $this->pdo->prepare(
                'INSERT INTO calendar_events
                 (user_id, calendar_id, title, description, starts_at, ends_at, created_at, updated_at)
                 SELECT :user_id, :new_calendar_id, title, description, starts_at, ends_at, :created_at, :updated_at
                 FROM calendar_events WHERE calendar_id = :source_calendar_id'
            );
            $copyEvents->execute([
                'user_id' => $userId,
                'new_calendar_id' => $newCalendarId,
                'created_at' => $now,
                'updated_at' => $now,
                'source_calendar_id' => $calendarId,
            ]);
            $this->pdo->commit();

            return $newCalendarId;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function deletePersonalCalendar(int $userId, int $calendarId): void
    {
        $this->requireOwnedCalendar($userId, $calendarId);
        $this->syncCalendar($calendarId);
        $statement = $this->pdo->prepare(
            'SELECT d.storage_key
             FROM storage_drives d
             WHERE d.owner_user_id = :user_id AND d.drive_number = :drive_number'
        );
        $statement->execute(['user_id' => $userId, 'drive_number' => 1]);
        $storageKey = $statement->fetchColumn();
        if (!is_string($storageKey) || $storageKey === '') {
            throw new RuntimeException('The calendar storage drive is not configured.');
        }

        $this->pdo->beginTransaction();
        try {
            $delete = $this->pdo->prepare(
                'DELETE FROM user_calendars WHERE id = :id AND owner_user_id = :user_id AND team_id IS NULL'
            );
            $delete->execute(['id' => $calendarId, 'user_id' => $userId]);
            if ($delete->rowCount() !== 1) {
                throw new InvalidArgumentException('That calendar cannot be deleted.');
            }
            $this->storage->deleteFileForUser($storageKey, 'System', 'calendar-' . $calendarId . '.json');
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function pasteEvents(int $userId, int $sourceCalendarId, int $targetCalendarId, bool $cut): int
    {
        if ($sourceCalendarId === $targetCalendarId) {
            throw new InvalidArgumentException('Choose a different calendar to paste into.');
        }
        $source = $this->calendarForUser($userId, $sourceCalendarId);
        $target = $this->calendarForUser($userId, $targetCalendarId);
        if ($source === null || !$source['can_edit'] || !$source['name_confirmed']
            || $target === null || !$target['can_edit'] || !$target['name_confirmed']) {
            throw new InvalidArgumentException('You need edit access to both calendars to paste events.');
        }

        $this->pdo->beginTransaction();
        try {
            $now = gmdate('Y-m-d H:i:s');
            $copyEvents = $this->pdo->prepare(
                'INSERT INTO calendar_events
                 (user_id, calendar_id, title, description, starts_at, ends_at, created_at, updated_at)
                 SELECT :user_id, :target_calendar_id, title, description, starts_at, ends_at, :created_at, :updated_at
                 FROM calendar_events WHERE calendar_id = :source_calendar_id'
            );
            $copyEvents->execute([
                'user_id' => $userId,
                'target_calendar_id' => $targetCalendarId,
                'created_at' => $now,
                'updated_at' => $now,
                'source_calendar_id' => $sourceCalendarId,
            ]);
            $copiedCount = $copyEvents->rowCount();
            if ($cut) {
                $this->pdo->prepare('DELETE FROM calendar_events WHERE calendar_id = :calendar_id')
                    ->execute(['calendar_id' => $sourceCalendarId]);
            }
            $this->pdo->commit();

            return $copiedCount;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function ensureUniqueName(int $userId, string $name, ?int $exceptCalendarId = null): void
    {
        $sql = 'SELECT 1 FROM user_calendars WHERE owner_user_id = :user_id AND name = :name';
        $params = ['user_id' => $userId, 'name' => $name];
        if ($exceptCalendarId !== null) {
            $sql .= ' AND id <> :except_id';
            $params['except_id'] = $exceptCalendarId;
        }
        $statement = $this->pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($params);
        if ($statement->fetchColumn() !== false) {
            throw new InvalidArgumentException('You already have a calendar with that name.');
        }
    }

    private function nameExists(int $userId, string $name): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM user_calendars WHERE owner_user_id = :user_id AND name = :name LIMIT 1'
        );
        $statement->execute(['user_id' => $userId, 'name' => $name]);

        return $statement->fetchColumn() !== false;
    }

    private function requireOwnedCalendar(int $userId, int $calendarId): void
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM user_calendars
             WHERE id = :id AND owner_user_id = :user_id AND team_id IS NULL AND name_confirmed = :confirmed'
        );
        $statement->execute(['id' => $calendarId, 'user_id' => $userId, 'confirmed' => 1]);
        if ($statement->fetchColumn() === false) {
            throw new InvalidArgumentException('That personal calendar is not available.');
        }
    }

    public function syncCalendar(int $calendarId): void
    {
        $calendarStatement = $this->pdo->prepare(
            'SELECT id, owner_user_id, team_id, name
             FROM user_calendars WHERE id = :id AND name_confirmed = :name_confirmed'
        );
        $calendarStatement->execute(['id' => $calendarId, 'name_confirmed' => 1]);
        $calendar = $calendarStatement->fetch(PDO::FETCH_ASSOC);
        if ($calendar === false) {
            throw new InvalidArgumentException('That calendar is not ready to be synchronized.');
        }

        if ($calendar['team_id'] !== null) {
            $storageStatement = $this->pdo->prepare(
                'SELECT d.storage_key
                 FROM teams t JOIN storage_drives d ON d.owner_user_id = t.host_user_id
                 WHERE t.id = :team_id AND d.drive_number = :drive_number'
            );
            $storageStatement->execute(['team_id' => $calendar['team_id'], 'drive_number' => 1]);
        } else {
            $storageStatement = $this->pdo->prepare(
                'SELECT storage_key FROM storage_drives
                 WHERE owner_user_id = :user_id AND drive_number = :drive_number'
            );
            $storageStatement->execute(['user_id' => $calendar['owner_user_id'], 'drive_number' => 1]);
        }
        $storageKey = $storageStatement->fetchColumn();
        if (!is_string($storageKey) || $storageKey === '') {
            throw new RuntimeException('The calendar storage drive is not configured.');
        }

        $eventsStatement = $this->pdo->prepare(
            'SELECT id, title, description, starts_at, ends_at
             FROM calendar_events WHERE calendar_id = :calendar_id ORDER BY starts_at, id'
        );
        $eventsStatement->execute(['calendar_id' => $calendarId]);
        $contents = json_encode([
            'calendar_id' => (int) $calendar['id'],
            'name' => (string) $calendar['name'],
            'timezone' => 'UTC',
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'events' => $eventsStatement->fetchAll(PDO::FETCH_ASSOC),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

        $this->storage->writeFileForUser(
            (string) $storageKey,
            'System',
            'calendar-' . (int) $calendar['id'] . '.json',
            $contents
        );
    }

    private static function validateName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new InvalidArgumentException('Enter a calendar name of up to 80 characters.');
        }

        return $name;
    }
}
