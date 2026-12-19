<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

final class IntegrationConfigService
{
    private const DEFINITIONS = [
        'stripe' => [
            'label' => 'Stripe',
            'fields' => [
                'secret_key' => ['label' => 'Secret key', 'type' => 'password'],
                'publishable_key' => ['label' => 'Publishable key', 'type' => 'text'],
                'webhook_secret' => ['label' => 'Webhook signing secret', 'type' => 'password'],
            ],
        ],
        'resend' => [
            'label' => 'Resend',
            'fields' => [
                'api_key' => ['label' => 'API key', 'type' => 'password'],
                'from_email' => ['label' => 'Verified sender email', 'type' => 'email'],
            ],
        ],
        'openai' => [
            'label' => 'OpenAI',
            'fields' => [
                'api_key' => ['label' => 'API key', 'type' => 'password'],
            ],
        ],
        'claude' => [
            'label' => 'Claude (Anthropic)',
            'fields' => [
                'api_key' => ['label' => 'API key', 'type' => 'password'],
            ],
        ],
        'cloudflare_r2' => [
            'label' => 'Cloudflare R2',
            'fields' => [
                'account_id' => ['label' => 'Account ID', 'type' => 'text'],
                'access_key_id' => ['label' => 'Access key ID', 'type' => 'text'],
                'secret_access_key' => ['label' => 'Secret access key', 'type' => 'password'],
                'bucket_name' => ['label' => 'Bucket name', 'type' => 'text'],
            ],
        ],
        'twilio' => [
            'label' => 'Twilio',
            'fields' => [
                'account_sid' => ['label' => 'Account SID', 'type' => 'text'],
                'auth_token' => ['label' => 'Auth token', 'type' => 'password'],
                'messaging_service_sid' => ['label' => 'Messaging Service SID', 'type' => 'text'],
            ],
        ],
    ];

    /**
     * Credentials that may also come from the environment (.env or .env.deploy).
     * A value set here overrides the one saved in Admin -> Settings.
     */
    private const ENV_FALLBACKS = [
        'stripe' => [
            'secret_key' => ['STRIPE_SECRET_KEY', 'STRIPE_SECRET'],
            'publishable_key' => ['STRIPE_PUBLISHABLE_KEY', 'STRIPE_PUBLIC_KEY', 'STRIPE_KEY'],
            'webhook_secret' => ['STRIPE_WEBHOOK_SECRET', 'STRIPE_WEBHOOK_SIGNING_SECRET'],
        ],
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly ApiSecretCipher $cipher
    ) {
    }

    /** @return array<string, array{label: string, fields: array<string, array{label: string, type: string}>}> */
    public static function definitions(): array
    {
        return self::DEFINITIONS;
    }

    /**
     * Saved credentials with any environment values laid over them.
     *
     * @return array<string, string>
     */
    public function credentials(string $provider): array
    {
        $this->definition($provider);
        $fromEnvironment = $this->environmentCredentials($provider);
        $complete = $fromEnvironment !== []
            && count($fromEnvironment) === count(self::DEFINITIONS[$provider]['fields']);

        try {
            $stored = $this->storedCredentials($provider);
        } catch (RuntimeException $exception) {
            // Saved values can't be read (for example APP_KEY changed), but the
            // environment supplies everything, so billing can still work.
            if (!$complete) {
                throw $exception;
            }
            $stored = [];
        }

        return array_merge($stored, $fromEnvironment);
    }

    /** True when every field for this provider is set in the environment. */
    public function usesEnvironment(string $provider): bool
    {
        $this->definition($provider);

        return count($this->environmentCredentials($provider)) === count(self::DEFINITIONS[$provider]['fields']);
    }

    /** @return array<string, string> */
    private function environmentCredentials(string $provider): array
    {
        $values = [];
        foreach (self::ENV_FALLBACKS[$provider] ?? [] as $field => $names) {
            foreach ($names as $name) {
                $value = trim((string) \App\Support\Env::get($name, ''));
                if ($value !== '') {
                    $values[$field] = $value;
                    break;
                }
            }
        }

        return $values;
    }

