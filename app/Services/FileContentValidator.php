<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Looks at what an uploaded file really contains, not just its extension.
 * Refuses programs (Windows, Linux and Mac executables) and files whose content
 * does not match their extension (for example a program renamed photo.jpg).
 */
final class FileContentValidator
{
    private const BLOCKED_EXTENSIONS = ['exe', 'msi', 'scr', 'com', 'bat', 'cmd', 'dll', 'vbs', 'vbe', 'ps1', 'jar', 'apk', 'pif', 'cpl'];
    private const EXECUTABLE_TYPES = [
        'application/x-dosexec', 'application/x-msdownload', 'application/vnd.microsoft.portable-executable',
        'application/x-executable', 'application/x-pie-executable', 'application/x-sharedlib',
        'application/x-mach-binary', 'application/x-mach-o-executable',
    ];
    /** Extension → what the content must be. */
    private const EXPECTED = [
        'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image', 'gif' => 'image', 'webp' => 'image', 'bmp' => 'image',
        'mp3' => 'audio', 'wav' => 'audio', 'ogg' => 'media', 'oga' => 'media', 'm4a' => 'media', 'flac' => 'audio',
        'mp4' => 'media', 'm4v' => 'media', 'webm' => 'media', 'mov' => 'media', 'ogv' => 'media',
        'pdf' => 'pdf', 'zip' => 'zip', 'app' => 'zip',
        'docx' => 'zip', 'xlsx' => 'zip', 'pptx' => 'zip',
    ];

    /** Returns null when the file is fine, otherwise a message for the member. */
    public static function problem(string $path, string $fileName): ?string
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (in_array($extension, self::BLOCKED_EXTENSIONS, true)) {
            return 'Programs and scripts (.' . $extension . ') cannot be stored.';
        }
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            return null;
        }
        $detected = self::detect($path);
        if ($detected === null) {
            return null;
        }
        if (in_array($detected, self::EXECUTABLE_TYPES, true)) {
            return 'This file is a program, which cannot be stored.';
        }
        $expected = self::EXPECTED[$extension] ?? null;
        if ($expected === null || $detected === 'application/octet-stream') {
            return null;
        }
        $major = strstr($detected, '/', true);
        $matches = match ($expected) {
            'image' => $major === 'image',
            'audio' => $major === 'audio' || $detected === 'application/ogg',
            'media' => in_array($major, ['audio', 'video'], true) || $detected === 'application/ogg',
            'pdf' => $detected === 'application/pdf',
            'zip' => in_array($detected, ['application/zip', 'application/x-zip-compressed'], true)
                || str_starts_with($detected, 'application/vnd.openxmlformats'),
            default => true,
        };

        return $matches ? null : 'The contents of ' . $fileName . ' do not match its .' . $extension . ' extension.';
    }

    public static function detect(string $path): ?string
    {
        if (!class_exists(\finfo::class)) {
            return null;
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($type) && $type !== '' ? strtolower($type) : null;
    }
}
