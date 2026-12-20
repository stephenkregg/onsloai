<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use Closure;
use RuntimeException;

/**
 * Makes pictures the Assistant is asked for, with OpenAI's image API (the OpenAI key in
 * Admin → Settings → Integrations). Each picture uses 2,000 of the member's AI tokens.
 */
final class AssistantImageService
{
    public const TOKENS_PER_IMAGE = 2000;
    private readonly Closure $requester;

    public function __construct(
        private readonly IntegrationConfigService $integrations,
        private readonly ?AiBudgetService $budget,
        private readonly AssistantAttachmentService $attachments,
        ?Closure $requester = null
    ) {
        $this->requester = $requester ?? $this->send(...);
    }

    public function available(): bool
    {
        return ($this->integrations->credentials('openai')['api_key'] ?? '') !== '';
    }

    /** Returns the saved picture's attachment row. */
    public function create(int $userId, string $prompt): array
    {
        $key = (string) ($this->integrations->credentials('openai')['api_key'] ?? '');
        if ($key === '') {
            throw new RuntimeException('Creating pictures needs an OpenAI key in Admin → Settings → Integrations.');
        }
        // Admins (no budget service) have no token limit.
        $reservation = $this->budget?->reserve($userId, self::TOKENS_PER_IMAGE);
        if ($this->budget !== null && $reservation === null) {
            throw new RuntimeException('You have used your available AI tokens, so the picture was not made.');
        }
        try {
            $model = trim((string) Env::get('OPENAI_IMAGE_MODEL', '')) ?: 'gpt-image-1';
            $result = ($this->requester)($key, ['model' => $model, 'prompt' => mb_substr($prompt, 0, 3000), 'size' => '1024x1024', 'n' => 1]);
            $data = json_decode($result['body'], true);
            $b64 = is_array($data) ? ($data['data'][0]['b64_json'] ?? null) : null;
            if ($result['status'] < 200 || $result['status'] >= 300 || !is_string($b64)) {
                throw new RuntimeException('The picture could not be made right now. Please try again.');
            }
            $file = tempnam(sys_get_temp_dir(), 'onslo-img-');
            file_put_contents($file, base64_decode($b64));
            try {
                $row = $this->attachments->keep($userId, $file, 'onslo-picture-' . gmdate('Ymd-His') . '.png', 'generated', $prompt);
            } finally {
                @unlink($file);
            }
            if ($reservation !== null) {
                $this->budget?->settle($userId, $reservation, self::TOKENS_PER_IMAGE);
            }

            return $row;
        } catch (\Throwable $exception) {
            if ($reservation !== null) {
                $this->budget?->release($userId, $reservation);
            }
            throw $exception instanceof RuntimeException ? $exception : new RuntimeException('The picture could not be made right now.');
        }
    }

    /** @return array{status: int, body: string} */
    private function send(string $apiKey, array $payload): array
    {
        $request = curl_init(rtrim((string) (Env::get('OPENAI_API_BASE', '') ?: 'https://api.openai.com'), '/') . '/v1/images/generations');
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($request);
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        curl_close($request);
        if (!is_string($body)) {
            throw new RuntimeException('Could not reach the picture service. Please try again later.');
        }

        return ['status' => $status, 'body' => $body];
    }
}
