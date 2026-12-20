<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Files members attach in the Assistant (images, videos, camera photos, documents) and
 * pictures the Assistant creates. Kept privately in var/assistant/<user>/; only the owner,
 * or someone with that answer's share link, can open them.
 */
final class AssistantAttachmentService
{
    public const MAX_FILES = 4;
    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    private const VIDEO_TYPES = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'];
    private const TEXT_EXTENSIONS = ['txt', 'md', 'csv', 'json', 'html', 'htm', 'xml', 'js', 'ts', 'php', 'py', 'css', 'sql', 'yml', 'yaml', 'log'];
    private const LIMITS = ['image' => 5 * 1048576, 'pdf' => 20 * 1048576, 'document' => 10 * 1048576, 'video' => 50 * 1048576];

    public function __construct(private readonly PDO $pdo, private readonly string $root)
    {
    }

    /**
     * Checks and keeps one uploaded file. Returns the saved row.
     * @param array{name: string, tmp_name: string, size: int, error: int} $upload
     */
    public function store(int $userId, array $upload): array
    {
        if ($upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
            throw new InvalidArgumentException($upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['error'] === UPLOAD_ERR_FORM_SIZE
                ? $upload['name'] . ' is too large.'
                : $upload['name'] . ' could not be uploaded.');
        }

        return $this->keep($userId, $upload['tmp_name'], $upload['name']);
    }

    /** Same as store() for a file already on the server (tests and generated pictures). */
    public function keep(int $userId, string $path, string $name, string $kind = 'upload', ?string $prompt = null): array
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '', $name) ?? '') ?: 'file';
        $name = mb_substr($name, 0, 120);
        $mime = FileContentValidator::detect($path) ?? 'application/octet-stream';
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $category = $this->category($mime, $extension);
        if ($category === null) {
            throw new InvalidArgumentException($name . ' is not a supported file. Attach images, videos, PDFs, Word documents or text files.');
        }
        $problem = FileContentValidator::problem($path, $name);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
        clearstatcache(true, $path);
        $bytes = (int) filesize($path);
        if ($bytes <= 0 || $bytes > self::LIMITS[$category]) {
            throw new InvalidArgumentException($name . ' must be ' . (self::LIMITS[$category] / 1048576) . ' MB or smaller.');
        }
        $directory = $this->root . '/var/assistant/' . $userId;
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Attachments cannot be saved right now.');
        }
        $stored = bin2hex(random_bytes(16)) . '.' . ($extension !== '' ? preg_replace('/[^a-z0-9]/', '', $extension) : 'bin');
        if (!copy($path, $directory . '/' . $stored)) {
            throw new RuntimeException('Attachments cannot be saved right now.');
        }
        $this->pdo->prepare(
            'INSERT INTO ai_attachments (user_id, kind, file_name, mime, bytes, path, prompt, created_at)
             VALUES (:user_id, :kind, :file_name, :mime, :bytes, :path, :prompt, :created_at)'
        )->execute([
            'user_id' => $userId, 'kind' => $kind === 'generated' ? 'generated' : $category, 'file_name' => $name, 'mime' => $mime,
            'bytes' => $bytes, 'path' => $userId . '/' . $stored, 'prompt' => $prompt !== null ? mb_substr($prompt, 0, 250) : null,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return $this->find((int) $this->pdo->lastInsertId()) ?? throw new RuntimeException('Attachments cannot be saved right now.');
    }

    private function category(string $mime, string $extension): ?string
    {
        return match (true) {
            isset(self::IMAGE_TYPES[$mime]) => 'image',
            isset(self::VIDEO_TYPES[$mime]) => 'video',
            $mime === 'application/pdf' => 'pdf',
            $extension === 'docx' && in_array($mime, ['application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true) => 'document',
            in_array($extension, self::TEXT_EXTENSIONS, true) && (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml', 'application/javascript', 'application/x-empty'], true)) => 'document',
            default => null,
        };
    }

    public function find(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ai_attachments WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function attachTo(array $ids, int $userId, int $conversationId, int $messageId): void
    {
        $update = $this->pdo->prepare(
            'UPDATE ai_attachments SET conversation_id = :conversation_id, message_id = :message_id WHERE id = :id AND user_id = :user_id'
        );
        foreach ($ids as $id) {
            $update->execute(['conversation_id' => $conversationId, 'message_id' => $messageId, 'id' => $id, 'user_id' => $userId]);
        }
    }

    /** @return array<int, list<array<string, mixed>>> message id => attachments */
    public function forMessages(array $messageIds): array
    {
        $messageIds = array_values(array_filter(array_map('intval', $messageIds)));
        if ($messageIds === []) {
            return [];
        }
        try {
            $statement = $this->pdo->query('SELECT * FROM ai_attachments WHERE message_id IN (' . implode(',', $messageIds) . ') ORDER BY id');
            $grouped = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $grouped[(int) $row['message_id']][] = $row;
            }

            return $grouped;
        } catch (\Throwable) {
            return [];
        }
    }

    public function absolutePath(array $attachment): string
    {
        $path = realpath($this->root . '/var/assistant/' . $attachment['path']);
        $base = realpath($this->root . '/var/assistant');
        if ($path === false || $base === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('That file is no longer available.');
        }

        return $path;
    }

    /**
     * What the AI is sent for the attachments: images and PDFs as they are, documents as text,
     * and a note for videos (the AI cannot watch them).
     * @return array{blocks: list<array<string, mixed>>, notes: list<string>, tokens: int}
     */
    public function forClaude(array $attachments): array
    {
        $blocks = [];
        $notes = [];
        $tokens = 0;
        foreach ($attachments as $attachment) {
            $path = $this->absolutePath($attachment);
            switch ($attachment['kind']) {
                case 'image':
                    $blocks[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $attachment['mime'], 'data' => base64_encode((string) file_get_contents($path))]];
                    $tokens += 1600;
                    break;
                case 'pdf':
                    $blocks[] = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode((string) file_get_contents($path))], 'title' => $attachment['file_name']];
                    $tokens += (int) min(100000, $attachment['bytes'] / 3);
                    break;
                case 'document':
                    $text = mb_substr($this->documentText($path, $attachment['file_name']), 0, 60000);
                    $blocks[] = ['type' => 'text', 'text' => "Attached file \"{$attachment['file_name']}\":\n\n" . $text];
                    $tokens += (int) (mb_strlen($text) / 3);
                    break;
                case 'video':
                    $notes[] = 'The member attached a video, "' . $attachment['file_name'] . '" (' . round($attachment['bytes'] / 1048576, 1) . ' MB). You cannot watch videos; say so briefly and help from what they wrote.';
                    break;
            }
        }

        return ['blocks' => $blocks, 'notes' => $notes, 'tokens' => $tokens];
    }

    private function documentText(string $path, string $name): string
    {
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'docx') {
            $zip = new \ZipArchive();
            if ($zip->open($path) !== true) {
                return '(This Word document could not be opened.)';
            }
            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();
            $xml = preg_replace('/<\/w:p>/', "\n", $xml) ?? $xml;
            $xml = preg_replace('/<w:tab\/>/', "\t", $xml) ?? $xml;

            return trim(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8'));
        }
        $text = (string) file_get_contents($path, false, null, 0, 400000);

        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
    }
}
