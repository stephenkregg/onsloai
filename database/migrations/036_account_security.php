<?php

declare(strict_types=1);

// Account security: email verification, password reset links, active sessions,
// optional two-factor sign-in, rate limits and a security event log.
// Existing members count as verified (email_verified_at = created_at), so nobody is locked out.
// Rollback: see docs/identity-rollback.md.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $id = match ($driver) {
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
        default => throw new RuntimeException('The configured database driver does not support account security.'),
    };
    $userRef = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
    $time = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'DATETIME' : 'TIMESTAMP');
    $text = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(255)';
    $long = 'TEXT';
    $fk = static fn (string $name, string $column, string $onDelete = 'CASCADE'): string => $driver === 'mysql'
        ? ", CONSTRAINT {$name} FOREIGN KEY ({$column}) REFERENCES users(id) ON DELETE {$onDelete}"
        : '';
    $ref = static fn (string $onDelete = 'CASCADE'): string => $driver === 'mysql' ? '' : " REFERENCES users(id) ON DELETE {$onDelete}";

    $refCascade = $ref();
    $refSetNull = $ref('SET NULL');
    $fkTokens = $fk('account_tokens_user_fk', 'user_id');
    $fkSessions = $fk('user_sessions_user_fk', 'user_id');
    $fkEvents = $fk('security_events_user_fk', 'user_id', 'SET NULL');

    $statements = [
        "ALTER TABLE users ADD COLUMN email_verified_at {$time} NULL",
        "ALTER TABLE users ADD COLUMN password_changed_at {$time} NULL",
        "ALTER TABLE users ADD COLUMN two_factor_secret {$long} NULL",
        "ALTER TABLE users ADD COLUMN two_factor_enabled_at {$time} NULL",
        "ALTER TABLE users ADD COLUMN two_factor_recovery_codes {$long} NULL",
        "ALTER TABLE users ADD COLUMN two_factor_last_step BIGINT NULL",
        'UPDATE users SET email_verified_at = created_at',
        "CREATE TABLE account_tokens (
            id {$id},
            user_id {$userRef} NOT NULL{$refCascade},
            purpose {$text} NOT NULL,
            token_hash {$text} NOT NULL UNIQUE,
            email {$text} NULL,
            expires_at {$time} NOT NULL,
            created_at {$time} NOT NULL{$fkTokens}
        )",
        'CREATE INDEX account_tokens_user ON account_tokens (user_id, purpose)',
        "CREATE TABLE user_sessions (
            id {$id},
            user_id {$userRef} NOT NULL{$refCascade},
            session_hash {$text} NOT NULL UNIQUE,
            ip_hash {$text} NOT NULL,
            user_agent {$text} NOT NULL,
            created_at {$time} NOT NULL,
            last_seen_at {$time} NOT NULL,
            revoked_at {$time} NULL{$fkSessions}
        )",
        'CREATE INDEX user_sessions_user ON user_sessions (user_id, revoked_at)',
        "CREATE TABLE rate_limit_hits (
            id {$id},
            bucket {$text} NOT NULL,
            hit_at {$time} NOT NULL
        )",
        'CREATE INDEX rate_limit_hits_bucket ON rate_limit_hits (bucket, hit_at)',
        "CREATE TABLE security_events (
            id {$id},
            user_id {$userRef} NULL{$refSetNull},
            event_type {$text} NOT NULL,
            detail {$text} NOT NULL,
            ip_hash {$text} NOT NULL,
            user_agent {$text} NOT NULL,
            created_at {$time} NOT NULL{$fkEvents}
        )",
        'CREATE INDEX security_events_user ON security_events (user_id, created_at)',
        'CREATE INDEX security_events_time ON security_events (created_at)',
    ];

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
};
