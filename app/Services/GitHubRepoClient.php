<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use Closure;
use RuntimeException;

/** Reads the onsloai repository on GitHub and saves changes to a new claude/ branch (never to main). */
final class GitHubRepoClient
{
    public const REPOSITORY = 'stephenkregg/onsloai';
    private readonly Closure $requester;
    /** @var array<string, array{0: int, 1: mixed}> */
    private array $cache = [];

    public function __construct(?Closure $requester = null)
    {
        $this->requester = $requester ?? $this->send(...);
    }

    public function configured(): bool
    {
        return trim((string) Env::get('GITHUB_DEPLOY_TOKEN', '')) !== '';
    }

    /** @return list<array{path: string, size: int}> every file on main */
    public function tree(): array
    {
        [$status, $body] = $this->get('/git/trees/main?recursive=1');
        if ($status !== 200 || !is_array($body['tree'] ?? null)) {
            throw new RuntimeException($this->error($status));
        }
        $files = [];
        foreach ($body['tree'] as $item) {
            if (($item['type'] ?? '') === 'blob') {
                $files[] = ['path' => (string) $item['path'], 'size' => (int) ($item['size'] ?? 0)];
            }
        }

        return $files;
    }

    /** File text on main, or null if it does not exist. */
    public function read(string $path): ?string
    {
        [$status, $body] = $this->get('/contents/' . $this->encodePath($path) . '?ref=main');
        if ($status === 404) {
            return null;
        }
        if ($status !== 200 || !is_string($body['content'] ?? null)) {
            throw new RuntimeException($status === 200 ? 'That path is a folder, not a file.' : $this->error($status));
        }

        return (string) base64_decode(str_replace("\n", '', $body['content']));
    }

    /** @return list<string> paths whose text contains the words (GitHub code search on main) */
    public function search(string $text): array
    {
        [$status, $body] = $this->request('GET', 'https://api.github.com/search/code?per_page=30&q=' . rawurlencode($text . ' repo:' . self::REPOSITORY));
        if ($status !== 200) {
            throw new RuntimeException($status === 422 ? 'Search needs simpler words.' : $this->error($status));
        }

        return array_values(array_map(static fn (array $item): string => (string) $item['path'], is_array($body['items'] ?? null) ? $body['items'] : []));
    }

    /**
     * Saves file changes as one commit on a new branch made from main.
     * @param array<string, string|null> $changes path => new text (null deletes the file)
     */
    public function commitToNewBranch(string $branch, string $message, array $changes): string
    {
        if (preg_match('#\Aclaude/[a-z0-9][a-z0-9._-]{2,60}\z#', $branch) !== 1) {
            throw new RuntimeException('Builder branches must be named claude/...');
        }
        [$status, $ref] = $this->request('GET', $this->repo('/git/ref/heads/main'));
        if ($status !== 200) {
            throw new RuntimeException($this->error($status));
        }
        $head = (string) $ref['object']['sha'];
        [$status, $commit] = $this->request('GET', $this->repo('/git/commits/' . $head));
        if ($status !== 200) {
            throw new RuntimeException($this->error($status));
        }
        $tree = [];
        foreach ($changes as $path => $text) {
            $tree[] = $text === null
                ? ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => null]
                : ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'content' => $text];
        }
        [$status, $newTree] = $this->request('POST', $this->repo('/git/trees'), ['base_tree' => $commit['tree']['sha'], 'tree' => $tree]);
        if ($status !== 201) {
            throw new RuntimeException('GitHub did not accept the files (' . $this->error($status) . ').');
        }
        [$status, $newCommit] = $this->request('POST', $this->repo('/git/commits'), ['message' => $message, 'tree' => $newTree['sha'], 'parents' => [$head]]);
        if ($status !== 201) {
            throw new RuntimeException('GitHub did not accept the commit (' . $this->error($status) . ').');
        }
        [$status] = $this->request('POST', $this->repo('/git/refs'), ['ref' => 'refs/heads/' . $branch, 'sha' => $newCommit['sha']]);
        if ($status !== 201) {
            throw new RuntimeException($status === 422 ? 'A branch called ' . $branch . ' already exists.' : $this->error($status));
        }

        return (string) $newCommit['sha'];
    }

    private function get(string $path): array
    {
        return $this->cache[$path] ??= $this->request('GET', $this->repo($path));
    }

    private function repo(string $path): string
    {
        return 'https://api.github.com/repos/' . self::REPOSITORY . $path;
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** @return array{0: int, 1: mixed} */
    private function request(string $method, string $url, ?array $payload = null): array
    {
        // The token is read only here on the server; it is never shown to the AI.
        return ($this->requester)($method, $url, $payload);
    }

    private function error(int $status): string
    {
        return match ($status) {
            401, 403 => 'GitHub refused GITHUB_DEPLOY_TOKEN. It needs "Contents: Read and write" on the onsloai repository.',
            404 => 'GitHub could not find that (or the token cannot see the repository).',
            default => 'GitHub returned HTTP ' . $status . '.',
        };
    }

    /** @return array{0: int, 1: mixed} */
    private function send(string $method, string $url, ?array $payload): array
    {
        $token = trim((string) Env::get('GITHUB_DEPLOY_TOKEN', ''));
        if ($token === '') {
            throw new RuntimeException('Add GITHUB_DEPLOY_TOKEN to the server .env first (the same one Receive Claude uses).');
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'Authorization: Bearer ' . $token,
                'User-Agent: onsloai-builder',
                'X-GitHub-Api-Version: 2022-11-28',
                'Content-Type: application/json',
            ],
        ]);
        if ($payload !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($body === false) {
            throw new RuntimeException('Could not contact GitHub: ' . $error);
        }

        return [$status, json_decode((string) $body, true)];
    }
}
