<?php

declare(strict_types=1);

// Admin accounts are paid accounts that can host a team: puts every admin on the hidden "admin" plan
// (100 GB of storage, up to 15 Team Members, no charge). Admins made before this existed may be on Free.
return static function (PDO $pdo): void {
    (new App\Services\AdminAccountService($pdo))->ensureAllAdmins();
};
