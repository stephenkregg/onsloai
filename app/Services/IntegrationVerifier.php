<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

final class IntegrationVerifier
{
    public function verify(string $provider, array $credentials): array
    {
        if ($provider === 'cloudflare_r2') {
            return $this->verifyCloudflareR2($credentials);
        }

        [$url, $headers, $username, $password] = match ($provider) {
            'stripe' => [
                'https://api.stripe.com/v1/account',
                [],
                $credentials['secret_key'] ?? '',
                '',
            ],
            'resend' => [
                'https://api.resend.com/domains',
                ['Authorization: Bearer ' . ($credentials['api_key'] ?? '')],
                null,
                null,
            ],
            'openai' => [
                'https://api.openai.com/v1/models',
                ['Authorization: Bearer ' . ($credentials['api_key'] ?? '')],
                null,
                null,
            ],
            'claude' => [
                'https://api.anthropic.com/v1/models?limit=1',
                [
                    'x-api-key: ' . ($credentials['api_key'] ?? ''),
                    'anthropic-version: 2023-06-01',
                ],
                null,
                null,
            ],
            'twilio' => [
                'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($credentials['account_sid'] ?? '') . '.json',
                [],
                $credentials['account_sid'] ?? '',
                $credentials['auth_token'] ?? '',
            ],
            default => throw new \InvalidArgumentException('Unknown provider.'),
        };

        $request = curl_init($url);
        if ($request === false) {
            throw new RuntimeException('Unable to initialize the provider connection check.');
        }

        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'OnsloAI-Integration-Check/1.0',
        ]);
        if ($username !== null) {
            curl_setopt($request, CURLOPT_USERPWD, $username . ':' . $password);
            curl_setopt($request, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        }

        $response = curl_exec($request);
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        $errorNumber = curl_errno($request);
        curl_close($request);

        if ($response === false || $errorNumber !== 0) {
            return ['success' => false, 'message' => 'Could not connect to the provider. Check network and TLS configuration.'];
        }
        if ($status < 200 || $status >= 300) {
            return ['success' => false, 'message' => "Provider returned HTTP {$status}; check the credentials and API permissions."];
        }

        if ($provider === 'resend') {
            $domain = strtolower(substr(strrchr((string) $credentials['from_email'], '@') ?: '', 1));
            try {
                $payload = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return [
                    'success' => false,
                    'message' => 'The provider returned an invalid response while validating the sender domain.',
                ];
            }
            $verifiedDomain = is_array($payload)
                && isset($payload['data'])
                && is_array($payload['data'])
                && count(array_filter(
                    $payload['data'],
                    static fn (mixed $entry): bool => is_array($entry)
                        && strtolower((string) ($entry['name'] ?? '')) === $domain
                        && strtolower((string) ($entry['status'] ?? '')) === 'verified'
                )) > 0;
            if (!$verifiedDomain) {
                return [
                    'success' => false,
                    'message' => 'Resend accepted the API key, but the sender domain is not verified there.',
                ];
            }

            return ['success' => true, 'message' => 'Resend API key and sender domain verified successfully.'];
        }

        if ($provider === 'stripe') {
            return [
                'success' => true,
                'message' => 'Stripe secret key accepted. Publishable and webhook values were format-checked, not API-tested.',
            ];
        }

        if ($provider === 'twilio') {
            try {
                $payload = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return ['success' => false, 'message' => 'Twilio returned an invalid account response.'];
            }
            if (!is_array($payload) || !hash_equals((string) $credentials['account_sid'], (string) ($payload['sid'] ?? ''))) {
                return ['success' => false, 'message' => 'Twilio account verification did not match the configured SID.'];
            }

            return ['success' => true, 'message' => 'Twilio account credentials verified successfully.'];
        }

        if ($provider === 'claude') {
            return ['success' => true, 'message' => 'Claude API key verified successfully.'];
        }

        return ['success' => true, 'message' => 'OpenAI API key accepted.'];
    }

    /** @param array<string, string> $credentials
     *  @return array{success: bool, message: string}
     */
    private function verifyCloudflareR2(array $credentials): array
    {
        $accountId = strtolower($credentials['account_id'] ?? '');
        $accessKeyId = $credentials['access_key_id'] ?? '';
        $secretAccessKey = $credentials['secret_access_key'] ?? '';
        $bucketName = $credentials['bucket_name'] ?? '';
        if (preg_match('/\A[a-f0-9]{32}\z/', $accountId) !== 1
            || $accessKeyId === '' || $secretAccessKey === ''
            || preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/', $bucketName) !== 1) {
            return ['success' => false, 'message' => 'Enter a valid account ID, R2 access key, secret, and bucket name.'];
        }

        $host = $accountId . '.r2.cloudflarestorage.com';
        $path = '/' . $bucketName;
        $query = 'list-type=2&max-keys=1';
        $url = 'https://' . $host . $path . '?' . $query;
        $timestamp = gmdate('Ymd\THis\Z');
        $date = substr($timestamp, 0, 8);
        $payloadHash = hash('sha256', '');
        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $canonicalHeaders = "host:{$host}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$timestamp}\n";
        $canonicalRequest = "GET\n{$path}\n{$query}\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
        $scope = $date . '/auto/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n{$timestamp}\n{$scope}\n" . hash('sha256', $canonicalRequest);
        $dateKey = hash_hmac('sha256', $date, 'AWS4' . $secretAccessKey, true);
        $regionKey = hash_hmac('sha256', 'auto', $dateKey, true);
        $serviceKey = hash_hmac('sha256', 's3', $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $authorization = 'AWS4-HMAC-SHA256 Credential=' . $accessKeyId . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;

        $request = curl_init($url);
        if ($request === false) {
            throw new RuntimeException('Unable to initialize the Cloudflare R2 connection check.');
        }
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => [
                'Host: ' . $host,
                'x-amz-content-sha256: ' . $payloadHash,
                'x-amz-date: ' . $timestamp,
                'Authorization: ' . $authorization,
            ],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'OnsloAI-Integration-Check/1.0',
        ]);
        $response = curl_exec($request);
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        $errorNumber = curl_errno($request);
        curl_close($request);
        if ($response === false || $errorNumber !== 0) {
            return ['success' => false, 'message' => 'Could not connect to Cloudflare R2. Check network and TLS configuration.'];
        }
        if ($status < 200 || $status >= 300) {
            return ['success' => false, 'message' => "Cloudflare R2 returned HTTP {$status}; check the bucket and object-read permissions."];
        }

        return ['success' => true, 'message' => 'Cloudflare R2 credentials and bucket access verified successfully.'];
    }
}
