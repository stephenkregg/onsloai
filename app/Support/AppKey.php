<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * The encryption key for saved API keys. If the server has no valid APP_KEY, one is
 * created and written into .env automatically (after a private backup of .env), so
 * nobody has to set it by hand. A valid key is never replaced.
 */
final class AppKey
{
    public static function isValid(?string $value): bool
    {
        if ($value === null || !str_starts_with($value, 'base64:')) {
            return false;
        }
        $key = base64_decode(substr($value, 7), true);

        return is_string($key) && strlen($key) === 32;
    }

    /** Makes sure a valid APP_KEY exists. Returns false (never throws) if .env can't be written. */
    public static function ensure(string $projectRoot): bool
    {
        if (self::isValid(Env::get('APP_KEY'))) {
            return true;
        }
        try {
            self::write($projectRoot, 'base64:' . base64_encode(random_bytes(32)));
        } catch (RuntimeException) {
            return false;
        }

        return self::isValid(Env::get('APP_KEY'));
    }

    /** @throws RuntimeException when .env can't be backed up or written */
    public static function write(string $projectRoot, string $value): void
    {
        $path = $projectRoot . '/.env';
        $exists = is_file($path);
        if ($exists ? !is_writable($path) : !is_writable($projectRoot)) {
            throw new RuntimeException('The .env file is not writable by the website. Add the APP_KEY by hand (see the steps).');
        }
        $current = $exists ? file_get_contents($path) : '';
        if ($current === false) {
            throw new RuntimeException('Could not read the .env file. Check its permissions in cPanel File Manager.');
        }
        if ($exists) {
            $backup = $projectRoot . '/.env.backup-' . gmdate('Ymd-His');
            if (!copy($path, $backup)) {
                throw new RuntimeException('Could not back up .env before changing it, so nothing was changed.');
            }
            @chmod($backup, 0600);
        }
        $line = 'APP_KEY=' . $value;
        $pattern = '/^\s*(?:export\s+)?APP_KEY\s*=.*$/m';
        $updated = preg_match($pattern, $current) === 1
            ? (string) preg_replace($pattern, $line, $current, 1)
            : rtrim($current, "\r\n") . ($current === '' ? '' : "\n") . $line . "\n";
        if (file_put_contents($path, $updated, LOCK_EX) === false) {
            throw new RuntimeException('The .env file is not writable by the website. Add the APP_KEY by hand (see the steps).');
        }
        @chmod($path, 0600);
        putenv($line);
        $_ENV['APP_KEY'] = $value;
    }
}
