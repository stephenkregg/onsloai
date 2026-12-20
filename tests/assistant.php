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

// Assistant actions: a fixed server-side list, the member's own data only, confirmations before changes.
$teamHost = null;
$teamMate = null;
$teamsForTest = new App\Services\TeamService($pdo);
foreach ($pdo->query('SELECT DISTINCT user_id FROM team_members ORDER BY user_id')->fetchAll(PDO::FETCH_COLUMN) as $candidate) {
    $mates = $teamsForTest->membersForUser((int) $candidate);
    if ($mates !== [] && $teamsForTest->activeTeamHostIdForUser((int) $candidate) !== null) {
        $teamHost = (int) $candidate;
        $teamMate = $mates[0];
        break;
    }
}
assertTrue($teamHost !== null, 'The test database needs a team for the Assistant action tests.');
$now = gmdate('Y-m-d H:i:s');
$pdo->prepare("INSERT INTO user_calendars (owner_user_id, team_id, name, name_confirmed, created_at, updated_at) VALUES (:id, NULL, 'Assistant test', 1, :now, :now)")
    ->execute(['id' => $teamHost, 'now' => $now]);
$testCalendar = (int) $pdo->lastInsertId();
$toolbox = new App\Services\AssistantToolbox($pdo, $teamHost);
$toolNames = array_column($toolbox->definitions(), 'name');
assertTrue(
    $toolNames === ['calendar_list_calendars', 'calendar_list_events', 'calendar_create_event', 'calendar_update_event', 'calendar_delete_event', 'contacts_find', 'contacts_add', 'contacts_update', 'messenger_search', 'messenger_read', 'messenger_send'],
    'The Assistant may only use the approved list of actions.'
);
assertTrue(str_contains($toolbox->run('run_shell', ['command' => 'rm -rf /']), 'not available') && str_contains($toolbox->run('read_file', ['path' => '.env']), 'not available'), 'Anything outside the list must be refused.');
$created = json_decode($toolbox->run('calendar_create_event', ['title' => 'Team sync', 'starts_at' => '2031-03-04T14:00', 'calendar_id' => $testCalendar, 'repeat' => 'weekly', 'repeat_count' => 3]), true);
assertTrue(count($created['created'] ?? []) === 3 && $created['created'][2]['starts_at'] === '2031-03-18 14:00', 'The Assistant must create events, including weekly repeats.');
$clash = json_decode($toolbox->run('calendar_create_event', ['title' => 'Dentist', 'starts_at' => '2031-03-04T14:30', 'calendar_id' => $testCalendar]), true);
assertTrue(($clash['clashes_with'][0]['title'] ?? '') === 'Team sync', 'The Assistant must report scheduling clashes.');
$listed = json_decode($toolbox->run('calendar_list_events', ['from_date' => '2031-03-01', 'to_date' => '2031-03-31']), true);
assertTrue(count($listed['events']) === 4, 'The Assistant must list the member\'s events.');
$firstEvent = (int) $created['created'][0]['id'];
$outsiderBox = new App\Services\AssistantToolbox($pdo, (int) $teamMate['id']);
assertTrue(str_contains($outsiderBox->run('calendar_delete_event', ['event_id' => $firstEvent]), 'not available'), 'Another member cannot touch this calendar through the Assistant.');
$toolbox->run('calendar_delete_event', ['event_id' => $firstEvent]);
$deleteAction = $toolbox->pendingActions()[0];
assertTrue((int) $pdo->query('SELECT COUNT(*) FROM calendar_events WHERE id = ' . $firstEvent)->fetchColumn() === 1, 'Cancelling an event must wait for the member to confirm.');
$refusedConfirm = false;
try {
    $outsiderBox->confirm($deleteAction);
} catch (InvalidArgumentException) {
    $refusedConfirm = true;
}
assertTrue($refusedConfirm, 'Only the member who asked can confirm an action.');
$toolbox->confirm($deleteAction);
assertTrue((int) $pdo->query('SELECT COUNT(*) FROM calendar_events WHERE id = ' . $firstEvent)->fetchColumn() === 0, 'A confirmed cancellation must delete the event.');
$again = false;
try {
    $toolbox->confirm($deleteAction);
} catch (InvalidArgumentException) {
    $again = true;
}
assertTrue($again, 'An action can only be confirmed once.');
$second = (int) $created['created'][1]['id'];
$toolbox->run('calendar_update_event', ['event_id' => $second, 'starts_at' => '2031-03-12T09:00']);
$toolbox->confirm($toolbox->pendingActions()[1]);
$moved = $pdo->query('SELECT starts_at, ends_at FROM calendar_events WHERE id = ' . $second)->fetch(PDO::FETCH_ASSOC);
assertTrue(str_starts_with($moved['starts_at'], '2031-03-12 09:00') && str_starts_with($moved['ends_at'], '2031-03-12 10:00'), 'A confirmed change must move the event and keep its length.');

