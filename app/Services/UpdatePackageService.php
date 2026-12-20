<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Admin → Settings → Updates: upload a .zip of the website, then extract it over the live files.
 * Uploading only stores the zip privately in var/update-package/. Nothing changes until Extract.
 * Extract never touches .env, var/, public/uploads/ or .git, so settings, the database and user files are safe.
 */
final class UpdatePackageService
{
    public const MAX_BYTES = 200 * 1024 * 1024;
    private const PROTECTED_PREFIXES = ['var/', 'public/uploads/', '.git/'];
    private const PROTECTED_FILES = ['.env', '.env.deploy'];

    public function __construct(private readonly string $root)
    {
    }

    public static function available(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /** The smaller of PHP's upload_max_filesize / post_max_size and our own cap, in bytes. */
    public static function uploadLimit(): int
    {
        $limits = [self::MAX_BYTES];
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $bytes = self::iniBytes((string) ini_get($key));
            if ($bytes > 0) {
                $limits[] = $bytes;
            }
        }

        return min($limits);
    }

    /** @return array{name: string, size: int, files: int, uploaded_at: string, prefix: string}|null */
    public function pending(): ?array
    {
        if (!is_file($this->zipPath()) || !is_file($this->metaPath())) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($this->metaPath()), true);

        return is_array($meta) ? [
            'name' => (string) ($meta['name'] ?? 'package.zip'),
            'size' => (int) ($meta['size'] ?? 0),
            'files' => (int) ($meta['files'] ?? 0),
            'uploaded_at' => (string) ($meta['uploaded_at'] ?? ''),
            'prefix' => (string) ($meta['prefix'] ?? ''),
        ] : null;
    }

    /** @param array<string, mixed> $file One entry of $_FILES. */
    public function upload(array $file): array
    {
        if (!self::available()) {
            throw new RuntimeException('This server is missing PHP\'s zip extension. Turn on "zip" in cPanel → Select PHP Version → Extensions.');
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'That zip is larger than the server allows (' . self::formatBytes(self::uploadLimit()) . ').',
                UPLOAD_ERR_NO_FILE => 'Choose a .zip file to upload.',
                UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Try again.',
                default => 'The upload failed (code ' . $error . ').',
            });
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $name = basename((string) ($file['name'] ?? 'package.zip'));
        $size = (int) ($file['size'] ?? 0);
        if (!is_uploaded_file($tmp) || !str_ends_with(strtolower($name), '.zip')) {
            throw new InvalidArgumentException('Upload a .zip file.');
        }
        if ($size > self::MAX_BYTES) {
            throw new InvalidArgumentException('That zip is larger than ' . self::formatBytes(self::MAX_BYTES) . '.');
        }

        $entries = $this->inspect($tmp);
        $this->ensureDirectory();
        if (!move_uploaded_file($tmp, $this->zipPath())) {
            throw new RuntimeException('The zip could not be saved on the server. Check that var/ is writable.');
        }
        $meta = [
            'name' => $name,
            'size' => $size,
            'files' => $entries['files'],
            'uploaded_at' => gmdate('Y-m-d H:i:s'),
            'prefix' => $entries['prefix'],
        ];
        file_put_contents($this->metaPath(), json_encode($meta, JSON_THROW_ON_ERROR));

        return $meta;
    }

    public function discard(): void
    {
        foreach ([$this->zipPath(), $this->metaPath()] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /** Writes the uploaded zip over the live files. @return array{written: int, skipped: list<string>, name: string} */
    public function extract(): array
    {
        $pending = $this->pending();
        if ($pending === null) {
            throw new InvalidArgumentException('Upload a zip first.');
        }
        $zip = new ZipArchive();
        if ($zip->open($this->zipPath()) !== true) {
            throw new RuntimeException('The uploaded zip could not be opened. Upload it again.');
        }

        $written = 0;
        $skipped = [];
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = (string) $zip->getNameIndex($i);
                $relative = $this->relativePath($entry, $pending['prefix']);
                if ($relative === null || str_ends_with($relative, '/')) {
                    continue;
                }
                if ($this->isProtected($relative)) {
                    $skipped[] = $relative;
                    continue;
                }
                $target = $this->root . '/' . $relative;
                $directory = dirname($target);
                if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                    throw new RuntimeException('Could not create the folder for ' . $relative . '.');
                }
                $in = $zip->getStream($entry);
                if ($in === false) {
                    throw new RuntimeException('Could not read ' . $relative . ' from the zip.');
                }
                $temp = $target . '.uploading';
                $out = fopen($temp, 'wb');
                if ($out === false) {
                    fclose($in);
                    throw new RuntimeException('Could not write ' . $relative . '. Check file permissions.');
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                if (!rename($temp, $target)) {
                    @unlink($temp);
                    throw new RuntimeException('Could not replace ' . $relative . '.');
                }
                $written++;
            }
        } finally {
            $zip->close();
        }

        file_put_contents($this->root . '/deploy-info.json', json_encode([
            'commit' => 'zip',
            'message' => 'Uploaded ' . $pending['name'],
            'deployed_at' => gmdate('Y-m-d H:i:s'),
        ], JSON_THROW_ON_ERROR));
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        $this->discard();

        return ['written' => $written, 'skipped' => $skipped, 'name' => $pending['name']];
    }

    /** Checks every path in the zip and finds a single top folder to strip (like "onsloai-main/"). */
    private function inspect(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('That file is not a valid zip.');
        }
        $files = 0;
        $tops = [];
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = str_replace('\\', '/', (string) $zip->getNameIndex($i));
                if ($this->relativePath($entry, '') === null) {
                    throw new InvalidArgumentException('The zip contains an unsafe path: ' . $entry);
                }
                if (str_starts_with($entry, '__MACOSX/')) {
                    continue;
                }
                $tops[explode('/', $entry)[0]] = true;
                if (!str_ends_with($entry, '/')) {
                    $files++;
                }
            }
        } finally {
            $zip->close();
        }
        if ($files === 0) {
            throw new InvalidArgumentException('That zip is empty.');
        }
        $prefix = '';
        if (count($tops) === 1) {
            $top = (string) array_key_first($tops);
            // Strip a wrapping folder, but not when the zip itself is one site folder like "public/".
            if (!in_array($top, ['app', 'public', 'resources', 'database', 'bin', 'scripts', 'vendor'], true)) {
                $prefix = $top . '/';
            }
        }

        return ['files' => $files, 'prefix' => $prefix];
    }

    /** Returns the path relative to the site root, or null when it is unsafe or outside the package prefix. */
    private function relativePath(string $entry, string $prefix): ?string
    {
        $entry = str_replace('\\', '/', $entry);
        if ($entry === '' || str_contains($entry, "\0") || str_starts_with($entry, '/') || preg_match('/\A[A-Za-z]:/', $entry) === 1) {
            return null;
        }
        foreach (explode('/', $entry) as $part) {
            if ($part === '..') {
                return null;
            }
        }
        if (str_starts_with($entry, '__MACOSX/')) {
            return null;
        }
        if ($prefix !== '') {
            if (!str_starts_with($entry, $prefix)) {
                return null;
            }
            $entry = substr($entry, strlen($prefix));
        }

        return $entry === '' ? null : $entry;
    }

    private function isProtected(string $relative): bool
    {
        if (in_array($relative, self::PROTECTED_FILES, true) || str_starts_with($relative, '.env.backup-')) {
            return true;
        }
        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function ensureDirectory(): void
    {
        $directory = dirname($this->zipPath());
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create var/update-package/ on the server.');
        }
    }

    private function zipPath(): string
    {
        return $this->root . '/var/update-package/package.zip';
    }

    private function metaPath(): string
    {
        return $this->root . '/var/update-package/package.json';
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    public static function formatBytes(int $bytes): string
    {
        return $bytes >= 1024 ** 2 ? round($bytes / 1024 ** 2, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
    }
}
