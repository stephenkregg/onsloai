<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Csrf;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class CalendarController
{
    private const UTC = 'UTC';

    public function index(): void
    {
        $user = $this->requireWorkspaceUser();
        $month = $this->month($_GET['month'] ?? gmdate('Y-m'));
        if ($month === null) {
            redirect('/calendar');
        }

        $monthStart = DateTimeImmutable::createFromFormat('!Y-m', $month, new DateTimeZone(self::UTC));
        if ($monthStart === false) {
            throw new \RuntimeException('Unable to parse the selected calendar month.');
        }
        $monthEnd = $monthStart->modify('+1 month');

        $calendarService = new \App\Services\CalendarService(app_db());
        $calendars = $calendarService->calendarsForUser((int) $user['id']);
        $personalCalendars = array_values(array_filter(
            $calendars,
            static fn (array $calendar): bool => $calendar['owner_user_id'] === (int) $user['id']
        ));
        $sharedPersonalCalendars = array_values(array_filter(
            $calendars,
            static fn (array $calendar): bool => !$calendar['is_team'] && !$calendar['can_manage']
        ));
        $pendingCalendar = $calendarService->pendingCalendarName((int) $user['id']);
        $calendarSetup = $pendingCalendar !== null
            ? 'name'
            : ($personalCalendars === [] && $sharedPersonalCalendars === [] ? 'create' : null);
        $calendarLimit = $calendarService->personalCalendarLimit((int) $user['id']);
        if ($calendarSetup !== null) {
            render('calendar/index', [
                'title' => 'Calendar setup',
                'user' => $user,
                'calendarSetup' => $calendarSetup,
                'pendingCalendar' => $pendingCalendar,
                'calendarLimit' => $calendarLimit,
                'month' => $month,
                'monthLabel' => $monthStart->format('F Y'),
                'previousMonth' => $monthStart->modify('-1 month')->format('Y-m'),
                'nextMonth' => $monthStart->modify('+1 month')->format('Y-m'),
                'calendarDays' => [],
                'flashMessage' => take_flash_message(),
            ]);

            return;
        }

        $calendarInput = $_GET['calendar'] ?? null;
        if ($calendarInput === null) {
            $selectedCalendar = $personalCalendars[0] ?? $sharedPersonalCalendars[0] ?? $calendars[0];
        } else {
            $calendarId = filter_var($calendarInput, FILTER_VALIDATE_INT);
            $selectedCalendar = $calendarId === false || $calendarId < 1
                ? null
                : $calendarService->calendarForUser((int) $user['id'], $calendarId);
        }
        if ($selectedCalendar === null || !$selectedCalendar['name_confirmed']) {
            set_flash_message('error', 'That calendar is not available.');
            redirect('/calendar');
        }
        $calendarId = $selectedCalendar['id'];
        foreach ($calendars as &$calendar) {
            $calendar['shared_user_ids'] = $calendar['can_manage']
                ? $calendarService->sharedUserIds((int) $user['id'], $calendar['id'])
                : [];
        }
        unset($calendar);
        try {
            $calendarService->syncCalendar($calendarId);
        } catch (\RuntimeException $exception) {
            set_flash_message(
                'error',
                'Calendar data is available in the database, but its Storage copy could not be updated: ' . $exception->getMessage()
            );
        }

        $firstWeekday = (int) $monthStart->format('N') - 1;
        $gridStart = $monthStart->modify('-' . $firstWeekday . ' days');
        $calendarDays = [];
        for ($offset = 0; $offset < 42; $offset++) {
            $date = $gridStart->modify('+' . $offset . ' days');
            $calendarDays[] = [
                'date' => $date->format('Y-m-d'),
                'day' => $date->format('j'),
                'in_month' => $date->format('Y-m') === $month,
                'events' => [],
            ];
        }

        $eventsStatement = app_db()->prepare(
            'SELECT id, title, description, starts_at, ends_at
             FROM calendar_events
             WHERE calendar_id = :calendar_id AND starts_at >= :month_start AND starts_at < :month_end
             ORDER BY starts_at, id'
        );
        $eventsStatement->execute([
            'calendar_id' => $calendarId,
            'month_start' => $monthStart->format('Y-m-d H:i:s'),
            'month_end' => $monthEnd->format('Y-m-d H:i:s'),
        ]);
        $events = $eventsStatement->fetchAll(PDO::FETCH_ASSOC);
        $eventsByDate = [];
        foreach ($events as $event) {
            $eventsByDate[substr($event['starts_at'], 0, 10)][] = $event;
        }
        foreach ($calendarDays as &$day) {
            $day['events'] = $eventsByDate[$day['date']] ?? [];
        }
        unset($day);

        $editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT);
        $editingEvent = null;
        if ($editId !== false && $editId !== null) {
            $editStatement = app_db()->prepare(
                'SELECT id, title, description, starts_at, ends_at
                 FROM calendar_events WHERE id = :id AND calendar_id = :calendar_id'
            );
            $editStatement->execute(['id' => $editId, 'calendar_id' => $calendarId]);
            $editingEvent = $editStatement->fetch(PDO::FETCH_ASSOC);
            if ($editingEvent === false) {
                set_flash_message('error', 'That calendar event is not available.');
                redirect($this->calendarUrl($calendarId, $month));
            }
        }

        render('calendar/index', [
            'title' => 'Calendar',
            'user' => $user,
            'calendars' => $calendars,
            'teamMembers' => (new \App\Services\TeamService(app_db()))->membersForUser((int) $user['id']),
            'personalCalendarCount' => count($personalCalendars),
            'calendarLimit' => $calendarLimit,
            'canCreatePersonalCalendar' => count($personalCalendars) < $calendarLimit,
            'calendarSetup' => null,
            'selectedCalendar' => $selectedCalendar,
            'month' => $month,
            'monthLabel' => $monthStart->format('F Y'),
            'previousMonth' => $monthStart->modify('-1 month')->format('Y-m'),
            'nextMonth' => $monthStart->modify('+1 month')->format('Y-m'),
            'calendarDays' => $calendarDays,
            'editingEvent' => $editingEvent,
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function createCalendar(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $name = $_POST['name'] ?? '';
        if (!is_string($name)) {
            set_flash_message('error', 'Enter a calendar name of up to 80 characters.');
            redirect('/calendar');
        }

        $calendarService = new \App\Services\CalendarService(app_db());
        try {
            $calendarId = $calendarService->createPersonalCalendar((int) $user['id'], $name);
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/calendar');
        }
        try {
            $calendarService->syncCalendar($calendarId);
        } catch (\RuntimeException $exception) {
            set_flash_message('error', 'Calendar created, but its Storage copy could not be updated: ' . $exception->getMessage());
            redirect($this->calendarUrl($calendarId, gmdate('Y-m')));
        }
        set_flash_message('success', 'Calendar created.');
        redirect($this->calendarUrl($calendarId, gmdate('Y-m')));
    }

    public function nameCalendar(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $calendarId = filter_var($_POST['calendar_id'] ?? '', FILTER_VALIDATE_INT);
        $name = $_POST['name'] ?? '';
        if ($calendarId === false || $calendarId < 1 || !is_string($name)) {
            set_flash_message('error', 'Enter a valid calendar name.');
            redirect('/calendar');
        }

        $calendarService = new \App\Services\CalendarService(app_db());
        try {
            $calendarService->namePendingCalendar((int) $user['id'], $calendarId, $name);
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
            redirect('/calendar');
        }
        try {
            $calendarService->syncCalendar($calendarId);
        } catch (\RuntimeException $exception) {
            set_flash_message('error', 'Calendar named, but its Storage copy could not be updated: ' . $exception->getMessage());
            redirect($this->calendarUrl($calendarId, gmdate('Y-m')));
        }
        set_flash_message('success', 'Calendar named.');
        redirect($this->calendarUrl($calendarId, gmdate('Y-m')));
    }

    public function manageCalendar(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $month = $this->month($_POST['month'] ?? gmdate('Y-m')) ?? gmdate('Y-m');
        $calendarId = filter_var($_POST['calendar_id'] ?? '', FILTER_VALIDATE_INT);
        $returnCalendarId = filter_var($_POST['return_calendar_id'] ?? '', FILTER_VALIDATE_INT);
        $action = $_POST['calendar_action'] ?? '';
        if ($calendarId === false || $calendarId < 1 || !is_string($action)) {
            set_flash_message('error', 'Choose a valid calendar.');
            redirect('/calendar');
        }
        $returnCalendarId = $returnCalendarId !== false && $returnCalendarId > 0
            ? $returnCalendarId
            : $calendarId;
        $service = new \App\Services\CalendarService(app_db());

        try {
            if ($action === 'rename') {
                $name = $_POST['name'] ?? '';
                if (!is_string($name)) {
                    throw new \InvalidArgumentException('Enter a calendar name of up to 80 characters.');
                }
                $service->renamePersonalCalendar((int) $user['id'], $calendarId, $name);
                $service->syncCalendar($calendarId);
                set_flash_message('success', 'Calendar renamed.');
            } elseif ($action === 'duplicate') {
                $newCalendarId = $service->duplicateCalendar((int) $user['id'], $calendarId);
                $service->syncCalendar($newCalendarId);
                set_flash_message('success', 'Calendar duplicated.');
                redirect($this->calendarUrl($newCalendarId, $month));
            } elseif ($action === 'delete') {
                $service->deletePersonalCalendar((int) $user['id'], $calendarId);
                set_flash_message('success', 'Calendar deleted.');
            } elseif ($action === 'paste') {
                $sourceCalendarId = filter_var($_POST['source_calendar_id'] ?? '', FILTER_VALIDATE_INT);
                $operation = $_POST['operation'] ?? '';
                if ($sourceCalendarId === false || $sourceCalendarId < 1
                    || !is_string($operation) || !in_array($operation, ['copy', 'cut'], true)) {
                    throw new \InvalidArgumentException('Choose a valid calendar clipboard action.');
                }
                $copiedCount = $service->pasteEvents(
                    (int) $user['id'],
                    $sourceCalendarId,
                    $calendarId,
                    $operation === 'cut'
                );
                $service->syncCalendar($calendarId);
                if ($operation === 'cut') {
                    $service->syncCalendar($sourceCalendarId);
                }
                set_flash_message(
                    'success',
                    $copiedCount === 1 ? '1 event pasted.' : $copiedCount . ' events pasted.'
                );
            } else {
                throw new \InvalidArgumentException('That calendar action is not available.');
            }
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        } catch (\RuntimeException $exception) {
            set_flash_message('error', 'Calendar changes could not be fully synchronized with Storage: ' . $exception->getMessage());
        }

        redirect($this->calendarUrl($returnCalendarId, $month));
    }

    public function updateCalendarAccess(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $calendarId = filter_var($_POST['calendar_id'] ?? '', FILTER_VALIDATE_INT);
        $month = $this->month($_POST['month'] ?? gmdate('Y-m')) ?? gmdate('Y-m');
        if ($calendarId === false || $calendarId < 1) {
            set_flash_message('error', 'Choose a valid calendar.');
            redirect('/calendar');
        }

        $memberIds = $_POST['team_member_ids'] ?? [];
        if (!is_array($memberIds)) {
            set_flash_message('error', 'Choose valid team members.');
            redirect($this->calendarUrl($calendarId, $month));
        }
        $validatedMemberIds = [];
        foreach ($memberIds as $memberId) {
            $validatedId = filter_var($memberId, FILTER_VALIDATE_INT);
            if ($validatedId === false || $validatedId < 1) {
                set_flash_message('error', 'Choose valid team members.');
                redirect($this->calendarUrl($calendarId, $month));
            }
            $validatedMemberIds[] = $validatedId;
        }

        try {
            (new \App\Services\CalendarService(app_db()))->updateTeamAccess(
                (int) $user['id'],
                $calendarId,
                $validatedMemberIds
            );
            set_flash_message('success', 'Team access updated.');
        } catch (\InvalidArgumentException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($this->calendarUrl($calendarId, $month));
    }

    public function save(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $month = $this->month($_POST['month'] ?? gmdate('Y-m')) ?? gmdate('Y-m');
        $calendarId = filter_var($_POST['calendar_id'] ?? '', FILTER_VALIDATE_INT);
        $titleInput = $_POST['title'] ?? '';
        $descriptionInput = $_POST['description'] ?? '';
        $startsInput = $_POST['starts_at'] ?? '';
        $endsInput = $_POST['ends_at'] ?? '';
        $eventIdInput = $_POST['event_id'] ?? '';
        if ($calendarId === false || $calendarId < 1
            || !is_string($titleInput) || !is_string($descriptionInput) || !is_string($startsInput)
            || !is_string($endsInput) || !is_string($eventIdInput)) {
            $this->invalidEvent($month, null);
        }

        $calendarService = new \App\Services\CalendarService(app_db());
        $calendar = $calendarService->calendarForUser((int) $user['id'], $calendarId);
        if ($calendar === null || !$calendar['name_confirmed']) {
            set_flash_message('error', 'That calendar is not available.');
            redirect('/calendar');
        }
        if (!$calendar['can_edit']) {
            set_flash_message('error', 'Only the Host Member can edit the Team Calendar.');
            redirect($this->calendarUrl($calendarId, $month));
        }

        $title = trim($titleInput);
        $description = trim($descriptionInput);
        $startsAt = $this->parseDateTime($startsInput);
        $endsAt = $this->parseDateTime($endsInput);
        if ($title === '' || mb_strlen($title) > 120 || mb_strlen($description) > 2000
            || preg_match('/[\x00-\x1F\x7F]/', $title)
            || $startsAt === null || $endsAt === null || $endsAt <= $startsAt) {
            $this->invalidEvent($month, $calendarId);
        }

        $pdo = app_db();
        $now = gmdate('Y-m-d H:i:s');
        $values = [
            'calendar_id' => $calendarId,
            'title' => $title,
            'description' => $description,
            'starts_at' => $startsAt->format('Y-m-d H:i:s'),
            'ends_at' => $endsAt->format('Y-m-d H:i:s'),
            'updated_at' => $now,
        ];
        if ($eventIdInput === '') {
            $insert = $pdo->prepare(
                'INSERT INTO calendar_events
                 (user_id, calendar_id, title, description, starts_at, ends_at, created_at, updated_at)
                 VALUES (:user_id, :calendar_id, :title, :description, :starts_at, :ends_at, :created_at, :updated_at)'
            );
            $insert->execute($values + ['user_id' => $user['id'], 'created_at' => $now]);
        } else {
            $eventId = filter_var($eventIdInput, FILTER_VALIDATE_INT);
            if ($eventId === false || $eventId < 1) {
                $this->invalidEvent($month, $calendarId);
            }
            $existing = $pdo->prepare('SELECT 1 FROM calendar_events WHERE id = :id AND calendar_id = :calendar_id');
            $existing->execute(['id' => $eventId, 'calendar_id' => $calendarId]);
            if ($existing->fetchColumn() === false) {
                set_flash_message('error', 'That calendar event is not available.');
                redirect($this->calendarUrl($calendarId, $month));
            }
            $update = $pdo->prepare(
                'UPDATE calendar_events
                 SET title = :title, description = :description, starts_at = :starts_at,
                     ends_at = :ends_at, updated_at = :updated_at
                 WHERE id = :id AND calendar_id = :calendar_id'
            );
            $update->execute($values + ['id' => $eventId]);
        }

        try {
            $calendarService->syncCalendar($calendarId);
        } catch (\RuntimeException $exception) {
            set_flash_message('error', 'Event saved, but the calendar Storage copy could not be updated: ' . $exception->getMessage());
            redirect($this->calendarUrl($calendarId, $month));
        }
        set_flash_message('success', $eventIdInput === '' ? 'Event created.' : 'Event updated.');
        redirect($this->calendarUrl($calendarId, $month));
    }

    public function delete(): void
    {
        $user = $this->requireWorkspaceUser();
        if (!$this->validateCsrf()) {
            return;
        }

        $month = $this->month($_POST['month'] ?? gmdate('Y-m')) ?? gmdate('Y-m');
        $calendarId = filter_var($_POST['calendar_id'] ?? '', FILTER_VALIDATE_INT);
        $eventId = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT);
        if ($calendarId === false || $calendarId < 1 || $eventId === false || $eventId === null || $eventId < 1) {
            set_flash_message('error', 'Choose a valid calendar event.');
            redirect('/calendar');
        }
        $calendarService = new \App\Services\CalendarService(app_db());
        $calendar = $calendarService->calendarForUser((int) $user['id'], $calendarId);
        if ($calendar === null || !$calendar['name_confirmed']) {
            set_flash_message('error', 'That calendar is not available.');
            redirect('/calendar');
        }
        if (!$calendar['can_edit']) {
            set_flash_message('error', 'Only the Host Member can edit the Team Calendar.');
            redirect($this->calendarUrl($calendarId, $month));
        }
        $delete = app_db()->prepare('DELETE FROM calendar_events WHERE id = :id AND calendar_id = :calendar_id');
        $delete->execute(['id' => $eventId, 'calendar_id' => $calendarId]);
        if ($delete->rowCount() !== 1) {
            set_flash_message('error', 'That calendar event is not available.');
        } else {
            try {
                $calendarService->syncCalendar($calendarId);
            } catch (\RuntimeException $exception) {
                set_flash_message('error', 'Event deleted, but the calendar Storage copy could not be updated: ' . $exception->getMessage());
                redirect($this->calendarUrl($calendarId, $month));
            }
            set_flash_message('success', 'Event deleted.');
        }
        redirect($this->calendarUrl($calendarId, $month));
    }

    private function month(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}\z/', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m', $value, new DateTimeZone(self::UTC));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m') !== $value) {
            return null;
        }

        return $value;
    }

    private function parseDateTime(string $value): ?DateTimeImmutable
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone(self::UTC));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d\TH:i') !== $value) {
            return null;
        }

        return $date;
    }

    private function invalidEvent(string $month, ?int $calendarId): never
    {
        set_flash_message('error', 'Enter a title, valid UTC times with the end after the start, and a description under 2,000 characters.');
        redirect(($calendarId === null ? '/calendar?month=' . rawurlencode($month) : $this->calendarUrl($calendarId, $month)) . '#event-form');
    }

    private function calendarUrl(int $calendarId, string $month): string
    {
        return '/calendar?calendar=' . $calendarId . '&month=' . rawurlencode($month);
    }

    private function requireWorkspaceUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        return $user;
    }

    private function validateCsrf(): bool
    {
        $token = $_POST['_token'] ?? null;
        if (Csrf::isValid(is_string($token) ? $token : null)) {
            return true;
        }
        render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);

        return false;
    }
}
