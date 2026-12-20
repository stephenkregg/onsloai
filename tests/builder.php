<?php

declare(strict_types=1);

// Website builder (admin-only): reads the repo, drafts changes, never touches secrets, saves to a claude/ branch.
$repoFiles = [
    'resources/views/home.php' => "<h1>Hello</h1>\n<p>Welcome</p>\n",
    'app/Services/Thing.php' => "<?php\n// thing\n",
    '.env' => "APP_KEY=secret\n",
    '.github/workflows/deploy.yml' => "on: push\n",
];
$gitCalls = [];
$fakeGitHub = static function (string $method, string $url, ?array $payload) use (&$repoFiles, &$gitCalls): array {
    $gitCalls[] = [$method, $url, $payload];
    if (str_contains($url, '/git/trees/main')) {
        return [200, ['tree' => array_map(static fn (string $p, string $t): array => ['type' => 'blob', 'path' => $p, 'size' => strlen($t)], array_keys($repoFiles), $repoFiles)]];
    }
    if (preg_match('#/contents/(.+)\?ref=main#', $url, $m) === 1) {
        $path = rawurldecode($m[1]);

        return isset($repoFiles[$path]) ? [200, ['content' => base64_encode($repoFiles[$path])]] : [404, null];
    }
    if (str_contains($url, '/search/code')) {
        return [200, ['items' => [['path' => 'resources/views/home.php'], ['path' => '.env']]]];
    }
    if (str_ends_with($url, '/git/ref/heads/main')) {
        return [200, ['object' => ['sha' => 'abc']]];
    }
    if (str_ends_with($url, '/git/commits/abc')) {
        return [200, ['tree' => ['sha' => 'tree1']]];
    }
    if (str_ends_with($url, '/git/trees') && $method === 'POST') {
        return [201, ['sha' => 'tree2']];
    }
    if (str_ends_with($url, '/git/commits') && $method === 'POST') {
        return [201, ['sha' => 'commit2']];
    }
    if (str_ends_with($url, '/git/refs') && $method === 'POST') {
        return [201, ['ref' => $payload['ref']]];
    }

    return [404, null];
};
$adminId = (int) $pdo->query('SELECT user_id FROM admin_users ORDER BY user_id LIMIT 1')->fetchColumn();
$builder = new App\Services\BuilderToolbox($pdo, new App\Services\GitHubRepoClient($fakeGitHub), $adminId, 'conv-9001');
$listing = json_decode($builder->run('repo_list_files', ['folder' => '']), true);
assertTrue(count($listing['files']) === 2 && !str_contains(implode(' ', $listing['files']), '.env') && !str_contains(implode(' ', $listing['files']), '.github'), 'The builder must not see secrets or the deploy workflow.');
assertTrue(str_contains($builder->run('repo_read_file', ['path' => '.env']), 'private') && str_contains($builder->run('repo_read_file', ['path' => '../.env']), 'not allowed'), 'The builder must never read .env.');
assertTrue(json_decode($builder->run('repo_search', ['text' => 'Hello']), true)['files'] === ['resources/views/home.php'], 'Search results must hide private files.');
assertTrue(str_contains($builder->run('repo_write_file', ['path' => '.github/workflows/deploy.yml', 'content' => 'evil']), 'cannot change')
    && str_contains($builder->run('repo_write_file', ['path' => 'var/garwin.sqlite', 'content' => 'x']), 'cannot change'), 'The builder must never change the deploy workflow or server data.');
assertTrue(str_contains($builder->run('repo_edit_file', ['path' => 'resources/views/home.php', 'old_text' => 'Nope', 'new_text' => 'x']), 'not found'), 'Edits must match the file exactly.');
$builder->run('repo_edit_file', ['path' => 'resources/views/home.php', 'old_text' => '<h1>Hello</h1>', 'new_text' => '<h1>Hello, ONSLO</h1>']);
$builder->run('repo_write_file', ['path' => 'public/assets/js/new.js', 'content' => "console.log('hi');\n"]);
$builder->run('repo_delete_file', ['path' => 'app/Services/Thing.php']);
$read = json_decode($builder->run('repo_read_file', ['path' => 'resources/views/home.php']), true);
assertTrue(str_contains($read['text'], '1	<h1>Hello, ONSLO</h1>'), 'Reading a file must show the drafted change.');
assertTrue($repoFiles['resources/views/home.php'] === "<h1>Hello</h1>\n<p>Welcome</p>\n" && count(array_filter($gitCalls, static fn (array $c): bool => $c[0] !== 'GET')) === 0, 'Drafting must not change GitHub.');
assertTrue(count($builder->drafts()) === 3, 'Every drafted file must be listed for review.');
$diff = App\Services\BuilderToolbox::diff("<h1>Hello</h1>\n<p>Welcome</p>\n", "<h1>Hello, ONSLO</h1>\n<p>Welcome</p>\n");
assertTrue($diff[0] === ['-', '<h1>Hello</h1>'] && $diff[1] === ['+', '<h1>Hello, ONSLO</h1>'], 'The review must show what changed.');
$branch = $builder->saveToGitHub('Friendlier heading');
$treeCall = array_values(array_filter($gitCalls, static fn (array $c): bool => $c[0] === 'POST' && str_ends_with($c[1], '/git/trees')))[0][2];
$refCall = array_values(array_filter($gitCalls, static fn (array $c): bool => $c[0] === 'POST' && str_ends_with($c[1], '/git/refs')))[0][2];
assertTrue(
    str_starts_with($branch, 'claude/builder-') && $refCall['ref'] === 'refs/heads/' . $branch
        && count($treeCall['tree']) === 3 && in_array(['path' => 'app/Services/Thing.php', 'mode' => '100644', 'type' => 'blob', 'sha' => null], $treeCall['tree'], true),
    'Saving must make one commit on a new claude/ branch, never on main.'
);
assertTrue($builder->drafts() === [], 'Saved drafts are cleared.');
assertTrue(count(array_filter($gitCalls, static fn (array $c): bool => $c[0] !== 'GET' && str_contains($c[1], 'heads/main'))) === 0, 'The builder must never write to main.');
assertTrue(str_contains($builder->run('run_command', ['command' => 'ls']), 'not available'), 'The builder cannot run commands.');
$formatted = App\Services\AssistantFormatter::parts("Ready.\n<builder key=\"conv-9001\"/>");
assertTrue($formatted[1] === ['type' => 'builder', 'key' => 'conv-9001'], 'Answers must carry the review card.');