    /** @return array<string, string> */
    private function storedCredentials(string $provider): array
    {
        $statement = $this->pdo->prepare(
            'SELECT credentials_json FROM integration_configs WHERE provider_key = :provider_key'
        );
        $statement->execute(['provider_key' => $provider]);
        $encoded = $statement->fetchColumn();

        if (!is_string($encoded)) {
            return [];
        }

        $encrypted = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($encrypted)) {
            throw new RuntimeException('Stored provider configuration is invalid.');
        }

        $credentials = [];
        foreach ($encrypted as $field => $value) {
            if (!is_string($field) || !is_string($value)) {
                throw new RuntimeException('Stored provider configuration is invalid.');
            }
            $credentials[$field] = $this->cipher->decrypt($value);
        }

        return $credentials;
    }

    public function save(string $provider, array $input): void
    {
        $definition = $this->definition($provider);
        try {
            $existing = $this->storedCredentials($provider);
        } catch (RuntimeException) {
            // Saved values can't be read any more (APP_KEY changed): start over with what's entered now.
            $existing = [];
        }
        $credentials = $existing;
        $changed = false;

        foreach ($definition['fields'] as $field => $metadata) {
            $value = $input[$field] ?? '';
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Invalid provider configuration value.');
            }

            $value = trim($value);
            if ($value === '') {
                continue;
            }
            if (strlen($value) > 4096) {
                throw new \InvalidArgumentException('Provider credentials are too long.');
            }
            if ($metadata['type'] === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Enter a valid sender email address.');
            }
            if ($provider === 'twilio' && $field === 'account_sid'
                && preg_match('/\AAC[0-9a-fA-F]{32}\z/', $value) !== 1) {
                throw new \InvalidArgumentException('Enter a valid Twilio Account SID.');
            }
            if ($provider === 'twilio' && $field === 'messaging_service_sid'
                && preg_match('/\AMG[0-9a-fA-F]{32}\z/', $value) !== 1) {
                throw new \InvalidArgumentException('Enter a valid Twilio Messaging Service SID.');
            }
            if ($provider === 'cloudflare_r2' && $field === 'account_id'
                && preg_match('/\A[a-f0-9]{32}\z/i', $value) !== 1) {
                throw new \InvalidArgumentException('Enter a valid Cloudflare account ID.');
            }
            if ($provider === 'cloudflare_r2' && $field === 'bucket_name'
                && preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/', $value) !== 1) {
                throw new \InvalidArgumentException('Enter a valid Cloudflare R2 bucket name.');
            }
            if (($existing[$field] ?? null) !== $value) {
                $changed = true;
            }
            $credentials[$field] = $value;
        }

        if ($credentials === []) {
            if (!$this->usesEnvironment($provider)) {
                throw new \InvalidArgumentException('Enter provider credentials before saving.');
            }
            // Keys come from .env: keep a row so "Save & verify" can record the result.
            if (!$this->hasProvider($provider)) {
                $this->pdo->prepare(
                    'INSERT INTO integration_configs (provider_key, credentials_json, updated_at)
                     VALUES (:provider_key, :credentials_json, :updated_at)'
                )->execute([
                    'provider_key' => $provider,
                    'credentials_json' => '{}',
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }

            return;
        }

        $encrypted = [];
        foreach ($credentials as $field => $value) {
            $encrypted[$field] = $this->cipher->encrypt($value);
        }
        $json = json_encode($encrypted, JSON_THROW_ON_ERROR);
        $now = gmdate('Y-m-d H:i:s');
        $exists = $this->hasProvider($provider);

        if ($exists) {
            $statement = $this->pdo->prepare(
                'UPDATE integration_configs
                 SET credentials_json = :credentials_json,
                     verified_at = :verified_at,
                     last_tested_at = :last_tested_at,
                     last_test_message = :last_test_message,
                     updated_at = :updated_at
                 WHERE provider_key = :provider_key'
            );
            $statement->execute([
                'credentials_json' => $json,
                'verified_at' => $changed ? null : $this->value($provider, 'verified_at'),
                'last_tested_at' => $changed ? null : $this->value($provider, 'last_tested_at'),
                'last_test_message' => $changed ? null : $this->value($provider, 'last_test_message'),
                'updated_at' => $now,
                'provider_key' => $provider,
            ]);

            return;
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO integration_configs (provider_key, credentials_json, updated_at)
             VALUES (:provider_key, :credentials_json, :updated_at)'
        );
        $statement->execute([
            'provider_key' => $provider,
            'credentials_json' => $json,
            'updated_at' => $now,
        ]);
    }

    /** @return list<array{key: string, label: string, configured: bool, verified_at: ?string, last_tested_at: ?string, last_test_message: ?string, configured_fields: list<string>, from_environment: bool}> */
    public function statuses(): array
    {
        $statuses = [];
        foreach (self::DEFINITIONS as $provider => $definition) {
            try {
                $credentials = $this->credentials($provider);
            } catch (RuntimeException) {
                // Unreadable saved keys show as "Not configured" so they can be entered again.
                $credentials = [];
            }
            $row = $this->row($provider);
            $configuredFields = [];
            foreach ($definition['fields'] as $field => $_metadata) {
                if (isset($credentials[$field]) && $credentials[$field] !== '') {
                    $configuredFields[] = $field;
                }
            }

            $statuses[] = [
                'key' => $provider,
                'label' => $definition['label'],
                'configured' => count($configuredFields) === count($definition['fields']),
                'verified_at' => $row['verified_at'] ?? null,
                'last_tested_at' => $row['last_tested_at'] ?? null,
                'last_test_message' => $row['last_test_message'] ?? null,
                'configured_fields' => $configuredFields,
                'from_environment' => $this->usesEnvironment($provider),
            ];
        }

        return $statuses;
    }

    public function recordTest(string $provider, bool $success, string $message): void
    {
        $this->definition($provider);
        $statement = $this->pdo->prepare(
            'UPDATE integration_configs
             SET verified_at = :verified_at,
                 last_tested_at = :last_tested_at,
                 last_test_message = :last_test_message,
                 updated_at = :updated_at
             WHERE provider_key = :provider_key'
        );
        $now = gmdate('Y-m-d H:i:s');
        $statement->execute([
            'verified_at' => $success ? $now : null,
            'last_tested_at' => $now,
            'last_test_message' => mb_substr($message, 0, 255),
            'updated_at' => $now,
            'provider_key' => $provider,
        ]);
    }

    /** @return array<string, string> */
    public function requiredCredentials(string $provider): array
    {
        $definition = $this->definition($provider);
        $credentials = $this->credentials($provider);
        foreach ($definition['fields'] as $field => $metadata) {
            if (!isset($credentials[$field]) || $credentials[$field] === '') {
                throw new \InvalidArgumentException("Complete {$metadata['label']} before testing {$definition['label']}.");
            }
        }

        if ($provider === 'stripe') {
            $secretMode = [];
            $publishableMode = [];
            if (!preg_match('/\A(?:sk|rk)_(test|live)_[A-Za-z0-9_]+\z/', $credentials['secret_key'], $secretMode)
                || !preg_match('/\Apk_(test|live)_[A-Za-z0-9_]+\z/', $credentials['publishable_key'], $publishableMode)
                || !str_starts_with($credentials['webhook_secret'], 'whsec_')
                || $secretMode[1] !== $publishableMode[1]) {
                throw new \InvalidArgumentException(
                    'Use valid Stripe key formats, matching test/live modes, and a whsec_ webhook signing secret.'
                );
            }
        }

        return $credentials;
    }

    private function definition(string $provider): array
    {
        if (!isset(self::DEFINITIONS[$provider])) {
            throw new \InvalidArgumentException('Unknown provider.');
        }

        return self::DEFINITIONS[$provider];
    }

    private function hasProvider(string $provider): bool
    {
        return $this->row($provider) !== null;
    }

    private function row(string $provider): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT verified_at, last_tested_at, last_test_message
             FROM integration_configs WHERE provider_key = :provider_key'
        );
        $statement->execute(['provider_key' => $provider]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    private function value(string $provider, string $field): ?string
    {
        $row = $this->row($provider);
        $value = $row[$field] ?? null;

        return is_string($value) ? $value : null;
    }
}
