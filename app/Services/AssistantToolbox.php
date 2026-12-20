<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * The only actions the Assistant AI can take, each checked here on the server against the
 * signed-in member's own permissions. There is no file system, database, terminal, settings
 * or code access: anything not listed in definitions() does not exist for the AI.
 *
 * Actions that send, delete or change an existing appointment are never done straight away:
 * they become a pending action the member must Confirm on screen (see confirm()).
 */
final class AssistantToolbox implements AssistantTools
{
    private const CONFIRM = ['calendar_update_event', 'calendar_delete_event', 'messenger_send'];
    /** @var list<int> pending action ids created during this reply */
    private array $pending = [];

    public function __construct(private readonly PDO $pdo, private readonly int $userId, private readonly ?int $conversationId = null)
    {
    }

    /** Tool definitions sent to Claude. */
    public function definitions(): array
    {
        $tools = [
            ['name' => 'calendar_list_calendars', 'description' => "List the member's calendars (their own and ones shared with them).", 'input_schema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'calendar_list_events', 'description' => "List the member's calendar events between two dates (inclusive). Use for questions like 'what do I have next week'.", 'input_schema' => ['type' => 'object', 'properties' => [
                'from_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'to_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            ], 'required' => ['from_date', 'to_date']]],
            ['name' => 'calendar_create_event', 'description' => 'Create an event or reminder. Checks for clashes and reports them. Use repeat for recurring events.', 'input_schema' => ['type' => 'object', 'properties' => [
                'title' => ['type' => 'string'],
                'starts_at' => ['type' => 'string', 'description' => 'YYYY-MM-DDTHH:MM, local time'],
                'ends_at' => ['type' => 'string', 'description' => 'YYYY-MM-DDTHH:MM; default 1 hour after the start (15 minutes for reminders)'],
                'description' => ['type' => 'string'],
                'calendar_id' => ['type' => 'integer', 'description' => 'Optional; defaults to their first calendar'],
                'repeat' => ['type' => 'string', 'enum' => ['none', 'daily', 'weekly', 'monthly']],
                'repeat_count' => ['type' => 'integer', 'description' => 'How many times in total, 2-52'],
            ], 'required' => ['title', 'starts_at']]],
            ['name' => 'calendar_update_event', 'description' => 'Change an existing event (title, time or description). The member must confirm on screen before it changes.', 'input_schema' => ['type' => 'object', 'properties' => [
                'event_id' => ['type' => 'integer'],
                'title' => ['type' => 'string'],
                'starts_at' => ['type' => 'string'],
                'ends_at' => ['type' => 'string'],
                'description' => ['type' => 'string'],
            ], 'required' => ['event_id']]],
            ['name' => 'calendar_delete_event', 'description' => 'Cancel (delete) an event. The member must confirm on screen first.', 'input_schema' => ['type' => 'object', 'properties' => [
                'event_id' => ['type' => 'integer'],
            ], 'required' => ['event_id']]],
            ['name' => 'contacts_find', 'description' => "Find people by name or email in the member's team and saved Contacts. Use before messenger_send to get the right person (only team members can be messaged).", 'input_schema' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string'],
            ], 'required' => ['name']]],
            ['name' => 'contacts_add', 'description' => "Save a new contact in the member's Contacts app.", 'input_schema' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string'], 'email' => ['type' => 'string'], 'phone' => ['type' => 'string'],
                'company' => ['type' => 'string'], 'title' => ['type' => 'string'], 'address' => ['type' => 'string'], 'notes' => ['type' => 'string'],
            ], 'required' => ['name']]],
            ['name' => 'contacts_update', 'description' => "Update a saved contact (use contacts_find first to get its id). Only the fields given change.", 'input_schema' => ['type' => 'object', 'properties' => [
                'contact_id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'email' => ['type' => 'string'], 'phone' => ['type' => 'string'],
                'company' => ['type' => 'string'], 'title' => ['type' => 'string'], 'address' => ['type' => 'string'], 'notes' => ['type' => 'string'],
            ], 'required' => ['contact_id']]],
            ['name' => 'messenger_search', 'description' => "Search the member's own Messenger messages (sent and received). Optionally limit to one person.", 'input_schema' => ['type' => 'object', 'properties' => [
                'query' => ['type' => 'string', 'description' => 'Words to look for; empty for the latest'],
                'person' => ['type' => 'string', 'description' => 'Name or email of the other person'],
            ]]],
            ['name' => 'messenger_read', 'description' => 'Read one Messenger message in full (only messages the member sent or received).', 'input_schema' => ['type' => 'object', 'properties' => [
                'message_id' => ['type' => 'integer'],
            ], 'required' => ['message_id']]],
            ['name' => 'messenger_send', 'description' => 'Prepare a Messenger message to a team member. It is NOT sent until the member presses Send on screen.', 'input_schema' => ['type' => 'object', 'properties' => [
                'to' => ['type' => 'string', 'description' => 'Name or email of a team member'],
                'subject' => ['type' => 'string'],
                'body' => ['type' => 'string'],
            ], 'required' => ['to', 'subject', 'body']]],
        ];

        return $tools;
    }

    /** @return list<int> */
    public function pendingActions(): array
    {
        return $this->pending;
    }

    /** Runs one tool call from the AI and returns text for the AI. Never throws to the AI loop. */
    public function run(string $name, array $input): string
    {
        try {
            $result = match ($name) {
                'calendar_list_calendars' => $this->listCalendars(),
                'calendar_list_events' => $this->listEvents((string) ($input['from_date'] ?? ''), (string) ($input['to_date'] ?? '')),
                'calendar_create_event' => $this->createEvent($input),
                'calendar_update_event', 'calendar_delete_event', 'messenger_send' => $this->propose($name, $input),
                'contacts_find' => $this->findContacts((string) ($input['name'] ?? '')),
                'contacts_add' => ['saved' => true, 'contact_id' => (new ContactService($this->pdo))->save($this->userId, $input), 'link' => '/contacts'],
                'contacts_update' => (function () use ($input): array {
                    $contacts = new ContactService($this->pdo);
                    $id = (int) ($input['contact_id'] ?? 0);
                    $current = $contacts->find($this->userId, $id) ?? throw new InvalidArgumentException('That contact is not available.');
                    $contacts->save($this->userId, array_merge($current, array_intersect_key($input, array_flip(ContactService::FIELDS))), $id);

                    return ['updated' => true, 'contact_id' => $id];
                })(),
                'messenger_search' => $this->searchMessages((string) ($input['query'] ?? ''), (string) ($input['person'] ?? '')),
                'messenger_read' => $this->readMessage((int) ($input['message_id'] ?? 0)),
                default => throw new InvalidArgumentException('That action is not available.'),
            };

            return json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException|RuntimeException|\JsonException $exception) {
            return json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE) ?: '{"error":"failed"}';
        }
    }

    // ---- calendar --------------------------------------------------------------------------

    private function calendars(): CalendarService
    {
        return new CalendarService($this->pdo);
    }

    private function listCalendars(): array
    {
        return array_map(static fn (array $c): array => ['id' => $c['id'], 'name' => $c['name'], 'can_edit' => $c['can_edit'], 'shared' => $c['is_team']],
            array_values(array_filter($this->calendars()->calendarsForUser($this->userId), static fn (array $c): bool => $c['name_confirmed'])));
    }

    /** @return list<int> */
    private function calendarIds(bool $editableOnly = false): array
    {
        $ids = [];
        foreach ($this->calendars()->calendarsForUser($this->userId) as $calendar) {
            if ($calendar['name_confirmed'] && (!$editableOnly || $calendar['can_edit'])) {
                $ids[] = $calendar['id'];
            }
        }

        return $ids;
    }

    private function listEvents(string $from, string $to): array
    {
        $start = $this->date($from);
        $end = $this->date($to)->modify('+1 day');
        if ($end <= $start || $start->diff($end)->days > 366) {
            throw new InvalidArgumentException('Choose a date range of up to one year.');
        }
        $ids = $this->calendarIds();
        if ($ids === []) {
            return ['events' => [], 'note' => 'The member has no calendars yet.'];
        }
        $statement = $this->pdo->prepare(
            'SELECT e.id, e.calendar_id, e.title, e.description, e.starts_at, e.ends_at FROM calendar_events e
             WHERE e.calendar_id IN (' . implode(',', $ids) . ') AND e.starts_at >= :start AND e.starts_at < :end ORDER BY e.starts_at LIMIT 200'
        );
        $statement->execute(['start' => $start->format('Y-m-d 00:00:00'), 'end' => $end->format('Y-m-d 00:00:00')]);

        return ['events' => $statement->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function createEvent(array $input): array
    {
        $calendarId = (int) ($input['calendar_id'] ?? 0);
        $editable = $this->calendarIds(true);
        if ($calendarId === 0) {
            $calendarId = $editable[0] ?? 0;
        }
        if (!in_array($calendarId, $editable, true)) {
            throw new InvalidArgumentException($editable === [] ? 'The member has no calendar they can add events to. They can create one in Calendar.' : 'That calendar is not available.');
        }
        $title = $this->title((string) ($input['title'] ?? ''));
        $start = $this->dateTime((string) ($input['starts_at'] ?? ''));
        $end = isset($input['ends_at']) && $input['ends_at'] !== '' ? $this->dateTime((string) $input['ends_at']) : $start->modify(stripos($title, 'remind') !== false ? '+15 minutes' : '+1 hour');
        if ($end <= $start) {
            throw new InvalidArgumentException('The end must be after the start.');
        }
        $description = mb_substr(trim((string) ($input['description'] ?? '')), 0, 2000);
        $repeat = in_array($input['repeat'] ?? 'none', ['daily', 'weekly', 'monthly'], true) ? (string) $input['repeat'] : 'none';
        $count = $repeat === 'none' ? 1 : max(2, min(52, (int) ($input['repeat_count'] ?? 10)));
        $step = ['none' => '+0 days', 'daily' => '+1 day', 'weekly' => '+1 week', 'monthly' => '+1 month'][$repeat];
        $clashes = $this->clashes($start, $end, null);
        $now = gmdate('Y-m-d H:i:s');
        $insert = $this->pdo->prepare(
            'INSERT INTO calendar_events (user_id, calendar_id, title, description, starts_at, ends_at, created_at, updated_at)
             VALUES (:user_id, :calendar_id, :title, :description, :starts_at, :ends_at, :now, :now)'
        );
        $created = [];
        for ($i = 0; $i < $count; $i++) {
            $insert->execute(['user_id' => $this->userId, 'calendar_id' => $calendarId, 'title' => $title, 'description' => $description,
                'starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $end->format('Y-m-d H:i:s'), 'now' => $now]);
            $created[] = ['id' => (int) $this->pdo->lastInsertId(), 'starts_at' => $start->format('Y-m-d H:i')];
            $start = $start->modify($step);
            $end = $end->modify($step);
        }
        $this->syncCalendar($calendarId);

        return ['created' => $created, 'calendar_id' => $calendarId, 'clashes_with' => $clashes, 'link' => '/calendar?calendar=' . $calendarId];
    }

    private function eventForEdit(int $eventId): array
    {
        $ids = $this->calendarIds(true);
        if ($ids === []) {
            throw new InvalidArgumentException('That event is not available.');
        }
        $statement = $this->pdo->prepare('SELECT * FROM calendar_events WHERE id = :id AND calendar_id IN (' . implode(',', $ids) . ')');
        $statement->execute(['id' => $eventId]);
        $event = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($event)) {
            throw new InvalidArgumentException('That event is not available, or the member cannot change it.');
        }

        return $event;
    }

    private function clashes(DateTimeImmutable $start, DateTimeImmutable $end, ?int $exceptId): array
    {
        $ids = $this->calendarIds();
        if ($ids === []) {
            return [];
        }
        $statement = $this->pdo->prepare(
            'SELECT id, title, starts_at, ends_at FROM calendar_events WHERE calendar_id IN (' . implode(',', $ids) . ')
             AND starts_at < :end AND ends_at > :start' . ($exceptId !== null ? ' AND id <> ' . $exceptId : '') . ' LIMIT 10'
        );
        $statement->execute(['start' => $start->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s')]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function syncCalendar(int $calendarId): void
    {
        try {
            $this->calendars()->syncCalendar($calendarId);
        } catch (RuntimeException) {
            // The event is saved; the Storage copy catches up next time Calendar saves.
        }
    }

    // ---- contacts and messenger ------------------------------------------------------------

    private function findContacts(string $name): array
    {
        $needle = mb_strtolower(trim($name));
        $people = [];
        foreach ((new TeamService($this->pdo))->membersForUser($this->userId) as $member) {
            $full = trim($member['first_name'] . ' ' . $member['last_name']);
            if ($needle === '' || str_contains(mb_strtolower($full . ' ' . $member['email']), $needle)) {
                $people[] = ['name' => $full, 'email' => $member['email']];
            }
        }
        foreach ($this->savedContacts($needle) as $contact) {
            $people[] = $contact;
        }

        return ['people' => array_slice($people, 0, 20), 'note' => $people === [] ? 'Nobody matched. Only team members can be messaged in ONSLO Messenger.' : ''];
    }

    /** Contacts the member saved in the Contacts app (when it exists). */
    private function savedContacts(string $needle): array
    {
        try {
            $statement = $this->pdo->prepare(
                "SELECT id AS contact_id, name, email, phone, company, title FROM contacts WHERE user_id = :user_id
                 AND (LOWER(name) LIKE :q OR LOWER(COALESCE(email, '')) LIKE :q) ORDER BY name LIMIT 20"
            );
            $statement->execute(['user_id' => $this->userId, 'q' => '%' . $needle . '%']);

            return array_map(static fn (array $row): array => array_filter($row + ['saved_contact' => true], static fn ($v) => $v !== null && $v !== ''), $statement->fetchAll(PDO::FETCH_ASSOC));
        } catch (\PDOException) {
            return [];
        }
    }

    private function teamMember(string $who): array
    {
        $needle = mb_strtolower(trim($who));
        $matches = [];
        foreach ((new TeamService($this->pdo))->membersForUser($this->userId) as $member) {
            $full = mb_strtolower(trim($member['first_name'] . ' ' . $member['last_name']));
            if ($needle !== '' && ($needle === mb_strtolower($member['email']) || $needle === $full || str_contains($full, $needle))) {
                $matches[] = $member;
            }
        }
        if ($matches === [] && $needle !== '') {
            // A saved contact with the email of a team member counts too ("message my accountant Sam").
            foreach ($this->savedContacts($needle) as $contact) {
                foreach ((new TeamService($this->pdo))->membersForUser($this->userId) as $member) {
                    if (isset($contact['email']) && mb_strtolower((string) $member['email']) === mb_strtolower((string) $contact['email'])) {
                        $matches[(int) $member['id']] = $member;
                    }
                }
            }
            $matches = array_values($matches);
        }
        if (count($matches) !== 1) {
            throw new InvalidArgumentException($matches === []
                ? 'No team member matches "' . $who . '". Only team members can be messaged.'
                : 'More than one team member matches "' . $who . '": ' . implode(', ', array_map(static fn (array $m): string => $m['first_name'] . ' ' . $m['last_name'] . ' <' . $m['email'] . '>', $matches)) . '. Ask which one.');
        }

        return $matches[0];
    }

    private function searchMessages(string $query, string $person): array
    {
        $sql = 'SELECT m.id, m.subject, m.body, m.created_at, m.sender_user_id, s.first_name AS sf, s.last_name AS sl, r.first_name AS rf, r.last_name AS rl
                FROM messages m JOIN users s ON s.id = m.sender_user_id JOIN users r ON r.id = m.recipient_user_id
                WHERE ((m.sender_user_id = :me AND m.sender_deleted_at IS NULL) OR (m.recipient_user_id = :me2 AND m.recipient_deleted_at IS NULL))';
        $params = ['me' => $this->userId, 'me2' => $this->userId];
        if (trim($person) !== '') {
            $other = $this->teamMember($person);
            $sql .= ' AND (m.sender_user_id = :other OR m.recipient_user_id = :other2)';
            $params += ['other' => $other['id'], 'other2' => $other['id']];
        }
        if (trim($query) !== '') {
            $sql .= ' AND (LOWER(m.subject) LIKE :q OR LOWER(m.body) LIKE :q2)';
            $params += ['q' => '%' . mb_strtolower(trim($query)) . '%', 'q2' => '%' . mb_strtolower(trim($query)) . '%'];
        }
        $statement = $this->pdo->prepare($sql . ' ORDER BY m.id DESC LIMIT 20');
        try {
            $statement->execute($params);
        } catch (\PDOException) {
            // Older databases without sender_deleted_at.
            $statement = $this->pdo->prepare(str_replace([' AND m.sender_deleted_at IS NULL', ' AND m.recipient_deleted_at IS NULL'], '', $sql) . ' ORDER BY m.id DESC LIMIT 20');
            $statement->execute($params);
        }

        return ['messages' => array_map(fn (array $m): array => [
            'id' => (int) $m['id'],
            'from' => (int) $m['sender_user_id'] === $this->userId ? 'me' : trim($m['sf'] . ' ' . $m['sl']),
            'to' => (int) $m['sender_user_id'] === $this->userId ? trim($m['rf'] . ' ' . $m['rl']) : 'me',
            'subject' => $m['subject'],
            'date' => $m['created_at'],
            'preview' => mb_substr((string) $m['body'], 0, 200),
        ], $statement->fetchAll(PDO::FETCH_ASSOC))];
    }

    private function readMessage(int $id): array
    {
        $statement = $this->pdo->prepare(
            'SELECT m.id, m.subject, m.body, m.created_at, m.sender_user_id, s.first_name AS sf, s.last_name AS sl, r.first_name AS rf, r.last_name AS rl
             FROM messages m JOIN users s ON s.id = m.sender_user_id JOIN users r ON r.id = m.recipient_user_id
             WHERE m.id = :id AND (m.sender_user_id = :me OR m.recipient_user_id = :me2)'
        );
        $statement->execute(['id' => $id, 'me' => $this->userId, 'me2' => $this->userId]);
        $m = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($m)) {
            throw new InvalidArgumentException('That message is not available.');
        }

        return ['id' => (int) $m['id'], 'from' => trim($m['sf'] . ' ' . $m['sl']), 'to' => trim($m['rf'] . ' ' . $m['rl']),
            'subject' => $m['subject'], 'date' => $m['created_at'], 'body' => mb_substr((string) $m['body'], 0, 8000)];
    }

    // ---- confirmations ---------------------------------------------------------------------

    /** Checks the request now and saves it for the member to Confirm or Cancel. */
    private function propose(string $kind, array $input): array
    {
        $payload = match ($kind) {
            'calendar_delete_event' => (function () use ($input): array {
                $event = $this->eventForEdit((int) ($input['event_id'] ?? 0));

                return ['event_id' => (int) $event['id'], 'summary' => 'Cancel "' . $event['title'] . '" on ' . substr((string) $event['starts_at'], 0, 16)];
            })(),
            'calendar_update_event' => (function () use ($input): array {
                $event = $this->eventForEdit((int) ($input['event_id'] ?? 0));
                $changes = [];
                if (isset($input['title']) && $input['title'] !== '') {
                    $changes['title'] = $this->title((string) $input['title']);
                }
                if (isset($input['starts_at']) && $input['starts_at'] !== '') {
                    $changes['starts_at'] = $this->dateTime((string) $input['starts_at'])->format('Y-m-d H:i:s');
                }
                if (isset($input['ends_at']) && $input['ends_at'] !== '') {
                    $changes['ends_at'] = $this->dateTime((string) $input['ends_at'])->format('Y-m-d H:i:s');
                } elseif (isset($changes['starts_at'])) {
                    $length = strtotime((string) $event['ends_at']) - strtotime((string) $event['starts_at']);
                    $changes['ends_at'] = gmdate('Y-m-d H:i:s', strtotime($changes['starts_at'] . ' UTC') + max(900, $length));
                }
                if (array_key_exists('description', $input)) {
                    $changes['description'] = mb_substr(trim((string) $input['description']), 0, 2000);
                }
                if ($changes === []) {
                    throw new InvalidArgumentException('Nothing to change.');
                }

                return ['event_id' => (int) $event['id'], 'changes' => $changes,
                    'summary' => 'Change "' . $event['title'] . '" (' . substr((string) $event['starts_at'], 0, 16) . ')'
                        . (isset($changes['starts_at']) ? ' to ' . substr($changes['starts_at'], 0, 16) : '')
                        . (isset($changes['title']) ? ', renamed "' . $changes['title'] . '"' : '')];
            })(),
            'messenger_send' => (function () use ($input): array {
                $to = $this->teamMember((string) ($input['to'] ?? ''));
                $subject = trim((string) ($input['subject'] ?? ''));
                $body = trim((string) ($input['body'] ?? ''));
                if ($subject === '' || mb_strlen($subject) > 200 || $body === '' || mb_strlen($body) > 10000) {
                    throw new InvalidArgumentException('A message needs a subject (up to 200 characters) and a message (up to 10,000).');
                }

                return ['to_user_id' => (int) $to['id'], 'to_name' => trim($to['first_name'] . ' ' . $to['last_name']), 'to_email' => $to['email'],
                    'subject' => $subject, 'body' => $body, 'summary' => 'Send a message to ' . trim($to['first_name'] . ' ' . $to['last_name'])];
            })(),
        };
        $this->pdo->prepare(
            "INSERT INTO ai_pending_actions (user_id, conversation_id, kind, payload, status, created_at)
             VALUES (:user_id, :conversation_id, :kind, :payload, 'pending', :now)"
        )->execute(['user_id' => $this->userId, 'conversation_id' => $this->conversationId, 'kind' => $kind,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'now' => gmdate('Y-m-d H:i:s')]);
        $this->pending[] = (int) $this->pdo->lastInsertId();

        return ['status' => 'waiting_for_member', 'note' => 'Nothing has happened yet. The member sees a card with ' . ($kind === 'messenger_send' ? 'Send' : 'Confirm') . ' and Cancel buttons below your reply. Tell them to check it and press ' . ($kind === 'messenger_send' ? 'Send' : 'Confirm') . '.'];
    }

    /** The member pressed Confirm: checks everything again with their permissions now, then does it. */
    public function confirm(int $actionId): string
    {
        $action = $this->action($actionId);
        $payload = json_decode((string) $action['payload'], true, 512, JSON_THROW_ON_ERROR);
        $claim = $this->pdo->prepare("UPDATE ai_pending_actions SET status = 'working' WHERE id = :id AND user_id = :user_id AND status = 'pending'");
        $claim->execute(['id' => $actionId, 'user_id' => $this->userId]);
        if ($claim->rowCount() !== 1) {
            throw new InvalidArgumentException('This action was already handled.');
        }
        try {
            $result = match ($action['kind']) {
                'calendar_delete_event' => (function () use ($payload): string {
                    $event = $this->eventForEdit((int) $payload['event_id']);
                    $this->pdo->prepare('DELETE FROM calendar_events WHERE id = :id')->execute(['id' => $event['id']]);
                    $this->syncCalendar((int) $event['calendar_id']);

                    return 'Event cancelled.';
                })(),
                'calendar_update_event' => (function () use ($payload): string {
                    $event = $this->eventForEdit((int) $payload['event_id']);
                    $changes = array_intersect_key((array) $payload['changes'], array_flip(['title', 'starts_at', 'ends_at', 'description']));
                    $starts = $changes['starts_at'] ?? $event['starts_at'];
                    $ends = $changes['ends_at'] ?? $event['ends_at'];
                    if (strtotime((string) $ends) <= strtotime((string) $starts)) {
                        throw new InvalidArgumentException('The end must be after the start.');
                    }
                    $set = implode(', ', array_map(static fn (string $field): string => $field . ' = :' . $field, array_keys($changes)));
                    $this->pdo->prepare('UPDATE calendar_events SET ' . $set . ', updated_at = :updated_at WHERE id = :id')
                        ->execute($changes + ['updated_at' => gmdate('Y-m-d H:i:s'), 'id' => $event['id']]);
                    $this->syncCalendar((int) $event['calendar_id']);

                    return 'Event updated.';
                })(),
                'messenger_send' => (function () use ($payload): string {
                    (new MessengerService($this->pdo))->send($this->userId, (int) $payload['to_user_id'], (string) $payload['subject'], (string) $payload['body']);

                    return 'Message sent to ' . $payload['to_name'] . '.';
                })(),
                default => throw new InvalidArgumentException('That action is not available.'),
            };
            $this->finish($actionId, 'done', $result);

            return $result;
        } catch (\Throwable $exception) {
            $message = $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException ? $exception->getMessage() : 'That did not work. Nothing was changed.';
            $this->finish($actionId, 'failed', $message);
            throw new InvalidArgumentException($message);
        }
    }

    public function cancel(int $actionId): void
    {
        $this->action($actionId);
        $this->pdo->prepare("UPDATE ai_pending_actions SET status = 'cancelled', result = 'Cancelled.', resolved_at = :now WHERE id = :id AND user_id = :user_id AND status = 'pending'")
            ->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $actionId, 'user_id' => $this->userId]);
    }

    public function action(int $actionId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ai_pending_actions WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $actionId, 'user_id' => $this->userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new InvalidArgumentException('That action is not available.');
        }

        return $row;
    }

    private function finish(int $actionId, string $status, string $result): void
    {
        $this->pdo->prepare('UPDATE ai_pending_actions SET status = :status, result = :result, resolved_at = :now WHERE id = :id')
            ->execute(['status' => $status, 'result' => mb_substr($result, 0, 500), 'now' => gmdate('Y-m-d H:i:s'), 'id' => $actionId]);
    }

    // ---- helpers ---------------------------------------------------------------------------

    private function title(string $title): string
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 120 || preg_match('/[\x00-\x1F\x7F]/', $title) === 1) {
            throw new InvalidArgumentException('Event titles can be 1 to 120 characters.');
        }

        return $title;
    }

    private function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($value), new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== trim($value)) {
            throw new InvalidArgumentException('Dates must look like 2026-12-31.');
        }

        return $date;
    }

    private function dateTime(string $value): DateTimeImmutable
    {
        $value = substr(str_replace(' ', 'T', trim($value)), 0, 16);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d\TH:i') !== $value) {
            throw new InvalidArgumentException('Times must look like 2026-12-31T14:30.');
        }

        return $date;
    }
}
