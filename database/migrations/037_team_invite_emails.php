<?php

declare(strict_types=1);

// Team invitations are emailed: remember when each one was last emailed and what happened.
return static function (PDO $pdo): void {
    $pdo->exec('ALTER TABLE team_invitations ADD COLUMN emailed_at TIMESTAMP NULL');
    $pdo->exec('ALTER TABLE team_invitations ADD COLUMN email_status VARCHAR(120) NULL');
};
