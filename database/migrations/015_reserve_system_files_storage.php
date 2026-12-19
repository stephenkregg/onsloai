<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec(
        'UPDATE storage_accounts
         SET used_bytes = CASE
             WHEN used_bytes + 161061274 > quota_bytes THEN quota_bytes
             ELSE used_bytes + 161061274
         END,
         updated_at = CURRENT_TIMESTAMP'
    );
};
