<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use RuntimeException;

final class TwilioSmsService
{
    public function __construct(private readonly IntegrationConfigService $integrations)
    {
    }

    public function sendTeamInvitation(string $phone, string $token): void
    {
        if (!preg_match('/\A\+[1-9][0-9]{7,14}\z/', $phone)
            || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            throw new \InvalidArgumentException('The phone invitation details are invalid.');
        }
        $credentials = $this->integrations->requiredCredentials('twilio');
        $appUrl = Env::get('APP_URL', '');
        $parts = is_string($appUrl) ? parse_url($appUrl) : false;
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])) {
            throw new RuntimeException('Configure an HTTPS APP_URL before sending phone invitations.');
        }

        $accountSid = $credentials['account_sid'];
        $endpoint = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($accountSid) . '/Messages.json';
        $body = 'Join my ONSLO AI team: ' . rtrim($appUrl, '/')
            . '/team/invitations/phone?token=' . rawurlencode($token);
        $request = curl_init($endpoint);
        if ($request === false) {
            throw new RuntimeException('Unable to initialize the Twilio request.');
        }
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'To' => $phone,
                'MessagingServiceSid' => $credentials['messaging_service_sid'],
                'Body' => $body,
            ]),
            CURLOPT_USERPWD => $accountSid . ':' . $credentials['auth_token'],
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_USERAGENT => 'OnsloAI-Twilio/1.0',
        ]);
        $response = curl_exec($request);
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        $errorNumber = curl_errno($request);
        curl_close($request);
        if ($response === false || $errorNumber !== 0) {
            throw new RuntimeException('Twilio could not be reached. Check the network and TLS configuration.');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Twilio rejected the invitation message (HTTP {$status}).");
        }
    }
}
