<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Sends emails through Resend, if Resend is set up in Super Admin → Settings → API Keys.
 * Plain text always goes out; an optional HTML version is sent alongside it for clients that show HTML.
 */
final class MailService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Returns "sent", "email not set up", or "failed: …". Never throws. */
    public function send(string $to, string $subject, string $text, ?string $html = null): string
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || str_ends_with(strtolower($to), '.invalid')) {
            return 'not sent (no real email address)';
        }
        try {
            $credentials = (new IntegrationConfigService($this->pdo, new ApiSecretCipher()))->credentials('resend');
        } catch (\Throwable) {
            return 'email not set up';
        }
        $apiKey = (string) ($credentials['api_key'] ?? '');
        $from = (string) ($credentials['from_email'] ?? '');
        if ($apiKey === '' || $from === '' || !function_exists('curl_init')) {
            return 'email not set up';
        }
        if (\App\Support\Env::get('MAIL_DRIVER', '') === 'log') {
            // Tests and local copies: record the email instead of sending it.
            error_log('MAIL to=' . $to . ' subject=' . $subject);

            return 'sent';
        }
        $curl = curl_init('https://api.resend.com/emails');
        if ($curl === false) {
            return 'failed: could not start the request';
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(
                ['from' => 'ONSLO AI <' . $from . '>', 'to' => [$to], 'subject' => $subject, 'text' => $text]
                    + ($html !== null && $html !== '' ? ['html' => $html] : []),
                JSON_THROW_ON_ERROR
            ),
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return $body !== false && $status >= 200 && $status < 300 ? 'sent' : 'failed: Resend returned HTTP ' . $status;
    }
}
