<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Website builder: the admin-only Assistant mode that edits ONSLO's own code.
 * It reads the repository on GitHub and drafts changes here; nothing reaches the live site
 * until the admin saves the draft to a claude/ branch (with their PIN) and presses Receive Claude.
 * Secrets, server settings, the deploy workflow and uploaded data are off limits.
 */
final class BuilderToolbox implements AssistantTools
{
    /** Folders and files the builder may change. */
    public const WRITABLE = ['app/', 'resources/', 'public/assets/', 'public/index.php', 'database/migrations/', 'tests/', 'docs/', 'scripts/', 'bin/', 'bootstrap.php', 'composer.json', 'package.json', '.env.example', 'README.md'];
    /** Never readable or writable. */
    private const BLOCKED = ['.env', '.github/', 'var/', 'vendor/', 'node_modules/', 'public/uploads/', '.git/'];
    private const MAX_FILE = 400000;

    public function __construct(private readonly PDO $pdo, private readonly GitHubRepoClient $repo, private readonly int $adminId, private readonly string $draftKey)
    {
        if (preg_match('/\A[a-z0-9-]{4,60}\z/', $draftKey) !== 1) {
            throw new InvalidArgumentException('Invalid draft.');
        }
    }

    /** What the builder AI is told about ONSLO's code. */
    public static function instructions(): string
    {
        return <<<'TXT'
You are the ONSLO website builder, working for the site's administrator. You change ONSLO's own code with the repo_* tools.
How your changes go live: you only draft them. The admin reviews the drafted files under your answer, saves them to a GitHub branch with their PIN, then presses Receive Claude. So never say a change is live; say it is ready to review.

About the code (stephenkregg/onsloai, branch main):
- Custom PHP 8.2 MVC, not Laravel. Routes are in public/index.php ($router->get/post). Controllers in app/Http/Controllers, services in app/Services, views in resources/views (render('folder/view', [...]) wraps them in resources/views/layout.php). Helpers: e() to escape HTML, icon_svg(), icon_tile(), redirect(), set_flash_message(), current_user(), app_db() (PDO).
- Database changes are new files database/migrations/NNN_name.php returning a closure (PDO $pdo) that works on sqlite, mysql and pgsql (see existing ones). Never edit old migrations. Code must keep working before the admin presses Fix (catch PDOException where a new table is read).
- Every form needs <input type="hidden" name="_token" value="<?= e($csrfToken) ?>"> and controllers check Csrf::isValid.
- Strict Content Security Policy: no inline <script> or style="" attributes, no external scripts or images. Put JavaScript in public/assets/js/*.js and CSS in public/assets/css/app.css.
- Dark mode: public/assets/css/dark.css is generated from app.css. You cannot run the generator, so when you add colours in app.css, also add matching rules at the end of dark.css under [data-theme="dark"].
- Tests live in tests/run.php; add checks there for new behaviour when you can.
- Members see plain, friendly wording; admins see Admin pages.

How to work: look before you change. List and read the files involved, then make small, focused edits with repo_edit_file (copy old_text exactly from what you read). Use repo_write_file for new files. Keep existing features working. When done, summarise what you changed, file by file, and anything the admin must do (for example press Fix for a database update, or add a .env setting).
You cannot read or change .env, the deploy workflow (.github), server data (var/), vendor/ or uploads, and you cannot run commands.
TXT;
    }

    public function definitions(): array
    {
        $path = ['type' => 'string', 'description' => 'Path from the repository root, e.g. resources/views/layout.php'];

        return [
            ['name' => 'repo_list_files', 'description' => 'List files in the ONSLO repository (main branch) under a folder.', 'input_schema' => ['type' => 'object', 'properties' => ['folder' => ['type' => 'string', 'description' => 'e.g. app/Services; empty for everything']]]],
            ['name' => 'repo_search', 'description' => 'Find files on main that contain some words (GitHub code search).', 'input_schema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']]],
            ['name' => 'repo_read_file', 'description' => 'Read a file, including any change already drafted in this chat. Returns numbered lines; use start_line/end_line for big files.', 'input_schema' => ['type' => 'object', 'properties' => ['path' => $path, 'start_line' => ['type' => 'integer'], 'end_line' => ['type' => 'integer']], 'required' => ['path']]],
            ['name' => 'repo_edit_file', 'description' => 'Replace one exact piece of text in a file (it must appear exactly once). Best for small changes.', 'input_schema' => ['type' => 'object', 'properties' => ['path' => $path, 'old_text' => ['type' => 'string'], 'new_text' => ['type' => 'string']], 'required' => ['path', 'old_text', 'new_text']]],
            ['name' => 'repo_write_file', 'description' => 'Create a new file or replace a whole file with new text.', 'input_schema' => ['type' => 'object', 'properties' => ['path' => $path, 'content' => ['type' => 'string']], 'required' => ['path', 'content']]],
            ['name' => 'repo_delete_file', 'description' => 'Delete a file.', 'input_schema' => ['type' => 'object', 'properties' => ['path' => $path], 'required' => ['path']]],
            ['name' => 'repo_draft_status', 'description' => 'List the files changed so far in this chat.', 'input_schema' => ['type' => 'object', 'properties' => new \stdClass()]],
        ];
    }

    public function pendingActions(): array
    {
        return [];
    }

    public function run(string $name, array $input): string
    {
        try {
            $result = match ($name) {
                'repo_list_files' => $this->listFiles((string) ($input['folder'] ?? '')),
                'repo_search' => ['files' => array_values(array_filter($this->repo->search((string) ($input['text'] ?? '')), fn (string $p): bool => $this->readable($p)))],
                'repo_read_file' => $this->readFile((string) ($input['path'] ?? ''), (int) ($input['start_line'] ?? 1), (int) ($input['end_line'] ?? 0)),
                'repo_edit_file' => $this->editFile((string) ($input['path'] ?? ''), (string) ($input['old_text'] ?? ''), (string) ($input['new_text'] ?? '')),
                'repo_write_file' => $this->writeFile((string) ($input['path'] ?? ''), (string) ($input['content'] ?? '')),
                'repo_delete_file' => $this->deleteFile((string) ($input['path'] ?? '')),
                'repo_draft_status' => ['changed' => array_map(static fn (array $d): string => ((int) $d['is_delete'] === 1 ? 'deleted ' : ($d['original'] === null ? 'new ' : 'changed ')) . $d['path'], $this->drafts())],
                default => throw new InvalidArgumentException('That action is not available in the website builder.'),
            };

            return json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException|RuntimeException|\JsonException $exception) {
            return json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE) ?: '{"error":"failed"}';
        }
    }

    // ---- paths ----------------------------------------------------------------------------

    private function clean(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path), '/ ');
        if ($path === '' || strlen($path) > 250 || str_contains($path, '..') || str_contains($path, '//') || preg_match('#\A[A-Za-z0-9._/@+ -]+\z#', $path) !== 1) {
            throw new InvalidArgumentException('That path is not allowed.');
        }

        return $path;
    }

    public function readable(string $path): bool
    {
        foreach (self::BLOCKED as $blocked) {
            if ($path === rtrim($blocked, '/') || str_starts_with($path, $blocked) || str_starts_with(basename($path), '.env') && $path !== '.env.example') {
                return false;
            }
        }

        return true;
    }

    public function writable(string $path): bool
    {
        if (!$this->readable($path)) {
            return false;
        }
        foreach (self::WRITABLE as $allowed) {
            if ($path === $allowed || (str_ends_with($allowed, '/') && str_starts_with($path, $allowed))) {
                return true;
            }
        }

        return false;
    }

    // ---- reading --------------------------------------------------------------------------

    private function listFiles(string $folder): array
    {
        $folder = trim($folder, '/ ');
        $files = [];
        foreach ($this->repo->tree() as $file) {
            if (($folder === '' || str_starts_with($file['path'], $folder . '/')) && $this->readable($file['path'])) {
                $files[] = $file['path'] . ' (' . $file['size'] . ' bytes)';
            }
        }

        return ['files' => array_slice($files, 0, 600), 'more' => max(0, count($files) - 600)];
    }

    /** Current text: the draft if there is one, otherwise main. */
    private function current(string $path): ?string
    {
        $draft = $this->draft($path);
        if ($draft !== null) {
            return (int) $draft['is_delete'] === 1 ? null : (string) $draft['content'];
        }

        return $this->repo->read($path);
    }

    private function readFile(string $path, int $start, int $end): array
    {
        $path = $this->clean($path);
        if (!$this->readable($path)) {
            throw new InvalidArgumentException('That file is private (secrets, server settings or uploads).');
        }
        $text = $this->current($path);
        if ($text === null) {
            throw new InvalidArgumentException('There is no file at ' . $path . '.');
        }
        $lines = explode("\n", $text);
        $start = max(1, $start);
        $end = $end > 0 ? min(count($lines), $end) : min(count($lines), $start + 599);
        $numbered = [];
        for ($i = $start; $i <= $end; $i++) {
            $numbered[] = $i . "\t" . $lines[$i - 1];
        }

        return ['path' => $path, 'lines' => count($lines), 'showing' => $start . '-' . $end, 'text' => implode("\n", $numbered)];
    }

    // ---- drafting -------------------------------------------------------------------------

    private function writeFile(string $path, string $content): array
    {
        $path = $this->clean($path);
        $this->assertWritable($path);
        if (strlen($content) > self::MAX_FILE) {
            throw new InvalidArgumentException('Files can be up to 400 KB.');
        }
        $this->saveDraft($path, $content, false);

        return ['drafted' => $path, 'note' => 'Saved in this chat only. The admin reviews and saves it to GitHub.'];
    }

    private function editFile(string $path, string $old, string $new): array
    {
        $path = $this->clean($path);
        $this->assertWritable($path);
        $text = $this->current($path);
        if ($text === null) {
            throw new InvalidArgumentException('There is no file at ' . $path . '. Use repo_write_file to create it.');
        }
        if ($old === '') {
            throw new InvalidArgumentException('old_text cannot be empty.');
        }
        $count = substr_count($text, $old);
        if ($count !== 1) {
            throw new InvalidArgumentException($count === 0 ? 'old_text was not found. Read the file again and copy the text exactly.' : 'old_text appears ' . $count . ' times; include more surrounding lines so it is unique.');
        }
        $this->saveDraft($path, str_replace($old, $new, $text), false);

        return ['drafted' => $path];
    }

    private function deleteFile(string $path): array
    {
        $path = $this->clean($path);
        $this->assertWritable($path);
        if ($this->current($path) === null) {
            throw new InvalidArgumentException('There is no file at ' . $path . '.');
        }
        $this->saveDraft($path, null, true);

        return ['drafted' => 'delete ' . $path];
    }

    private function assertWritable(string $path): void
    {
        if (!$this->writable($path)) {
            throw new InvalidArgumentException('The builder cannot change ' . $path . '. It can change: ' . implode(', ', self::WRITABLE) . '. Secrets (.env), the deploy workflow, server data and uploads are off limits.');
        }
    }

    private function draft(string $path): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ai_builder_drafts WHERE draft_key = :key AND path = :path AND saved_branch IS NULL');
        $statement->execute(['key' => $this->draftKey, 'path' => $path]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function saveDraft(string $path, ?string $content, bool $delete): void
    {
        $now = gmdate('Y-m-d H:i:s');
        if ($this->draft($path) !== null) {
            $this->pdo->prepare('UPDATE ai_builder_drafts SET content = :content, is_delete = :is_delete, updated_at = :now WHERE draft_key = :key AND path = :path AND saved_branch IS NULL')
                ->execute(['content' => $content, 'is_delete' => $delete ? 1 : 0, 'now' => $now, 'key' => $this->draftKey, 'path' => $path]);

            return;
        }
        $this->pdo->prepare('DELETE FROM ai_builder_drafts WHERE draft_key = :key AND path = :path')->execute(['key' => $this->draftKey, 'path' => $path]);
        $this->pdo->prepare('INSERT INTO ai_builder_drafts (user_id, draft_key, path, content, original, is_delete, updated_at) VALUES (:user_id, :key, :path, :content, :original, :is_delete, :now)')
            ->execute(['user_id' => $this->adminId, 'key' => $this->draftKey, 'path' => $path, 'content' => $content, 'original' => $this->repo->read($path), 'is_delete' => $delete ? 1 : 0, 'now' => $now]);
    }

    /** @return list<array<string, mixed>> */
    public function drafts(): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ai_builder_drafts WHERE draft_key = :key AND saved_branch IS NULL ORDER BY path');
        $statement->execute(['key' => $this->draftKey]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Saves every drafted file as one commit on a new claude/ branch. Returns the branch name. */
    public function saveToGitHub(string $summary): string
    {
        $drafts = $this->drafts();
        if ($drafts === []) {
            throw new InvalidArgumentException('There are no changes to save.');
        }
        $changes = [];
        foreach ($drafts as $draft) {
            if (!$this->writable((string) $draft['path'])) {
                throw new InvalidArgumentException('The builder cannot change ' . $draft['path'] . '.');
            }
            $changes[(string) $draft['path']] = (int) $draft['is_delete'] === 1 ? null : (string) $draft['content'];
        }
        $branch = 'claude/builder-' . gmdate('ymd-Hi') . '-' . substr($this->draftKey, -4);
        $message = 'Website builder: ' . (trim($summary) !== '' ? mb_substr(trim($summary), 0, 120) : count($changes) . ' file(s) changed');
        $this->repo->commitToNewBranch($branch, $message, $changes);
        $this->pdo->prepare('UPDATE ai_builder_drafts SET saved_branch = :branch WHERE draft_key = :key AND saved_branch IS NULL')
            ->execute(['branch' => $branch, 'key' => $this->draftKey]);

        return $branch;
    }

    public function discard(): void
    {
        $this->pdo->prepare('DELETE FROM ai_builder_drafts WHERE draft_key = :key AND saved_branch IS NULL')->execute(['key' => $this->draftKey]);
    }

    /** A simple line diff for the review card. @return list<array{0: string, 1: string}> [sign, line] */
    public static function diff(?string $old, ?string $new, int $context = 2): array
    {
        $a = $old === null ? [] : explode("\n", $old);
        $b = $new === null ? [] : explode("\n", $new);
        $prefix = 0;
        while ($prefix < count($a) && $prefix < count($b) && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < count($a) - $prefix && $suffix < count($b) - $prefix && $a[count($a) - 1 - $suffix] === $b[count($b) - 1 - $suffix]) {
            $suffix++;
        }
        $out = [];
        for ($i = max(0, $prefix - $context); $i < $prefix; $i++) {
            $out[] = [' ', $a[$i]];
        }
        for ($i = $prefix; $i < count($a) - $suffix; $i++) {
            $out[] = ['-', $a[$i]];
        }
        for ($i = $prefix; $i < count($b) - $suffix; $i++) {
            $out[] = ['+', $b[$i]];
        }
        for ($i = count($a) - $suffix, $n = 0; $i < count($a) && $n < $context; $i++, $n++) {
            $out[] = [' ', $a[$i]];
        }

        return array_slice($out, 0, 400);
    }
}
