<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

App\Support\Env::load(__DIR__ . '/.env');
// Written by the GitHub deploy from repository secrets; .env values win.
App\Support\Env::load(__DIR__ . '/.env.deploy');
// Creates APP_KEY in .env automatically if the server doesn't have a valid one yet.
App\Support\AppKey::ensure(__DIR__);

function app_db(): PDO
{
    static $connection;

    if (!$connection instanceof PDO) {
        $connection = App\Database\Connection::connect();
    }

    return $connection;
}
