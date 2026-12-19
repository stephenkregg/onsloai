<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use PDO;

/**
 * Emails a team invitation (through Resend, via MailService) and records the result on the invitation.
 * Someone who already has an account is sent to sign in and open Team; someone new is sent to sign up
 * with that email, and the invitation is waiting for them on Team.
 */
final class TeamInviteMailer
{
    /** One email per invitation per 10 minutes, so Resend email can't be used to flood someone. */
    public const RESEND_AFTER_SECONDS = 600;

    public function __construct(private readonly PDO $pdo, private readonly ?\Closure $sender = null)
    {
    }

    /** Returns MailService's result: "sent", "email not set up", "failed: …". */
    public function send(int $invitationId): string
    {
        $statement = $this->pdo->prepare(
            'SELECT i.id, i.email, u.first_name, u.last_name, u.email AS host_email
             FROM team_invitations i JOIN users u ON u.id = i.invited_by
             WHERE i.id = :id'
        );
        $statement->execute(['id' => $invitationId]);
        $invitation = $statement->fetch(PDO::FETCH_ASSOC);
        if ($invitation === false) {
            throw new \InvalidArgumentException('That invitation is no longer available.');
        }

        $host = trim($invitation['first_name'] . ' ' . $invitation['last_name']);
        $host = $host !== '' ? $host : (string) $invitation['host_email'];
        $email = (string) $invitation['email'];
        $hasAccount = $this->hasAccount($email);
        $base = self::baseUrl();
        $link = $hasAccount
            ? $base . '/login?email=' . rawurlencode($email)
            : $base . '/register?email=' . rawurlencode($email);

        $subject = $host . ' invited you to their ONSLO AI team';
        $text = "Hi,\n\n"
            . $host . ' (' . $invitation['host_email'] . ") invited you to join their team on ONSLO AI.\n\n"
            . ($hasAccount
                ? "Sign in with this email address, then open Team to accept:\n" . $link . "\n"
                : "Create your free account with this email address ($email). The invitation will be waiting for you on Team:\n" . $link . "\n")
            . "\nIf you weren't expecting this, you can ignore this email. Nothing happens unless you accept.\n\n"
            . "ONSLO AI\n";

        $result = $this->sender !== null
            ? (string) ($this->sender)($email, $subject, $text)
            : (new MailService($this->pdo))->send($email, $subject, $text);

        $this->pdo->prepare('UPDATE team_invitations SET emailed_at = :now, email_status = :status WHERE id = :id')
            ->execute(['now' => gmdate('Y-m-d H:i:s'), 'status' => substr($result, 0, 120), 'id' => $invitationId]);

        return $result;
    }

    /** Seconds until this invitation may be emailed again (0 = now). */
    public function waitSeconds(int $invitationId): int
    {
        $statement = $this->pdo->prepare('SELECT emailed_at, email_status FROM team_invitations WHERE id = :id');
        $statement->execute(['id' => $invitationId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row['emailed_at'] === null || $row['email_status'] !== 'sent') {
            return 0;
        }

        return max(0, self::RESEND_AFTER_SECONDS - (time() - (int) strtotime($row['emailed_at'] . ' UTC')));
    }

    /** What the host is told after an invite. */
    public static function hostMessage(string $email, string $result): array
    {
        if ($result === 'sent') {
            return ['success', 'Invitation emailed to ' . $email . '.'];
        }
        if ($result === 'email not set up') {
            return ['warning', 'Invitation created, but it could not be emailed: email isn\'t set up on ONSLO yet. ' . $email . ' can still accept it from Team after signing up with that email.'];
        }

        return ['warning', 'Invitation created, but the email to ' . $email . ' did not go through (' . $result . '). Use Resend email to try again.'];
    }

    public static function baseUrl(): string
    {
        $configured = rtrim(trim((string) Env::get('APP_URL', '')), '/');
        if (preg_match('#\Ahttps?://[^/\s]+#', $configured) === 1) {
            return $configured;
        }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'onsloai.com');
        $host = preg_match('/\A[a-z0-9.-]+(:\d+)?\z/i', $host) === 1 ? $host : 'onsloai.com';
        $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off';

        return ($https ? 'https://' : 'http://') . $host;
    }

    private function hasAccount(string $email): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM users WHERE LOWER(email) = :email');
        $statement->execute(['email' => strtolower($email)]);

        return $statement->fetchColumn() !== false;
    }
}
