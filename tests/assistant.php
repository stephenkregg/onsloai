<?php

declare(strict_types=1);

// Assistant upgrade tests: answer formats, safe Markdown, attachments sent to Claude, pictures.
// Included from tests/run.php; uses $pdo and assertTrue() from there.

use App\Services\AiBudgetService;
use App\Services\ApiSecretCipher;
use App\Services\AssistantAttachmentService;
use App\Services\AssistantFormatter;
use App\Services\AssistantImageService;
use App\Services\ClaudeChatService;
use App\Services\IntegrationConfigService;

$answer = "Here you go.\n<paste title=\"Email to Sam\">Hi Sam,\nSee you at 3.</paste>\n<document title=\"Q1 Plan\">\n## Goals\n- Grow\n</document>\n<image id=\"7\" prompt=\"A red &quot;kite&quot;\"/>\nDone.";
$parts = AssistantFormatter::parts($answer);
assertTrue(
    array_column($parts, 'type') === ['text', 'paste', 'document', 'image', 'text']
        && $parts[1]['title'] === 'Email to Sam' && $parts[1]['body'] === "Hi Sam,\nSee you at 3."
        && $parts[2]['title'] === 'Q1 Plan' && $parts[3]['id'] === 7 && $parts[3]['prompt'] === 'A red "kite"',
    'Answers must split into reply, copy-ready, document and picture parts.'
);
assertTrue(
    str_contains(AssistantFormatter::plainText($answer), "Email to Sam\n\nHi Sam,") && str_contains(AssistantFormatter::plainText($answer), '[Picture: A red "kite"]'),
    'Answers must turn into plain text for downloads and history.'
);
$html = AssistantFormatter::markdown("# Title\n**bold** and `x<y`\n- one\n- two\n1. first\n<script>alert(1)</script>\n[site](https://example.com) [bad](javascript:alert(1))\n```\n<b>code</b>\n```");
assertTrue(
    str_contains($html, '<h2>Title</h2>') && str_contains($html, '<strong>bold</strong>') && str_contains($html, '<code>x&lt;y</code>')
        && str_contains($html, '<ul><li>one</li><li>two</li></ul><ol><li>first</li></ol>')
        && !str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;')
        && str_contains($html, 'href="https://example.com" target="_blank" rel="noopener noreferrer nofollow"')
        && !str_contains($html, 'href="javascript:') && str_contains($html, '&lt;b&gt;code&lt;/b&gt;'),
    'Assistant Markdown must render headings, lists, code and links, and never let HTML or scripts through.'
);

// Attachments: kept privately, checked, and sent to Claude in the right form.
$assistantRoot = sys_get_temp_dir() . '/onslo-assistant-' . bin2hex(random_bytes(4));
mkdir($assistantRoot . '/var', 0777, true);
$assistantUser = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$attachments = new AssistantAttachmentService($pdo, $assistantRoot);
$png = tempnam(sys_get_temp_dir(), 'onslo-png-');
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
$image = $attachments->keep($assistantUser, $png, 'photo.png');
$notes = tempnam(sys_get_temp_dir(), 'onslo-txt-');
file_put_contents($notes, "Meeting notes\nShip on Friday.");
$text = $attachments->keep($assistantUser, $notes, 'notes.txt');
assertTrue($image['kind'] === 'image' && $text['kind'] === 'document' && is_file($attachments->absolutePath($image)), 'Attached images and documents must be kept privately.');
$fake = tempnam(sys_get_temp_dir(), 'onslo-fake-');
file_put_contents($fake, 'not really a picture');
$refused = false;
try {
    $attachments->keep($assistantUser, $fake, 'photo.jpg');
} catch (InvalidArgumentException) {
    $refused = true;
}
assertTrue($refused, 'A file pretending to be a picture must be refused.');
$forClaude = $attachments->forClaude([$image, $text]);
assertTrue(
    $forClaude['blocks'][0]['type'] === 'image' && $forClaude['blocks'][0]['source']['media_type'] === 'image/png'
        && $forClaude['blocks'][1]['type'] === 'text' && str_contains($forClaude['blocks'][1]['text'], 'Ship on Friday.'),
    'Images must go to Claude as pictures and documents as text.'
);

