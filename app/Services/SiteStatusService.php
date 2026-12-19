<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use PDO;
use RuntimeException;

/**
 * Website on/off switch, "last updated" information, and Admin → System Overview → Update
 * (redeploys the newest code on main from GitHub). Settings → Update on the builder site is
 * SitePublishService and does not use GitHub.
 */
final class SiteStatusService
{
    private const OFFLINE_KEY = 'site_offline';
    private const OFFLINE_SINCE_KEY = 'site_offline_since';
    private const REPOSITORY = 'stephenkregg/onsloai';
    private const WORKFLOW = 'deploy.yml';
    public const LIVE_BRANCH = 'main';

    /** @var \Closure(string, string, ?array): array{status: int, body: mixed} */
    private readonly \Closure $http;

    /**
     * @param (\Closure(string, string, ?array): array{status: int, body: mixed})|null $http
     *        GitHub transport (method, API path, JSON body). Tests pass a fake; null uses cURL.
     */
    public function __construct(private readonly PDO $pdo, private readonly string $root, ?\Closure $http = null)
    {
        $this->http = $http ?? fn (string $method, string $path, ?array $body): array => $this->curl($method, $path, $body);
    }

    public function isOffline(): bool
    {
        try {
            return $this->setting(self::OFFLINE_KEY) === '1';
        } catch (\PDOException) {
            return false;
        }
    }

    public function offlineSince(): ?string
    {
        return $this->isOffline() ? $this->setting(self::OFFLINE_SINCE_KEY) : null;
    }

    public function setOffline(bool $offline): void
    {
        $this->saveSetting(self::OFFLINE_KEY, $offline ? '1' : '0');
        $this->saveSetting(self::OFFLINE_SINCE_KEY, $offline ? gmdate('Y-m-d H:i:s') : '');
    }

    /** Written by the deploy workflow into deploy-info.json. @return array{commit: string, message: string, deployed_at: string}|null */
    public function lastUpdate(): ?array
    {
        $file = $this->root . '/deploy-info.json';
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || !is_string($data['deployed_at'] ?? null)) {
            return null;
        }

        return [
            'commit' => substr((string) ($data['commit'] ?? ''), 0, 7),
            'message' => (string) ($data['message'] ?? ''),
            'deployed_at' => (string) $data['deployed_at'],
        ];
    }

    public function canUpdate(): bool
    {
        return $this->token() !== null;
    }

    /** Starts the "Deploy to GoDaddy" workflow on GitHub for the newest code on main. */
    public function startUpdate(): void
    {
        $response = $this->github('POST', '/actions/workflows/' . self::WORKFLOW . '/dispatches', ['ref' => self::LIVE_BRANCH]);
        if ($response['status'] !== 204) {
            throw new RuntimeException(match ($response['status']) {
                401, 403 => 'GitHub refused the token. It needs "Actions: Read and write" on the onsloai repository.',
                404 => 'GitHub could not find the deploy workflow (or the token cannot see this repository).',
                default => 'GitHub returned HTTP ' . $response['status'] . '.',
            });
        }
    }

    /** @return array{status: int, body: mixed} */
    private function github(string $method, string $path, ?array $body = null): array
    {
        if ($this->token() === null) {
            throw new \InvalidArgumentException('Add GITHUB_DEPLOY_TOKEN to the server .env first (see docs/builder-and-update.md).');
        }

        return ($this->http)($method, $path, $body);
    }

    /** @return array{status: int, body: mixed} */
    private function curl(string $method, string $path, ?array $body): array
    {
        $curl = curl_init('https://api.github.com/repos/' . self::REPOSITORY . $path);
        if ($curl === false) {
            throw new RuntimeException('Could not contact GitHub.');
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $method === 'GET' ? 8 : 20,
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'Authorization: Bearer ' . $this->token(),
                'User-Agent: onsloai-admin',
                'X-GitHub-Api-Version: 2022-11-28',
                'Content-Type: application/json',
            ],
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        curl_setopt_array($curl, $options);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($response === false) {
            throw new RuntimeException('Could not contact GitHub: ' . $error);
        }

        return ['status' => $status, 'body' => $response === '' ? null : json_decode((string) $response, true)];
    }

    private function token(): ?string
    {
        $token = trim((string) Env::get('GITHUB_DEPLOY_TOKEN', ''));

        return $token !== '' ? $token : null;
    }

    private function setting(string $key): ?string
    {
        $statement = $this->pdo->prepare('SELECT value_text FROM platform_settings WHERE setting_key = :key');
        $statement->execute(['key' => $key]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    private function saveSetting(string $key, string $value): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare('UPDATE platform_settings SET value_text = :value, updated_at = :now WHERE setting_key = :key');
        $update->execute(['value' => $value, 'now' => $now, 'key' => $key]);
        if ($update->rowCount() === 0) {
            $this->pdo->prepare('INSERT INTO platform_settings (setting_key, value_text, updated_at) VALUES (:key, :value, :now)')
                ->execute(['key' => $key, 'value' => $value, 'now' => $now]);
        }
    }
}
