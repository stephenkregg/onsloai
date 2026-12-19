<?php

declare(strict_types=1);

namespace App\Database;

use App\Support\Env;
use PDO;
use RuntimeException;

final class Connection
{
    public static function connect(): PDO
    {
        $keys = ['DB_CONNECTION', 'DB_DATABASE', 'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD', 'DB_SSLMODE'];
        $config = [];
        foreach ($keys as $key) {
            $value = Env::get($key);
            if ($value !== null) {
                $config[$key] = $value;
            }
        }

        return self::connectTo($config, dirname(__DIR__, 2));
    }

    /**
     * Opens a database from explicit settings (DB_* keys as in .env). A relative SQLite path is
     * resolved against $root, the site folder those settings belong to.
     *
     * @param array<string, string> $config
     */
    public static function connectTo(array $config, string $root): PDO
    {
        $get = static fn (string $key, ?string $default = null): ?string => isset($config[$key]) && $config[$key] !== '' ? $config[$key] : $default;
        $driver = strtolower(trim((string) $get('DB_CONNECTION', 'sqlite')));
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if ($driver === 'sqlite') {
            $database = (string) $get('DB_DATABASE', 'var/garwin.sqlite');
            $path = self::sqlitePath($database, $root);
            $directory = dirname($path);

            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException('Unable to create the SQLite database directory.');
            }

            $pdo = new PDO('sqlite:' . $path, options: $options);
            $pdo->exec('PRAGMA foreign_keys = ON');

            return $pdo;
        }

        if (!in_array($driver, ['mysql', 'pgsql'], true)) {
            throw new RuntimeException('Unsupported DB_CONNECTION. Use sqlite, mysql, or pgsql.');
        }

        $host = $get('DB_HOST', '127.0.0.1');
        $port = $get('DB_PORT', $driver === 'pgsql' ? '5432' : '3306');
        $database = $get('DB_DATABASE');
        $username = $get('DB_USERNAME');
        $password = $config['DB_PASSWORD'] ?? '';

        if ($database === null || $username === null) {
            throw new RuntimeException('DB_DATABASE and DB_USERNAME must be configured for the selected database.');
        }

        if ($driver === 'pgsql') {
            $sslMode = $get('DB_SSLMODE', 'require');
            if (!in_array($sslMode, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
                throw new RuntimeException('DB_SSLMODE must be a supported PostgreSQL SSL mode.');
            }

            return new PDO(
                "pgsql:host={$host};port={$port};dbname={$database};sslmode={$sslMode}",
                $username,
                $password,
                $options
            );
        }

        return new PDO(
            "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
            $username,
            $password,
            $options
        );
    }

    public static function sqlitePath(string $database, string $root): string
    {
        return str_starts_with($database, DIRECTORY_SEPARATOR) ? $database : rtrim($root, '/') . '/' . $database;
    }
}
