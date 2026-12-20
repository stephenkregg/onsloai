<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use Closure;
use RuntimeException;

/** Assistant replies from Anthropic's Claude Messages API. */
final class ClaudeChatService
{
    public const DEFAULT_MODEL = 'claude-haiku-5-5';
    private const SYSTEM_PROMPT = 'You are ONSLO AI Assistant. Be helpful, accurate, and concise.';

    private readonly Closure $requester;

    /**
     * @param null|Closure(string, array<string, mixed>): array{status: int, body: string} $requester
     */
    public function __construct(
        private readonly IntegrationConfigService $integrationConfigs,
        ?Closure $requester = null,
        private readonly ?AiBudgetService $budgetService = null,
        private readonly ?int $userId = null
    ) {
        $this->requester = $requester ?? $this->sendRequest(...);
    }

    /** Model from CLAUDE_MODEL in .env, or the default. */
    public static function model(): string
    {
        $model = trim((string) Env::get('CLAUDE_MODEL', ''));

        return $model !== '' ? $model : self::DEFAULT_MODEL;
    }

    /**
     * @param list<array{role: string, content: string}> $history
     * @param array{blocks: list<array<string, mixed>>, notes: list<string>, tokens: int}|null $attachments
     */
    public function reply(array $history, string $prompt, ?array $attachments = null, bool $formatted = false): string
    {
        $credentials = $this->integrationConfigs->requiredCredentials('claude');
        if ($attachments !== null && $attachments['notes'] !== []) {
            $prompt .= "\n\n(" . implode(' ', $attachments['notes']) . ')';
        }
        $messages = $this->buildMessages($history, $prompt);
        if ($attachments !== null && $attachments['blocks'] !== []) {
            $last = count($messages) - 1;
            $messages[$last]['content'] = [...$attachments['blocks'], ['type' => 'text', 'text' => $messages[$last]['content']]];
        }

        $reservationId = null;
        if ($this->budgetService !== null && $this->userId !== null) {
            $estimatedTokens = $this->budgetService->estimateRequestTokens($history, $prompt) + ($attachments['tokens'] ?? 0) + ($formatted ? 3000 : 0);
            $reservationId = $this->budgetService->reserve($this->userId, $estimatedTokens);
            if ($reservationId === null) {
                throw new RuntimeException('You have used your available AI tokens. Purchase a token package or try again when your monthly allowance refreshes.');
            }
        }

        try {
            $result = ($this->requester)($credentials['api_key'], [
                'model' => self::model(),
                'max_tokens' => $formatted ? 4000 : 1000,
                'system' => $formatted ? self::SYSTEM_PROMPT . "\n\n" . AssistantFormatter::INSTRUCTIONS : self::SYSTEM_PROMPT,
                'messages' => $messages,
            ]);
        } catch (RuntimeException $exception) {
            $this->release($reservationId);
            throw $exception;
        }

        if ($result['status'] < 200 || $result['status'] >= 300) {
            $this->release($reservationId);
            if (stripos($result['body'], 'credit balance') !== false) {
                throw new RuntimeException('The Assistant is out of credit. The site owner needs to add funds to the Claude account (Claude Console → Billing).');
            }
            $message = match ($result['status']) {
                401, 403 => 'The AI provider rejected its configured API key. Contact the administrator.',
                429, 529 => 'The AI provider is busy right now. Please try again shortly.',
                default => 'The AI provider could not complete your request. Please try again later.',
            };
            throw new RuntimeException($message);
        }

        try {
            $response = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->release($reservationId);
            throw new RuntimeException('The AI provider returned an empty or invalid response.');
        }

        $content = '';
        foreach (is_array($response['content'] ?? null) ? $response['content'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $content .= $block['text'];
            }
        }
        if (trim($content) === '') {
            $this->release($reservationId);
            throw new RuntimeException('The AI provider returned an empty or invalid response.');
        }

        if ($this->budgetService !== null && $this->userId !== null && $reservationId !== null) {
            $usage = $response['usage'] ?? [];
            if (!is_array($usage) || !is_int($usage['input_tokens'] ?? null)
                || !is_int($usage['output_tokens'] ?? null)
                || $usage['input_tokens'] < 0 || $usage['output_tokens'] < 0) {
                $this->release($reservationId);
                throw new RuntimeException('The AI provider did not return valid token usage data.');
            }
            $this->budgetService->settle(
                $this->userId,
                $reservationId,
                $usage['input_tokens'] + $usage['output_tokens']
            );
        }

        return trim($content);
    }

    /**
     * Claude expects the conversation to start with the user and to alternate,
     * so leading assistant turns are dropped and back-to-back turns are joined.
     *
     * @param list<array{role: string, content: string}> $history
     * @return list<array{role: string, content: string}>
     */
    private function buildMessages(array $history, string $prompt): array
    {
        $messages = [];
        foreach ([...$history, ['role' => 'user', 'content' => $prompt]] as $message) {
            if (!in_array($message['role'] ?? null, ['user', 'assistant'], true)
                || !is_string($message['content'] ?? null)) {
                throw new \InvalidArgumentException('Conversation history is invalid.');
            }
            if (trim($message['content']) === '') {
                continue;
            }
            if ($messages === [] && $message['role'] !== 'user') {
                continue;
            }
            $last = count($messages) - 1;
            if ($last >= 0 && $messages[$last]['role'] === $message['role']) {
                $messages[$last]['content'] .= "\n\n" . $message['content'];
                continue;
            }
            $messages[] = ['role' => $message['role'], 'content' => $message['content']];
        }

        return $messages;
    }

    private function release(?string $reservationId): void
    {
        if ($this->budgetService !== null && $this->userId !== null && $reservationId !== null) {
            $this->budgetService->release($this->userId, $reservationId);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, body: string}
     */
    private function sendRequest(string $apiKey, array $payload): array
    {
        $request = curl_init(rtrim((string) (Env::get('CLAUDE_API_BASE', '') ?: 'https://api.anthropic.com'), '/') . '/v1/messages');
        if ($request === false) {
            throw new RuntimeException('Unable to initialize the AI provider connection.');
        }

        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => [
                'x-api-key: ' . $apiKey,
                'anthropic-version: 2023-06-01',
                'Content-Type: application/json',
            ],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'OnsloAI-Assistant/1.0',
        ]);
        $body = curl_exec($request);
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        $errorNumber = curl_errno($request);
        curl_close($request);

        if ($body === false || $errorNumber !== 0) {
            throw new RuntimeException('Could not connect to the AI provider. Please try again later.');
        }

        return ['status' => $status, 'body' => $body];
    }
}
