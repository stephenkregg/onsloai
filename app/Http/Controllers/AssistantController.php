<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AiBudgetService;
use App\Services\AssistantAttachmentService;
use App\Services\AssistantFormatter;
use App\Services\AssistantImageService;
use App\Services\AssistantProjectService;
use App\Services\AssistantToolbox;
use App\Services\BuilderToolbox;
use App\Services\GitHubRepoClient;
use App\Services\ApiSecretCipher;
use App\Services\IntegrationConfigService;
use App\Services\ClaudeChatService;
use App\Services\OpenAiChatService;
use App\Support\Csrf;
use PDO;
use RuntimeException;

final class AssistantController
{
    private const HISTORY_LIMIT = 12;
    public const MEMBER_MAX_CHARACTERS = 4000;
    public const ADMIN_MAX_CHARACTERS = 100000;

    public function index(): void
    {
        $user = $this->requireWorkspaceUser();
        $pdo = app_db();
        $searchTerm = trim((string) ($_GET['search'] ?? ''));
        $conversationId = filter_var($_GET['conversation'] ?? null, FILTER_VALIDATE_INT);
        $conversation = null;
        $messages = [];

        $projectService = new AssistantProjectService($pdo);
        $projects = $projectService->forUser((int) $user['id']);
        $projectInput = filter_var($_GET['project'] ?? null, FILTER_VALIDATE_INT);
        $currentProject = $projectInput !== false && $projectInput !== null ? $projectService->find((int) $user['id'], (int) $projectInput) : null;

        $sql = 'SELECT id, title, updated_at' . ($projects !== [] || $currentProject !== null ? ', project_id' : '') . '
                FROM ai_conversations
                WHERE user_id = :user_id';
        $params = ['user_id' => $user['id']];
        if ($currentProject !== null) {
            $sql .= ' AND project_id = :project_id';
            $params['project_id'] = $currentProject['id'];
        }
        if ($searchTerm !== '') {
            $sql .= ' AND title LIKE :search';
            $params['search'] = '%' . $searchTerm . '%';
        }
        $sql .= ' ORDER BY updated_at DESC, id DESC LIMIT 50';
        $conversationsStatement = $pdo->prepare($sql);
        $conversationsStatement->execute($params);
        $conversations = $conversationsStatement->fetchAll(PDO::FETCH_ASSOC);

        if ($conversationId !== false && $conversationId !== null) {
            $conversationStatement = $pdo->prepare(
                'SELECT * FROM ai_conversations WHERE id = :id AND user_id = :user_id'
            );
            $conversationStatement->execute(['id' => $conversationId, 'user_id' => $user['id']]);
            $conversation = $conversationStatement->fetch(PDO::FETCH_ASSOC);
            if ($conversation === false) {
                set_flash_message('error', 'That conversation is not available.');
                redirect('/assistant');
            }
            $messages = $this->conversationMessages($pdo, (int) $conversationId);
        }

        $budgetStatus = null;
        try {
            $budgetStatus = (new AiBudgetService($pdo))->status($user['id']);
        } catch (RuntimeException) {
            // The AI token balance is initialized for all registered accounts.
        }
        $folderStatement = $pdo->prepare(
            'SELECT folder_name FROM storage_folders WHERE user_id = :user_id ORDER BY folder_name'
        );
        $folderStatement->execute(['user_id' => $user['id']]);

        render('assistant/index', [
            'title' => 'Assistant',
            'user' => $user,
            'conversations' => $conversations,
            'projectFolders' => $folderStatement->fetchAll(PDO::FETCH_COLUMN),
            'projects' => $projects,
            'currentProject' => $currentProject ?? (is_array($conversation) && !empty($conversation['project_id']) ? $projectService->find((int) $user['id'], (int) $conversation['project_id']) : null),
            'conversation' => $conversation,
            'messages' => $messages,
            'attachments' => (new AssistantAttachmentService($pdo, dirname(__DIR__, 3)))->forMessages(array_column($messages, 'id')),
            'searchTerm' => $searchTerm,
            'budgetStatus' => $budgetStatus,
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function createProject(): void
    {
        $this->projectAction(static function (AssistantProjectService $projects, int $userId): string {
            $id = $projects->create($userId, (string) ($_POST['name'] ?? ''));

            return '/assistant?project=' . $id;
        });
    }

    public function renameProject(): void
    {
        $this->projectAction(static function (AssistantProjectService $projects, int $userId): string {
            $id = (int) ($_POST['project_id'] ?? 0);
            $projects->rename($userId, $id, (string) ($_POST['name'] ?? ''));

            return '/assistant?project=' . $id;
        });
    }

    public function deleteProject(): void
    {
        $this->projectAction(static function (AssistantProjectService $projects, int $userId): string {
            $projects->delete($userId, (int) ($_POST['project_id'] ?? 0));

            return '/assistant';
        });
    }

    public function moveChat(): void
    {
        $this->projectAction(static function (AssistantProjectService $projects, int $userId): string {
            $conversationId = (int) ($_POST['conversation_id'] ?? 0);
            $projectId = (int) ($_POST['project_id'] ?? 0);
            $projects->moveChat($userId, $conversationId, $projectId > 0 ? $projectId : null);

            return '/assistant?conversation=' . $conversationId;
        });
    }

    private function projectAction(callable $action): void
    {
        $user = $this->requireWorkspaceUser();
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            http_response_code(419);
            render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);
            return;
        }
        try {
            redirect($action(new AssistantProjectService(app_db()), (int) $user['id']));
        } catch (\InvalidArgumentException|\PDOException $exception) {
            set_flash_message('error', $exception instanceof \PDOException ? 'Projects are being set up. Press Fix in Admin, then try again.' : $exception->getMessage());
            redirect('/assistant' . (isset($_POST['project_id']) && (int) $_POST['project_id'] > 0 ? '?project=' . (int) $_POST['project_id'] : ''));
        }
    }

    public function rename(): void
    {
        $user = $this->requireWorkspaceUser();
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            http_response_code(419);
            render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);
            return;
        }

