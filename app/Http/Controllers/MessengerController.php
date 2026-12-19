<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\TeamService;
use App\Support\Csrf;
use PDO;

/** Internal messages between ONSLO AI members. */
final class MessengerController
{
    private const VIEWS = [
        'new' => 'New',
        'read' => 'Read',
        'priority' => 'Important',
        'sent' => 'Sent',
        'trash' => 'Trash',
    ];

    public function index(): void
    {
        $user = $this->requireActiveTeamUser();
        $viewInput = $_GET['view'] ?? 'new';
        $view = is_string($viewInput) && isset(self::VIEWS[$viewInput]) ? $viewInput : 'new';
        $filter = match ($view) {
            'read' => 'm.recipient_user_id = :recipient_user_id AND m.recipient_trashed_at IS NULL AND m.recipient_deleted_at IS NULL AND m.read_at IS NOT NULL',
            'priority' => 'm.recipient_user_id = :recipient_user_id AND m.recipient_trashed_at IS NULL AND m.recipient_deleted_at IS NULL AND m.is_priority = 1',
            'sent' => 'm.sender_user_id = :sender_user_id AND m.sender_trashed_at IS NULL AND m.sender_deleted_at IS NULL',
            'trash' => '((m.recipient_user_id = :recipient_user_id AND m.recipient_trashed_at IS NOT NULL AND m.recipient_deleted_at IS NULL)
                         OR (m.sender_user_id = :sender_user_id AND m.sender_trashed_at IS NOT NULL AND m.sender_deleted_at IS NULL))',
            default => 'm.recipient_user_id = :recipient_user_id AND m.recipient_trashed_at IS NULL AND m.recipient_deleted_at IS NULL AND m.read_at IS NULL',
        };

        $statement = app_db()->prepare(
            "SELECT m.id, m.subject, m.is_priority, m.read_at, m.created_at,
                    s.id AS sender_id, s.first_name AS sender_first_name,
                    s.last_name AS sender_last_name, s.email AS sender_email,
                    r.id AS recipient_id, r.first_name AS recipient_first_name,
                    r.last_name AS recipient_last_name, r.email AS recipient_email
             FROM messages m JOIN users s ON s.id = m.sender_user_id
             JOIN users r ON r.id = m.recipient_user_id
             JOIN team_members sender_team ON sender_team.user_id = m.sender_user_id
             JOIN team_members recipient_team ON recipient_team.user_id = m.recipient_user_id
             WHERE sender_team.team_id = recipient_team.team_id AND {$filter}
             ORDER BY m.created_at DESC, m.id DESC
             LIMIT 100"
        );
        $filterParameters = match ($view) {
            'sent' => ['sender_user_id' => $user['id']],
            'trash' => ['recipient_user_id' => $user['id'], 'sender_user_id' => $user['id']],
            default => ['recipient_user_id' => $user['id']],
        };
        $statement->execute($filterParameters);

