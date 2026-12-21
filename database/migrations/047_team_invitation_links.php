<?php

declare(strict_types=1);

// Secure email invitation links for Team Members.
// - team_invitations (pending invites) gains a SHA-256 token hash (the raw token is only ever in the email),
//   a 7-day expiry, and resend bookkeeping. Existing pending invites get a fresh 7-day window and no link;
//   the Host can press Resend to email them a link, and they can still be accepted from Team.
// - team_invitation_acceptances keeps a permanent record of every accepted invite (and its token hash),
//   so a used link is recognised as "already accepted" rather than "invalid".
// Rollback: DROP TABLE team_invitation_acceptances; then drop the four new team_invitations columns
// (token_hash, expires_at, last_sent_at, send_count) and the index team_invitations_token.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $id = match ($driver) {
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
        default => throw new RuntimeException('The configured database driver does not support team invitation links.'),
    };
    $ref = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
    $time = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'DATETIME' : 'TIMESTAMP');
    $hash = $driver === 'sqlite' ? 'TEXT' : 'CHAR(64)';
    $email = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(255)';
    $teams = $driver === 'mysql' ? '' : ' REFERENCES teams(id) ON DELETE CASCADE';
    $usersNull = $driver === 'mysql' ? '' : ' REFERENCES users(id) ON DELETE SET NULL';
    $mysqlFk = $driver === 'mysql'
        ? ', CONSTRAINT team_invitation_acceptances_team_fk FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE'
        : '';
    $engine = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    $pdo->exec("ALTER TABLE team_invitations ADD COLUMN token_hash {$hash} NULL");
    $pdo->exec("ALTER TABLE team_invitations ADD COLUMN expires_at {$time} NULL");
    $pdo->exec("ALTER TABLE team_invitations ADD COLUMN last_sent_at {$time} NULL");
    $pdo->exec('ALTER TABLE team_invitations ADD COLUMN send_count INTEGER NOT NULL DEFAULT 0');
    $pdo->exec('CREATE UNIQUE INDEX team_invitations_token ON team_invitations (token_hash)');
    $pdo->prepare('UPDATE team_invitations SET expires_at = :expires WHERE expires_at IS NULL')
        ->execute(['expires' => gmdate('Y-m-d H:i:s', time() + 7 * 86400)]);

    $pdo->exec("CREATE TABLE team_invitation_acceptances (
        id {$id},
        team_id {$ref} NOT NULL{$teams},
        email {$email} NOT NULL,
        invited_by {$ref} NULL{$usersNull},
        accepted_by {$ref} NULL{$usersNull},
        token_hash {$hash} NULL,
        invited_at {$time} NOT NULL,
        accepted_at {$time} NOT NULL{$mysqlFk}
    ){$engine}");
    $pdo->exec('CREATE INDEX team_invitation_acceptances_team ON team_invitation_acceptances (team_id, accepted_at)');
    $pdo->exec('CREATE INDEX team_invitation_acceptances_token ON team_invitation_acceptances (token_hash)');
};
