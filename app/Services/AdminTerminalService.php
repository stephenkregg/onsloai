<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * The Admin Terminal. It runs only the website's own commands (the same ones as php bin/console),
 * never arbitrary server commands. Commands that change data need the Admin PIN, and every run is logged.
 */
final class AdminTerminalService
{
    /** command => [needs PIN, description] */
    public const COMMANDS = [
        'help' => [false, 'List the commands you can run here'],
        'status' => [false, 'Show PHP, database, storage, and update status'],
        'migrate' => [true, 'Apply waiting database updates'],
        'storage:check-r2' => [false, 'Check the Cloudflare R2 settings'],
        'storage:test-r2' => [false, 'Test both R2 buckets for real (write, read, list, signed link, copy, delete)'],
        'storage:move-buckets' => [true, 'Copy files from the old R2 bucket to the storage bucket, checking each copy'],
        'storage:copy-to-r2' => [true, 'Copy files into R2 (add --dry-run to only preview, --folders-only for empty folders)'],
        'demo:seed' => [true, 'Add demo users, e.g. demo:seed 100'],
    ];

    public function __construct(private readonly PDO $pdo, private readonly string $root)
    {
    }

    /** @return list<string> */
    public function parse(string $line): array
    {
        $line = trim($line);
        if ($line === '' || strlen($line) > 200) {
            throw new \InvalidArgumentException('Type a command, for example: help');
        }
        $parts = preg_split('/\s+/', $line) ?: [];
        if (($parts[0] ?? '') === 'php' && ($parts[1] ?? '') === 'bin/console') {
            $parts = array_slice($parts, 2);
        }
        foreach ($parts as $part) {
            if (preg_match('/\A[A-Za-z0-9:_\-.]+\z/', $part) !== 1) {
                throw new \InvalidArgumentException('Only letters, numbers, and : _ - . are allowed in commands.');
            }
        }
        if ($parts === [] || !array_key_exists($parts[0], self::COMMANDS)) {
            throw new \InvalidArgumentException('Unknown command "' . ($parts[0] ?? '') . '". Type help to see what you can run.');
        }

        return array_values($parts);
    }

    /** @param list<string> $parts */
    public function needsPin(array $parts): bool
    {
        if ($parts[0] === 'storage:copy-to-r2' && in_array('--dry-run', $parts, true)) {
            return false;
        }

        return self::COMMANDS[$parts[0]][0];
    }

    /**
     * @param list<string> $parts
     * @return array{output: string, code: int}
     */
    public function run(array $parts): array
    {
        if ($parts[0] === 'help') {
            $lines = ['Commands you can run here:'];
            foreach (self::COMMANDS as $name => [$pin, $description]) {
                $lines[] = '  ' . str_pad($name, 20) . $description . ($pin ? '  [PIN]' : '');
            }
            $lines[] = '';
            $lines[] = 'For anything else, use Terminal in cPanel.';

            return ['output' => implode("\n", $lines) . "\n", 'code' => 0];
        }
        if ($parts[0] === 'status') {
            return ['output' => $this->status(), 'code' => 0];
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(600);
        }
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        $in = fopen('php://memory', 'r');
        $commands = require $this->root . '/app/Console/commands.php';
        try {
            $code = (int) $commands(['bin/console', ...$parts], $out, $err, $in, $this->pdo, $this->root);
        } catch (\Throwable $exception) {
            fwrite($err, 'Error: ' . $exception->getMessage() . "\n");
            $code = 1;
        }
        rewind($out);
        rewind($err);
        $output = (string) stream_get_contents($out) . (string) stream_get_contents($err);
        fclose($out);
        fclose($err);
        fclose($in);

        return ['output' => $output === '' ? "(no output)\n" : $output, 'code' => $code];
    }

    private function status(): string
    {
        $pending = (new \App\Database\Migrator($this->pdo))->pending($this->root . '/database/migrations');
        $free = @disk_free_space($this->root);
        $users = (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();

        return implode("\n", [
            'PHP              ' . PHP_VERSION,
            'Database         ' . $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
            'Storage          ' . (\App\Support\Env::get('APP_STORAGE_DRIVER', 'local') ?: 'local'),
            'Database updates ' . ($pending === [] ? 'up to date' : count($pending) . ' waiting (run: migrate)'),
            'Members          ' . $users,
            'Server disk free ' . ($free === false ? 'unknown' : round($free / 1073741824, 1) . ' GB'),
            'Server time UTC  ' . gmdate('Y-m-d H:i:s'),
        ]) . "\n";
    }
}
