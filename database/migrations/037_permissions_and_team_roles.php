<?php

declare(strict_types=1);

// Central permissions and team management.
// - team_members gains a team role (manager / member / viewer) and a status (active / suspended).
//   Every existing member stays an active "member", so nobody's access changes.
// - user_roles holds platform roles such as "developer" (Authorized Developers).
//   Everyone who already uses ONSLO Developer or owns an AppZone app is granted it, so nobody loses access.
// - team_activity records what happens on a team.
// Rollback: see docs/identity-rollback.md.
return static function (PDO $pdo): void {
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $id = match ($driver) {
        'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'BIGSERIAL PRIMARY KEY',
        default => throw new RuntimeException('The configured database driver does not support team roles.'),
    };
    $ref = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
    $time = $driver === 'sqlite' ? 'TEXT' : ($driver === 'mysql' ? 'DATETIME' : 'TIMESTAMP');
    $text = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(255)';
    $short = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(20)';
    $users = $driver === 'mysql' ? '' : ' REFERENCES users(id) ON DELETE CASCADE';
    $usersNull = $driver === 'mysql' ? '' : ' REFERENCES users(id) ON DELETE SET NULL';
    $teams = $driver === 'mysql' ? '' : ' REFERENCES teams(id) ON DELETE CASCADE';
    $rolesFk = $driver === 'mysql' ? ', CONSTRAINT user_roles_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE' : '';
    $activityFk = $driver === 'mysql' ? ', CONSTRAINT team_activity_team_fk FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE' : '';

    $statements = [
        "ALTER TABLE team_members ADD COLUMN member_role {$short} NOT NULL DEFAULT 'member'",
        "ALTER TABLE team_members ADD COLUMN status {$short} NOT NULL DEFAULT 'active'",
        "ALTER TABLE team_members ADD COLUMN suspended_at {$time} NULL",
        "CREATE TABLE user_roles (
            user_id {$ref} NOT NULL{$users},
            role_key {$short} NOT NULL,
            granted_by {$ref} NULL,
            created_at {$time} NOT NULL,
            PRIMARY KEY (user_id, role_key){$rolesFk}
        )",
        "CREATE TABLE team_activity (
            id {$id},
            team_id {$ref} NOT NULL{$teams},
            actor_user_id {$ref} NULL{$usersNull},
            action {$text} NOT NULL,
            target_user_id {$ref} NULL{$usersNull},
            detail {$text} NOT NULL,
            created_at {$time} NOT NULL{$activityFk}
        )",
        'CREATE INDEX team_activity_team ON team_activity (team_id, created_at)',
    ];
    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    $now = gmdate('Y-m-d H:i:s');
    $developers = $pdo->query(
        "SELECT DISTINCT x.user_id FROM appzone_installs x JOIN appzone_items i ON i.id = x.app_id WHERE i.launch_url = '/developer'
         UNION SELECT DISTINCT owner_user_id FROM appzone_items WHERE owner_user_id IS NOT NULL"
    )->fetchAll(PDO::FETCH_COLUMN);
    $grant = $pdo->prepare('INSERT INTO user_roles (user_id, role_key, granted_by, created_at) VALUES (:user_id, :role, NULL, :now)');
    foreach (array_unique(array_map('intval', $developers)) as $userId) {
        $grant->execute(['user_id' => $userId, 'role' => 'developer', 'now' => $now]);
    }
};