        render('messenger/index', [
            'title' => 'Messenger',
            'user' => $user,
            'view' => $view,
            'viewLabel' => self::VIEWS[$view],
            'messages' => $statement->fetchAll(PDO::FETCH_ASSOC),
            'messageCounts' => (new \App\Services\NavigationService(app_db()))->forUser($user)['messageCounts'],
            'teamMembers' => (new TeamService(app_db()))->membersForUser((int) $user['id']),
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function show(): void
    {
        $user = $this->requireActiveTeamUser();
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        $pdo = app_db();
        $statement = $pdo->prepare(
            'SELECT m.id, m.subject, m.body, m.is_priority, m.read_at, m.created_at,
                    r.id AS recipient_id, r.first_name AS recipient_first_name,
                    r.last_name AS recipient_last_name, r.email AS recipient_email,
                    s.id AS sender_id, s.first_name AS sender_first_name,
                    s.last_name AS sender_last_name, s.email AS sender_email
             FROM messages m JOIN users s ON s.id = m.sender_user_id
             JOIN users r ON r.id = m.recipient_user_id
             JOIN team_members sender_team ON sender_team.user_id = m.sender_user_id
             JOIN team_members recipient_team ON recipient_team.user_id = m.recipient_user_id
             WHERE m.id = :id AND (
                 (m.recipient_user_id = :recipient_user_id AND m.recipient_deleted_at IS NULL)
                 OR (m.sender_user_id = :sender_user_id AND m.sender_deleted_at IS NULL)
             )
               AND sender_team.team_id = recipient_team.team_id'
        );
        $statement->execute([
            'id' => $id === false ? 0 : (int) $id,
            'recipient_user_id' => $user['id'],
            'sender_user_id' => $user['id'],
        ]);
        $message = $statement->fetch(PDO::FETCH_ASSOC);
        if ($message === false) {
            set_flash_message('error', 'That message could not be found.');
            redirect('/messenger');
        }

        if ((int) $message['recipient_id'] === (int) $user['id'] && $message['read_at'] === null) {
            $pdo->prepare('UPDATE messages SET read_at = :read_at WHERE id = :id AND recipient_user_id = :user_id')
                ->execute(['read_at' => gmdate('Y-m-d H:i:s'), 'id' => $message['id'], 'user_id' => $user['id']]);
        }

        render('messenger/show', [
            'title' => $message['subject'],
            'user' => $user,
            'message' => $message,
        ]);
    }

    public function compose(): void
    {
        $user = $this->requireActiveTeamUser();
        $toInput = $_GET['to'] ?? '';
        $subjectInput = $_GET['subject'] ?? '';

        render('messenger/compose', [
            'title' => 'Compose message',
            'user' => $user,
            'teamMembers' => (new TeamService(app_db()))->membersForUser((int) $user['id']),
            'old' => [
                'to' => is_string($toInput) ? mb_substr($toInput, 0, 255) : '',
                'subject' => is_string($subjectInput) ? mb_substr($subjectInput, 0, 200) : '',
                'body' => '',
                'priority' => false,
            ],
            'error' => null,
        ]);
    }

    public function send(): void
    {
        $user = $this->requireActiveTeamUser();
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            http_response_code(419);
            echo 'Request expired. Refresh the page and try again.';
            return;
        }

        $to = strtolower(trim((string) ($_POST['to'] ?? '')));
        $subject = trim((string) ($_POST['subject'] ?? ''));
        $body = trim((string) ($_POST['body'] ?? ''));
        $priority = ($_POST['priority'] ?? '') === '1';
        $old = ['to' => $to, 'subject' => $subject, 'body' => $body, 'priority' => $priority];

        $error = null;
        $recipientId = null;
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            $error = 'Enter the email address of an ONSLO AI member.';
        } elseif ($subject === '' || mb_strlen($subject) > 200) {
            $error = 'Add a subject of up to 200 characters.';
        } elseif ($body === '' || mb_strlen($body) > 10000) {
            $error = 'Write a message of up to 10,000 characters.';
        } else {
            $lookup = app_db()->prepare(
                "SELECT u.id FROM users u LEFT JOIN admin_users a ON a.user_id = u.id
                 WHERE LOWER(u.email) = :email AND (a.role_key IS NULL OR a.role_key <> 'super_admin') LIMIT 1"
            );
            $lookup->execute(['email' => $to]);
            $recipientId = $lookup->fetchColumn();
            if ($recipientId === false) {
                $error = 'No ONSLO AI member uses that email address.';
            } elseif ((int) $recipientId === (int) $user['id']) {
                $error = 'You cannot message yourself.';
            } elseif (!(new TeamService(app_db()))->sameTeam((int) $user['id'], (int) $recipientId)) {
                $error = 'You can only message members of your team.';
            }
        }

        if ($error !== null) {
            render('messenger/compose', [
                'title' => 'Compose message',
                'user' => $user,
                'teamMembers' => (new TeamService(app_db()))->membersForUser((int) $user['id']),
                'old' => $old,
                'error' => $error,
            ], 422);
            return;
        }

        app_db()->prepare(
            'INSERT INTO messages (sender_user_id, recipient_user_id, subject, body, is_priority, created_at)
             VALUES (:sender_user_id, :recipient_user_id, :subject, :body, :is_priority, :created_at)'
        )->execute([
            'sender_user_id' => $user['id'],
            'recipient_user_id' => (int) $recipientId,
            'subject' => $subject,
            'body' => $body,
            'is_priority' => $priority ? 1 : 0,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $messageId = (int) app_db()->lastInsertId();
        try {
            (new \App\Services\UserNotificationService(app_db()))->notify(
                (int) $recipientId,
                'messages',
                ($priority ? 'Important message from ' : 'New message from ') . trim($user['first_name'] . ' ' . $user['last_name']),
                $subject,
                '/messenger/message?id=' . $messageId,
                (int) $user['id']
            );
        } catch (\Throwable) {
            // The message is sent even if the notification can't be saved.
        }

        set_flash_message('success', 'Message sent to ' . $to . '.');
        redirect('/messenger');
    }

    public function trash(): void
    {
        $user = $this->requireActiveTeamUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $id = filter_var($_POST['message_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            set_flash_message('error', 'Choose a message to move to Trash.');
            redirect('/messenger');
        }
        $now = gmdate('Y-m-d H:i:s');
        $pdo = app_db();
        $recipientUpdate = $pdo->prepare(
            'UPDATE messages SET recipient_trashed_at = :trashed_at
             WHERE id = :id AND recipient_user_id = :recipient_id
               AND recipient_trashed_at IS NULL AND recipient_deleted_at IS NULL'
        );
        $recipientUpdate->execute(['trashed_at' => $now, 'id' => $id, 'recipient_id' => $user['id']]);
        if ($recipientUpdate->rowCount() === 0) {
            $senderUpdate = $pdo->prepare(
                'UPDATE messages SET sender_trashed_at = :trashed_at
                 WHERE id = :id AND sender_user_id = :sender_id
                   AND sender_trashed_at IS NULL AND sender_deleted_at IS NULL'
            );
            $senderUpdate->execute(['trashed_at' => $now, 'id' => $id, 'sender_id' => $user['id']]);
            if ($senderUpdate->rowCount() === 0) {
                set_flash_message('error', 'That message is unavailable or already in Trash.');
                redirect('/messenger');
            }
        }
        set_flash_message('success', 'Message moved to Trash.');
        redirect('/messenger');
    }

    public function emptyTrash(): void
    {
        $user = $this->requireActiveTeamUser();
        if (!$this->validateCsrf()) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        $pdo = app_db();
        foreach ([
            'UPDATE messages SET recipient_deleted_at = :deleted_at
             WHERE recipient_user_id = :user_id AND recipient_trashed_at IS NOT NULL AND recipient_deleted_at IS NULL',
            'UPDATE messages SET sender_deleted_at = :deleted_at
             WHERE sender_user_id = :user_id AND sender_trashed_at IS NOT NULL AND sender_deleted_at IS NULL',
        ] as $sql) {
            $pdo->prepare($sql)->execute(['deleted_at' => $now, 'user_id' => $user['id']]);
        }
        set_flash_message('success', 'Trash emptied.');
        redirect('/messenger?view=trash');
    }

    private function validateCsrf(): bool
    {
        $token = $_POST['_token'] ?? null;
        if (Csrf::isValid(is_string($token) ? $token : null)) {
            return true;
        }
        http_response_code(419);
        render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);

        return false;
    }

    private function requireActiveTeamUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }
        if ((new TeamService(app_db()))->activeTeamHostIdForUser((int) $user['id']) === null) {
            set_flash_message('error', 'Messenger is available only to users with an active Host or Team Member account.');
            redirect('/team');
        }

        return $user;
    }
}
