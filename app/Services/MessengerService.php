<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;

/** Sends ONSLO Messenger messages with the same rules as the Messenger page. */
final class MessengerService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function send(int $senderId, int $recipientId, string $subject, string $body, bool $priority = false): void
    {
        $subject = trim($subject);
        $body = trim($body);
        if ($subject === '' || mb_strlen($subject) > 200 || $body === '' || mb_strlen($body) > 10000) {
            throw new InvalidArgumentException('A message needs a subject (up to 200 characters) and a message (up to 10,000).');
        }
        if ($senderId === $recipientId) {
            throw new InvalidArgumentException('You cannot message yourself.');
        }
        $teams = new TeamService($this->pdo);
        $hostId = $teams->activeTeamHostIdForUser($senderId);
        if ($hostId === null) {
            throw new InvalidArgumentException('Messenger is available only to members of an active team.');
        }
        $admin = $this->pdo->prepare("SELECT 1 FROM admin_users WHERE user_id = :id AND role_key = 'super_admin'");
        $admin->execute(['id' => $recipientId]);
        if ($admin->fetchColumn() !== false || !$teams->sameTeam($senderId, $recipientId)) {
            throw new InvalidArgumentException('You can only message members of your team.');
        }
        if (!(new MembershipPlanService($this->pdo))->allows($hostId, 'team_messaging')) {
            throw new InvalidArgumentException('Messaging between Host and Team Members is not included in this team\'s plan.');
        }
        $this->pdo->prepare(
            'INSERT INTO messages (sender_user_id, recipient_user_id, subject, body, is_priority, created_at)
             VALUES (:sender_user_id, :recipient_user_id, :subject, :body, :is_priority, :created_at)'
        )->execute([
            'sender_user_id' => $senderId, 'recipient_user_id' => $recipientId, 'subject' => $subject,
            'body' => $body, 'is_priority' => $priority ? 1 : 0, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}