$found = json_decode($toolbox->run('contacts_find', ['name' => $teamMate['first_name']]), true);
assertTrue(in_array($teamMate['email'], array_column($found['people'], 'email'), true), 'The Assistant must find team members.');
$messagesBefore = (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
$toolbox->run('messenger_send', ['to' => $teamMate['email'], 'subject' => 'Running late', 'body' => 'I will be 10 minutes late.']);
assertTrue((int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn() === $messagesBefore, 'Messages must not be sent before the member presses Send.');
$toolbox->confirm($toolbox->pendingActions()[2]);
assertTrue((int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn() === $messagesBefore + 1, 'Pressing Send must send the message.');
$search = json_decode($toolbox->run('messenger_search', ['query' => 'late']), true);
assertTrue(($search['messages'][0]['subject'] ?? '') === 'Running late', 'The Assistant must search the member\'s own messages.');
$strangerId = (int) $pdo->query('SELECT id FROM users WHERE id NOT IN (' . $teamHost . ',' . (int) $teamMate['id'] . ') ORDER BY id LIMIT 1')->fetchColumn();
$strangerBox = new App\Services\AssistantToolbox($pdo, $strangerId);
assertTrue(str_contains($strangerBox->run('messenger_read', ['message_id' => (int) $search['messages'][0]['id']]), 'not available'), 'Members can never read other members\' messages through the Assistant.');

// The Claude loop runs actions, then answers; web search sources are listed.
$rounds = 0;
$loopClaude = new App\Services\ClaudeChatService($integrations, static function (string $key, array $payload) use (&$rounds): array {
    $rounds++;
    if ($rounds === 1) {
        return ['status' => 200, 'body' => json_encode(['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'calendar_list_events', 'input' => ['from_date' => '2031-03-01', 'to_date' => '2031-03-31']]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]])];
    }
    $toolResult = $payload['messages'][count($payload['messages']) - 1]['content'][0]['content'] ?? '';

    return ['status' => 200, 'body' => json_encode(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => str_contains($toolResult, 'Team sync') ? 'You have Team sync.' : 'Nothing found.', 'citations' => [['url' => 'https://example.com/a', 'title' => 'Example']]]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'server_tool_use' => ['web_search_requests' => 1]]])];
});
$loopReply = $loopClaude->reply([], 'What do I have in March 2031?', null, true, $toolbox, true);
assertTrue(str_starts_with($loopReply, 'You have Team sync.') && str_contains($loopReply, '[Example](https://example.com/a)') && $loopClaude->lastSearches === 1, 'The Assistant must use actions, then answer with its sources.');
putenv('APP_KEY');

// Contacts: private to each member, vCard import/export, the Assistant finds and messages through them.
putenv('APP_KEY=base64:' . base64_encode(random_bytes(32)));
$contactsService = new App\Services\ContactService($pdo);
$samId = $contactsService->save($teamHost, ['name' => 'Sam Accountant', 'email' => $teamMate['email'], 'phone' => '+1 (555) 010-2000', 'company' => 'Books & Co']);
$sam = $contactsService->find($teamHost, $samId);
assertTrue($sam['email'] === mb_strtolower($teamMate['email']) && (int) $sam['member_user_id'] === (int) $teamMate['id'], 'A contact with a team member\'s email must be linked to them.');
assertTrue($contactsService->find((int) $teamMate['id'], $samId) === null && $contactsService->list((int) $teamMate['id'], 'Sam') === [], 'Contacts must be private to their owner.');
$badEmail = false;
try {
    $contactsService->save($teamHost, ['name' => 'Bad', 'email' => 'not an email']);
} catch (InvalidArgumentException) {
    $badEmail = true;
}
assertTrue($badEmail, 'Contacts must check email addresses.');
$imported = $contactsService->importVcard($teamHost, "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Ada Lovelace\r\nEMAIL;TYPE=work:ada@example.org\r\nTEL:+44 20 7946 0000\r\nORG:Analytical;Engines\r\nEND:VCARD\r\nBEGIN:VCARD\r\nN:Hopper;Grace;;;\r\nEND:VCARD\r\n");
assertTrue($imported === 2 && count($contactsService->list($teamHost, 'ada')) === 1 && count($contactsService->list($teamHost, 'grace')) === 1, 'vCard files must import.');
assertTrue(str_contains($contactsService->exportVcard($teamHost), "FN:Ada Lovelace\r\nEMAIL:ada@example.org"), 'Contacts must export as a vCard file.');
$contactsService->setFavorite($teamHost, $samId, true);
assertTrue(count($contactsService->list($teamHost, '', true)) === 1, 'Favorites must be listed.');
$contactBox = new App\Services\AssistantToolbox($pdo, $teamHost);
$foundContact = json_decode($contactBox->run('contacts_find', ['name' => 'lovelace']), true);
assertTrue(($foundContact['people'][0]['email'] ?? '') === 'ada@example.org', 'The Assistant must find saved contacts.');
$addedByAi = json_decode($contactBox->run('contacts_add', ['name' => 'Bob Builder', 'phone' => '555-0100']), true);
json_decode($contactBox->run('contacts_update', ['contact_id' => $addedByAi['contact_id'], 'company' => 'Fix It Ltd']), true);
assertTrue($contactsService->find($teamHost, (int) $addedByAi['contact_id'])['company'] === 'Fix It Ltd' && $contactsService->find($teamHost, (int) $addedByAi['contact_id'])['phone'] === '555-0100', 'The Assistant must add and update contacts.');
assertTrue(str_contains((new App\Services\AssistantToolbox($pdo, (int) $teamMate['id']))->run('contacts_update', ['contact_id' => $samId, 'name' => 'Hacked']), 'not available'), 'The Assistant cannot change another member\'s contacts.');
$contactBox->run('messenger_send', ['to' => 'Sam Accountant', 'subject' => 'Receipts', 'body' => 'Sending them today.']);
$samAction = json_decode((string) $pdo->query('SELECT payload FROM ai_pending_actions ORDER BY id DESC LIMIT 1')->fetchColumn(), true);
assertTrue((int) $samAction['to_user_id'] === (int) $teamMate['id'], 'Messages can be addressed to a saved contact who is on the team.');
putenv('APP_KEY');

// Limits: members keep 4,000 characters and their token allowance; admins have neither limit.
assertTrue(App\Http\Controllers\AssistantController::MEMBER_MAX_CHARACTERS === 4000 && App\Http\Controllers\AssistantController::ADMIN_MAX_CHARACTERS >= 100000, 'Members keep the 4,000-character limit; admins can send long messages.');
putenv('APP_KEY=base64:' . base64_encode(random_bytes(32)));
$limitIntegrations = new App\Services\IntegrationConfigService($pdo, new App\Services\ApiSecretCipher());
$limitIntegrations->save('openai', ['api_key' => 'sk-limit-test']);
$broke = (int) $pdo->query('SELECT user_id FROM ai_budgets ORDER BY user_id LIMIT 1')->fetchColumn();
$pdo->prepare('UPDATE ai_budgets SET spent_tokens = budget_tokens, purchased_tokens = 0 WHERE user_id = :id')->execute(['id' => $broke]);
$imageFake = static fn (string $k, array $p): array => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==']]])];
$memberBlocked = false;
try {
    (new App\Services\AssistantImageService($limitIntegrations, new App\Services\AiBudgetService($pdo), $attachments, $imageFake))->create($broke, 'A dot');
} catch (RuntimeException) {
    $memberBlocked = true;
}
assertTrue($memberBlocked, 'A member with no tokens left cannot make pictures.');
$adminPicture = (new App\Services\AssistantImageService($limitIntegrations, null, $attachments, $imageFake))->create($broke, 'A dot');
assertTrue($adminPicture['kind'] === 'generated', 'Admins (no token budget) are never stopped by token limits.');
putenv('APP_KEY');