        $conversationId = filter_var($_POST['conversation_id'] ?? '', FILTER_VALIDATE_INT);
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($conversationId === false || $conversationId < 1 || $title === '' || mb_strlen($title) > 80) {
            set_flash_message('error', 'Choose a valid conversation title and try again.');
            redirect('/assistant');
        }

        $pdo = app_db();
        $statement = $pdo->prepare(
            'UPDATE ai_conversations
             SET title = :title, updated_at = :updated_at
             WHERE id = :id AND user_id = :user_id'
        );
        $statement->execute([
            'title' => mb_substr($title, 0, 80),
            'updated_at' => gmdate('Y-m-d H:i:s'),
            'id' => $conversationId,
            'user_id' => $user['id'],
        ]);

        redirect('/assistant?conversation=' . $conversationId);
    }

    public function delete(): void
    {
        $user = $this->requireWorkspaceUser();
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            http_response_code(419);
            render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);
            return;
        }

        $conversationId = filter_var($_POST['conversation_id'] ?? '', FILTER_VALIDATE_INT);
        if ($conversationId === false || $conversationId < 1) {
            set_flash_message('error', 'Choose a conversation to remove.');
            redirect('/assistant');
        }

        $pdo = app_db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM ai_messages WHERE conversation_id = :conversation_id')->execute([
                'conversation_id' => $conversationId,
            ]);
            $pdo->prepare('DELETE FROM ai_conversations WHERE id = :id AND user_id = :user_id')->execute([
                'id' => $conversationId,
                'user_id' => $user['id'],
            ]);
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        redirect('/assistant');
    }

    public function send(): void
    {
        $user = $this->requireWorkspaceUser();
        $wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            if ($wantsJson) {
                $this->json(['ok' => false, 'error' => 'This page expired. Refresh it and try again.'], 419);
            }
            http_response_code(419);
            render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);
            return;
        }

        $promptInput = $_POST['message'] ?? '';
        $conversationInput = $_POST['conversation_id'] ?? '';
        if (!is_string($promptInput) || !is_string($conversationInput)) {
            $this->invalidPrompt($wantsJson);
        }

        $pdo = app_db();
        $uploads = $this->uploadedFiles();
        $prompt = trim($promptInput);
        if ($prompt === '' && $uploads !== []) {
            $prompt = count($uploads) === 1 ? 'Please look at the attached file.' : 'Please look at the attached files.';
        }
        $isAdmin = !empty($user['is_admin']);
        // Members: up to 4,000 characters and their AI token allowance. Admins: no token limit and long messages.
        $maxCharacters = $isAdmin ? self::ADMIN_MAX_CHARACTERS : self::MEMBER_MAX_CHARACTERS;
        if ($prompt === '' || mb_strlen($prompt) > $maxCharacters || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $prompt)) {
            $this->invalidPrompt($wantsJson);
        }
        if (count($uploads) > AssistantAttachmentService::MAX_FILES) {
            $this->fail('Attach up to ' . AssistantAttachmentService::MAX_FILES . ' files at a time.', $wantsJson, null);
        }

        $conversationId = null;
        $history = [];
        if ($conversationInput !== '') {
            $conversationId = filter_var($conversationInput, FILTER_VALIDATE_INT);
            if ($conversationId === false || $conversationId < 1) {
                $this->invalidPrompt($wantsJson);
            }
            $ownerStatement = $pdo->prepare(
                'SELECT id FROM ai_conversations WHERE id = :id AND user_id = :user_id'
            );
            $ownerStatement->execute(['id' => $conversationId, 'user_id' => $user['id']]);
            if ($ownerStatement->fetchColumn() === false) {
                $this->fail('That conversation is not available.', $wantsJson, null);
            }

            $historyStatement = $pdo->prepare(
                'SELECT role, content
                 FROM ai_messages
                 WHERE conversation_id = :conversation_id
                 ORDER BY id DESC
                 LIMIT ' . self::HISTORY_LIMIT
            );
            $historyStatement->execute(['conversation_id' => $conversationId]);
            $history = array_map(
                static fn (array $row): array => ['role' => $row['role'], 'content' => AssistantFormatter::plainText((string) $row['content'])],
                array_reverse($historyStatement->fetchAll(PDO::FETCH_ASSOC))
            );
        }

        $attachmentService = new AssistantAttachmentService($pdo, dirname(__DIR__, 3));
        $attached = [];
        try {
            foreach ($uploads as $upload) {
                $attached[] = $attachmentService->store((int) $user['id'], $upload);
            }
        } catch (\InvalidArgumentException|RuntimeException $exception) {
            $this->fail($exception->getMessage(), $wantsJson, $conversationId);
        }

        $budgetService = $isAdmin ? null : new AiBudgetService($pdo);
        // Claude runs the Assistant. OpenAI is only used if no Claude key is set up yet.
        $integrations = new IntegrationConfigService($pdo, new ApiSecretCipher());
        $claudeKey = $integrations->credentials('claude')['api_key'] ?? '';
        $openAiKey = $integrations->credentials('openai')['api_key'] ?? '';
        $builderMode = !empty($user['is_admin']) && ($_POST['builder'] ?? '') === '1';
        $draftKey = $builderMode ? ($conversationId !== null ? 'conv-' . $conversationId : 'new-' . bin2hex(random_bytes(6))) : null;
        $toolbox = new AssistantToolbox($pdo, (int) $user['id'], $conversationId);
        try {
            if ($builderMode) {
                if ($claudeKey === '') {
                    throw new RuntimeException('The website builder needs the Claude key in Admin → Settings → Integrations.');
                }
                if (function_exists('set_time_limit')) {
                    @set_time_limit(900);
                }
                $builder = new BuilderToolbox($pdo, new GitHubRepoClient(), (int) $user['id'], (string) $draftKey);
                $reply = (new ClaudeChatService($integrations))->reply(
                    $history,
                    $prompt,
                    $attached !== [] ? $attachmentService->forClaude($attached) : null,
                    true,
                    $builder,
                    false,
                    BuilderToolbox::instructions(),
                    trim((string) \App\Support\Env::get('BUILDER_MODEL', '')) ?: 'claude-opus-5-5',
                    16000,
                    30,
                    true
                );
                if ($builder->drafts() !== []) {
                    $reply .= "\n<builder key=\"" . $draftKey . "\"/>";
                }
            } elseif ($claudeKey !== '' || $openAiKey === '') {
                $service = new ClaudeChatService($integrations, budgetService: $budgetService, userId: $user['id']);
                $reply = $service->reply(
                    $history,
                    $prompt,
                    $attached !== [] ? $attachmentService->forClaude($attached) : null,
                    true,
                    $toolbox,
                    strtolower((string) \App\Support\Env::get('ASSISTANT_WEB_SEARCH', 'on')) !== 'off',
                    $this->assistantContext($user)
                );
            } else {
                if ($attached !== []) {
                    throw new RuntimeException('Attachments need the Claude key in Admin → Settings → Integrations.');
                }
                $reply = (new OpenAiChatService($integrations, budgetService: $budgetService, userId: $user['id']))->reply($history, $prompt);
            }
        } catch (\InvalidArgumentException|RuntimeException $exception) {
            $this->fail($exception->getMessage(), $wantsJson, $conversationId);
        }

        // Make any pictures the answer asks for.
        $generated = [];
        $reply = preg_replace_callback('/<image\s+prompt="([^"]{1,2000})"\s*\/?>/', function (array $match) use ($pdo, $integrations, $budgetService, $attachmentService, $user, &$generated): string {
            $imagePrompt = html_entity_decode($match[1], ENT_QUOTES);
            try {
                $image = (new AssistantImageService($integrations, $budgetService, $attachmentService))->create((int) $user['id'], $imagePrompt);
                $generated[] = (int) $image['id'];

                return '<image id="' . (int) $image['id'] . '" prompt="' . htmlspecialchars($imagePrompt, ENT_QUOTES) . '"/>';
            } catch (RuntimeException $exception) {
                return "\n\n_" . $exception->getMessage() . "_\n\n";
            }
        }, $reply) ?? $reply;

        // Actions waiting for the member's OK appear as cards under the answer.
        foreach ($toolbox->pendingActions() as $actionId) {
            $reply .= "\n<action id=\"" . $actionId . "\"/>";
        }

        $now = gmdate('Y-m-d H:i:s');
        $isPgsql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        $pdo->beginTransaction();
        try {
            if ($conversationId === null) {
                $title = mb_substr($prompt, 0, 80);
                $newProject = filter_var($_POST['project_id'] ?? null, FILTER_VALIDATE_INT);
                $newProject = $newProject !== false && $newProject !== null && (new AssistantProjectService($pdo))->find((int) $user['id'], (int) $newProject) !== null ? (int) $newProject : null;
                $createSql = 'INSERT INTO ai_conversations (user_id, title, created_at, updated_at' . ($newProject !== null ? ', project_id' : '') . ')
                     VALUES (:user_id, :title, :created_at, :updated_at' . ($newProject !== null ? ', ' . $newProject : '') . ')';
                if ($isPgsql) {
                    $createSql .= ' RETURNING id';
                }
                $createConversation = $pdo->prepare($createSql);
                $createConversation->execute([
                    'user_id' => $user['id'],
                    'title' => $title,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $conversationId = (int) ($isPgsql ? $createConversation->fetchColumn() : $pdo->lastInsertId());
            }

            $insertSql = 'INSERT INTO ai_messages (conversation_id, role, content, created_at)
                 VALUES (:conversation_id, :role, :content, :created_at)' . ($isPgsql ? ' RETURNING id' : '');
            $messageIds = [];
            foreach ([['user', $prompt], ['assistant', $reply]] as [$role, $content]) {
                $insertMessage = $pdo->prepare($insertSql);
                $insertMessage->execute([
                    'conversation_id' => $conversationId,
                    'role' => $role,
                    'content' => $content,
                    'created_at' => $now,
                ]);
                $messageIds[$role] = (int) ($isPgsql ? $insertMessage->fetchColumn() : $pdo->lastInsertId());
            }
            $attachmentService->attachTo(array_map(static fn (array $row): int => (int) $row['id'], $attached), (int) $user['id'], $conversationId, $messageIds['user']);
            $attachmentService->attachTo($generated, (int) $user['id'], $conversationId, $messageIds['assistant']);
            if ($draftKey !== null && str_starts_with($draftKey, 'new-')) {
                $pdo->prepare('UPDATE ai_builder_drafts SET draft_key = :new_key WHERE draft_key = :old_key')
                    ->execute(['new_key' => 'conv-' . $conversationId, 'old_key' => $draftKey]);
                $pdo->prepare('UPDATE ai_messages SET content = REPLACE(content, :old_marker, :new_marker) WHERE id = :id')
                    ->execute(['old_marker' => '<builder key="' . $draftKey . '"/>', 'new_marker' => '<builder key="conv-' . $conversationId . '"/>', 'id' => $messageIds['assistant']]);
            }
            if ($toolbox->pendingActions() !== []) {
                $pdo->prepare('UPDATE ai_pending_actions SET conversation_id = :conversation_id WHERE user_id = :user_id AND id IN (' . implode(',', $toolbox->pendingActions()) . ')')
                    ->execute(['conversation_id' => $conversationId, 'user_id' => $user['id']]);
            }
            $updateConversation = $pdo->prepare(
                'UPDATE ai_conversations SET updated_at = :updated_at WHERE id = :id AND user_id = :user_id'
            );
            $updateConversation->execute([
                'updated_at' => $now,
                'id' => $conversationId,
                'user_id' => $user['id'],
            ]);
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        if ($wantsJson) {
            $this->json([
                'ok' => true,
                'conversationId' => $conversationId,
                'url' => '/assistant?conversation=' . $conversationId,
                'html' => $this->messagesHtml($pdo, $conversationId),
            ]);
        }
        redirect('/assistant?conversation=' . $conversationId);
    }

    /** The member pressed Confirm / Send or Cancel on an action card. */
    public function action(): void
    {
        $user = $this->requireWorkspaceUser();
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            $this->json(['ok' => false, 'error' => 'This page expired. Refresh it and try again.'], 419);
        }
        $toolbox = new AssistantToolbox(app_db(), (int) $user['id']);
        $actionId = (int) ($_POST['action_id'] ?? 0);
        try {
            if (($_POST['decision'] ?? '') === 'confirm') {
                $toolbox->confirm($actionId);
            } else {
                $toolbox->cancel($actionId);
            }
            $ok = true;
            $error = null;
        } catch (\InvalidArgumentException|\JsonException $exception) {
            $ok = false;
            $error = $exception->getMessage();
        }
        try {
            $action = $toolbox->action($actionId);
        } catch (\InvalidArgumentException) {
            $this->json(['ok' => false, 'error' => 'That action is not available.'], 404);
        }
        ob_start();
        require dirname(__DIR__, 3) . '/resources/views/assistant/action.php';
        $this->json(['ok' => $ok, 'error' => $error, 'html' => (string) ob_get_clean()]);
    }

    /** Website builder: save the drafted changes to a claude/ branch (Admin PIN) or throw them away. */
    public function builder(): void
    {
        $user = $this->requireWorkspaceUser();
        $token = $_POST['_token'] ?? null;
        if (empty($user['is_admin']) || !Csrf::isValid(is_string($token) ? $token : null)) {
            http_response_code(403);
            render('error', ['title' => 'Not available', 'message' => 'Only admins can use the website builder.'], 403);
            return;
        }
        $pdo = app_db();
        $key = (string) ($_POST['draft_key'] ?? '');
        $conversationId = (int) substr($key, 5);
        $back = '/assistant?conversation=' . $conversationId;
        if (preg_match('/\Aconv-\d+\z/', $key) !== 1) {
            redirect('/assistant');
        }
        $owner = $pdo->prepare('SELECT 1 FROM ai_conversations WHERE id = :id AND user_id = :user_id');
        $owner->execute(['id' => $conversationId, 'user_id' => $user['id']]);
        if ($owner->fetchColumn() === false) {
            redirect('/assistant');
        }
        $builder = new BuilderToolbox($pdo, new GitHubRepoClient(), (int) $user['id'], $key);
        try {
            if (($_POST['decision'] ?? '') === 'save') {
                (new \App\Services\AdminPinService($pdo))->require((string) ($_POST['pin'] ?? ''));
                $branch = $builder->saveToGitHub((string) ($_POST['summary'] ?? ''));
                set_flash_message('success', 'Saved to GitHub as ' . $branch . '. Press Receive Claude in Admin to put it on the site, then Fix if it added a database update.');
            } else {
                $builder->discard();
                set_flash_message('success', 'The drafted changes were thrown away. Nothing was changed.');
            }
        } catch (\InvalidArgumentException|RuntimeException $exception) {
            set_flash_message('error', $exception->getMessage());
        }
        redirect($back);
    }

    /** Thumbs up or down on an answer. */
    public function feedback(): void
    {
        $user = $this->requireWorkspaceUser();
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            $this->json(['ok' => false], 419);
        }
        $pdo = app_db();
        $message = $this->ownedMessage($pdo, (int) $user['id'], (int) ($_POST['message_id'] ?? 0));
        $rating = (string) ($_POST['rating'] ?? '');
        if ($message === null || !in_array($rating, ['up', 'down', 'none'], true)) {
            $this->json(['ok' => false], 422);
        }
        $pdo->prepare('DELETE FROM ai_feedback WHERE user_id = :user_id AND message_id = :message_id')
            ->execute(['user_id' => $user['id'], 'message_id' => $message['id']]);
        if ($rating !== 'none') {
            $pdo->prepare('INSERT INTO ai_feedback (user_id, message_id, rating, created_at) VALUES (:user_id, :message_id, :rating, :now)')
                ->execute(['user_id' => $user['id'], 'message_id' => $message['id'], 'rating' => $rating, 'now' => gmdate('Y-m-d H:i:s')]);
        }
        $this->json(['ok' => true, 'rating' => $rating]);
    }

    /** What the AI is told about the member and the date, so it can plan dates correctly. */
    private function assistantContext(array $user): string
    {
        $timezone = date_default_timezone_get();
        $now = new \DateTimeImmutable('now', new \DateTimeZone($timezone));

        return 'Member: ' . $user['first_name'] . '. Today is ' . $now->format('l, F j, Y') . ' and the time is ' . $now->format('H:i') . ' (' . $timezone . ").\n"
            . "You can use the tools to read and change the member's own ONSLO Calendar, find their team contacts and search, read or prepare Messenger messages. "
            . "Work out exact dates yourself (for example 'next Friday'). Sending a message, changing or cancelling an event only happens after the member presses the button on the card under your answer: never say it is done. "
            . "When you use web search, rely on what you found, say when information may be out of date, and never invent sources. "
            . 'You cannot see or change website code, settings, servers, databases or other members\' data; politely decline such requests.';
    }

    /** An attached or created file, for its owner or anyone holding the answer's share link. */
    public function file(): void
    {
        $pdo = app_db();
        $service = new AssistantAttachmentService($pdo, dirname(__DIR__, 3));
        $attachment = $service->find((int) ($_GET['id'] ?? 0));
        $user = current_user();
        $allowed = $attachment !== null && $user !== null && (int) $attachment['user_id'] === (int) $user['id'];
        if (!$allowed && $attachment !== null && is_string($_GET['t'] ?? null)) {
            $share = $this->shareByToken($pdo, (string) $_GET['t']);
            $allowed = $share !== null && (int) $attachment['message_id'] === (int) $share['message_id'];
        }
        if (!$allowed) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        try {
            $path = $service->absolutePath($attachment);
        } catch (RuntimeException) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        $inline = in_array($attachment['kind'], ['image', 'generated', 'video'], true) && !isset($_GET['download']);
        header('Content-Type: ' . ($inline ? $attachment['mime'] : 'application/octet-stream'));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode((string) $attachment['file_name']));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
    }

    /** Download an answer as text, Markdown or a Word-compatible document. */
    public function download(): void
    {
        $user = $this->requireWorkspaceUser();
        $pdo = app_db();
        $message = $this->ownedMessage($pdo, (int) $user['id'], (int) ($_GET['message'] ?? 0));
        if ($message === null) {
            http_response_code(404);
            echo 'Not found.';
            return;
        }
        $this->sendDownload($message, (int) ($_GET['part'] ?? -1), (string) ($_GET['format'] ?? 'txt'));
    }

    /** Makes (or reuses) the read-only share link for one answer. */
    public function share(): void
    {
        $user = $this->requireWorkspaceUser();
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            $this->json(['ok' => false, 'error' => 'This page expired. Refresh it and try again.'], 419);
        }
        $pdo = app_db();
        $message = $this->ownedMessage($pdo, (int) $user['id'], (int) ($_POST['message_id'] ?? 0));
        if ($message === null || $message['role'] !== 'assistant') {
            $this->json(['ok' => false, 'error' => 'That answer is not available.'], 404);
        }
        $existing = $pdo->prepare('SELECT token FROM ai_shares WHERE message_id = :message_id AND user_id = :user_id');
        $existing->execute(['message_id' => $message['id'], 'user_id' => $user['id']]);
        $shareToken = $existing->fetchColumn();
        if (!is_string($shareToken)) {
            $shareToken = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
            $pdo->prepare('INSERT INTO ai_shares (token, user_id, message_id, created_at) VALUES (:token, :user_id, :message_id, :now)')
                ->execute(['token' => $shareToken, 'user_id' => $user['id'], 'message_id' => $message['id'], 'now' => gmdate('Y-m-d H:i:s')]);
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $this->json([
            'ok' => true,
            'url' => $scheme . '://' . $host . '/shared?t=' . $shareToken,
            'text' => mb_substr(AssistantFormatter::plainText((string) $message['content']), 0, 240),
        ]);
    }

    /** Stops a share link working. */
    public function unshare(): void
    {
        $user = $this->requireWorkspaceUser();
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            $this->json(['ok' => false, 'error' => 'This page expired.'], 419);
        }
        app_db()->prepare('DELETE FROM ai_shares WHERE message_id = :message_id AND user_id = :user_id')
            ->execute(['message_id' => (int) ($_POST['message_id'] ?? 0), 'user_id' => $user['id']]);
        $this->json(['ok' => true]);
    }

    /** The public, read-only page for a shared answer. */
    public function shared(): void
    {
        $pdo = app_db();
        $share = is_string($_GET['t'] ?? null) ? $this->shareByToken($pdo, (string) $_GET['t']) : null;
        if ($share === null) {
            http_response_code(404);
            render('error', ['title' => 'Link not available', 'message' => 'This shared answer was removed or the link is wrong.'], 404);
            return;
        }
        $statement = $pdo->prepare('SELECT * FROM ai_messages WHERE id = :id');
        $statement->execute(['id' => $share['message_id']]);
        $message = $statement->fetch(PDO::FETCH_ASSOC);
        if (isset($_GET['format'])) {
            $this->sendDownload($message, (int) ($_GET['part'] ?? -1), (string) $_GET['format']);
            return;
        }
        header('X-Robots-Tag: noindex');
        require dirname(__DIR__, 3) . '/resources/views/assistant/shared.php';
    }

    private function sendDownload(array $message, int $part, string $format): void
    {
        $parts = AssistantFormatter::parts((string) $message['content']);
        $selected = $parts[$part] ?? null;
        $title = $selected !== null && isset($selected['title']) ? (string) $selected['title'] : 'ONSLO answer';
        $markdown = $selected !== null && isset($selected['body']) ? (string) $selected['body'] : AssistantFormatter::plainText((string) $message['content']);
        $fileBase = trim(preg_replace('/[^A-Za-z0-9 _-]+/', '', $title) ?? '') ?: 'ONSLO answer';
        $format = in_array($format, ['txt', 'md', 'doc'], true) ? $format : 'txt';
        if ($format === 'doc') {
            $body = '<html><head><meta charset="utf-8"><title>' . e($title) . '</title></head><body><h1>' . e($title) . '</h1>' . AssistantFormatter::markdown($markdown) . '</body></html>';
            header('Content-Type: application/msword; charset=utf-8');
        } else {
            $body = $format === 'md' ? '# ' . $title . "\n\n" . $markdown : $title . "\n\n" . $markdown;
            header('Content-Type: ' . ($format === 'md' ? 'text/markdown' : 'text/plain') . '; charset=utf-8');
        }
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($fileBase . '.' . $format));
        header('X-Content-Type-Options: nosniff');
        echo $body;
    }

    private function ownedMessage(PDO $pdo, int $userId, int $messageId): ?array
    {
        $statement = $pdo->prepare(
            'SELECT m.* FROM ai_messages m JOIN ai_conversations c ON c.id = m.conversation_id
             WHERE m.id = :id AND c.user_id = :user_id'
        );
        $statement->execute(['id' => $messageId, 'user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function shareByToken(PDO $pdo, string $token): ?array
    {
        if (preg_match('/\A[A-Za-z0-9_-]{20,40}\z/', $token) !== 1) {
            return null;
        }
        try {
            $statement = $pdo->prepare('SELECT * FROM ai_shares WHERE token = :token');
            $statement->execute(['token' => $token]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return null;
        }

        return is_array($row) ? $row : null;
    }

    /** @return list<array{name: string, tmp_name: string, size: int, error: int}> */
    private function uploadedFiles(): array
    {
        $files = $_FILES['attachments'] ?? null;
        if (!is_array($files) || !is_array($files['name'] ?? null)) {
            return [];
        }
        $uploads = [];
        foreach ($files['name'] as $index => $name) {
            if (($files['error'][$index] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || !is_string($name) || $name === '') {
                continue;
            }
            $uploads[] = [
                'name' => $name,
                'tmp_name' => (string) ($files['tmp_name'][$index] ?? ''),
                'size' => (int) ($files['size'][$index] ?? 0),
                'error' => (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE),
            ];
        }

        return $uploads;
    }

    private function messagesHtml(PDO $pdo, int $conversationId): string
    {
        $messages = $this->conversationMessages($pdo, $conversationId);
        $attachments = (new AssistantAttachmentService($pdo, dirname(__DIR__, 3)))->forMessages(array_column($messages, 'id'));
        ob_start();
        require dirname(__DIR__, 3) . '/resources/views/assistant/messages.php';

        return (string) ob_get_clean();
    }

    /** @return list<array<string, mixed>> */
    private function conversationMessages(PDO $pdo, int $conversationId): array
    {
        $messageStatement = $pdo->prepare(
            'SELECT id, role, content, created_at
             FROM ai_messages
             WHERE conversation_id = :conversation_id
             ORDER BY id'
        );
        $messageStatement->execute(['conversation_id' => $conversationId]);

        return $messageStatement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        exit;
    }

    private function fail(string $message, bool $wantsJson, ?int $conversationId): never
    {
        if ($wantsJson) {
            $this->json(['ok' => false, 'error' => $message], 422);
        }
        set_flash_message('error', $message);
        redirect($conversationId === null ? '/assistant' : '/assistant?conversation=' . $conversationId);
    }

    private function invalidPrompt(bool $wantsJson = false): never
    {
        $this->fail('Enter a message of up to ' . number_format(!empty(current_user()['is_admin']) ? self::ADMIN_MAX_CHARACTERS : self::MEMBER_MAX_CHARACTERS) . ' characters and try again.', $wantsJson, null);
    }

    private function requireWorkspaceUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        return $user;
    }
}