putenv('APP_KEY=base64:' . base64_encode(random_bytes(32)));
$integrations = new IntegrationConfigService($pdo, new ApiSecretCipher());
$integrations->save('claude', ['api_key' => 'sk-ant-assistant-test']);
$integrations->save('openai', ['api_key' => 'sk-assistant-test']);
$sentPayload = null;
$claude = new ClaudeChatService(
    $integrations,
    static function (string $key, array $payload) use (&$sentPayload): array {
        $sentPayload = $payload;

        return ['status' => 200, 'body' => json_encode(['content' => [['type' => 'text', 'text' => '<paste title="Caption">Sunny day!</paste>']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]])];
    }
);
$reply = $claude->reply([], 'Write a caption for this photo', $forClaude, true);
$lastContent = end($sentPayload['messages'])['content'];
assertTrue(
    $reply === '<paste title="Caption">Sunny day!</paste>' && is_array($lastContent) && $lastContent[0]['type'] === 'image'
        && end($lastContent)['text'] === 'Write a caption for this photo'
        && str_contains($sentPayload['system'], '<paste title=') && $sentPayload['max_tokens'] === 4000,
    'The Assistant must send attachments with the question and ask Claude for the answer formats.'
);

// Pictures: saved as the member's file and paid for with AI tokens.
$budget = new AiBudgetService($pdo);
$pictureMaker = new AssistantImageService(
    $integrations,
    $budget,
    $attachments,
    static fn (string $key, array $payload): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => base64_encode((string) file_get_contents($png))]]])]
);
$tokensBefore = $budget->status($assistantUser);
$picture = $pictureMaker->create($assistantUser, 'A tiny dot');
assertTrue($picture['kind'] === 'generated' && $picture['mime'] === 'image/png' && $picture['prompt'] === 'A tiny dot', 'Created pictures must be saved for the member.');
assertTrue($budget->status($assistantUser) != $tokensBefore, 'Created pictures must use AI tokens.');
putenv('APP_KEY');
foreach ([$png, $notes, $fake] as $temporary) {
    @unlink($temporary);
}
exec('rm -rf ' . escapeshellarg($assistantRoot));

// Projects: create, rename, move chats in and out, delete (chats are kept).
$projectService = new App\Services\AssistantProjectService($pdo);
$projectId = $projectService->create($assistantUser, '  Launch   plan ');
$projectService->rename($assistantUser, $projectId, 'Website launch');
$pdo->prepare("INSERT INTO ai_conversations (user_id, title, created_at, updated_at) VALUES (:user_id, 'Project chat', :now, :now)")
    ->execute(['user_id' => $assistantUser, 'now' => gmdate('Y-m-d H:i:s')]);
$projectChat = (int) $pdo->lastInsertId();
$projectService->moveChat($assistantUser, $projectChat, $projectId);
$listed = array_values(array_filter($projectService->forUser($assistantUser), static fn (array $p): bool => $p['id'] === $projectId));
assertTrue($listed !== [] && $listed[0]['name'] === 'Website launch' && $listed[0]['chats'] === 1, 'Projects must be renameable and count their chats.');
$duplicate = false;
try {
    $projectService->create($assistantUser, 'website LAUNCH');
} catch (InvalidArgumentException) {
    $duplicate = true;
}
assertTrue($duplicate, 'Two projects cannot share a name.');
$otherUser = (int) $pdo->query('SELECT id FROM users WHERE id <> ' . $assistantUser . ' ORDER BY id LIMIT 1')->fetchColumn();
$blocked = false;
try {
    $projectService->rename($otherUser, $projectId, 'Hijacked');
} catch (InvalidArgumentException) {
    $blocked = true;
}
assertTrue($blocked && $projectService->find($assistantUser, $projectId)['name'] === 'Website launch', 'Members can only rename their own projects.');
$projectService->delete($assistantUser, $projectId);
$kept = $pdo->query('SELECT project_id FROM ai_conversations WHERE id = ' . $projectChat)->fetch(PDO::FETCH_ASSOC);
assertTrue($kept !== false && $kept['project_id'] === null && $projectService->find($assistantUser, $projectId) === null, 'Deleting a project keeps its chats.');
