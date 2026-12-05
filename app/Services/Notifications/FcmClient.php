<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;

/**
 * Firebase Cloud Messaging HTTP v1 without an SDK (decided 2026-12-05,
 * docs/architecture/notifications.md): an OAuth 2.0 access token from a
 * service account JWT signed with RS256 (openssl_sign), cached for 50
 * minutes, then one POST per device token. Tokens and credentials never
 * reach logs.
 */
final class FcmClient
{
    private const string SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const string TOKEN_CACHE_KEY = 'fcm:access-token';

    private const int TOKEN_TTL = 50 * 60;

    public function configured(): bool
    {
        $path = (string) config('services.firebase.credentials');

        return (string) config('services.firebase.project_id') !== '' && $path !== '' && is_readable($path);
    }

    /**
     * @param  array<string, mixed>  $message  FCM v1 message without "token"
     */
    public function send(string $deviceToken, array $message): FcmResult
    {
        try {
            $response = Http::withToken($this->accessToken())
                ->timeout(10)
                ->connectTimeout(5)
                ->acceptJson()
                ->post(
                    'https://fcm.googleapis.com/v1/projects/'.rawurlencode((string) config('services.firebase.project_id')).'/messages:send',
                    ['message' => ['token' => $deviceToken] + $message],
                );
        } catch (ConnectionException|RuntimeException $exception) {
            Log::warning('FCM send failed.', ['reason' => $exception::class]);

            return FcmResult::Failed;
        }

        if ($response->successful()) {
            return FcmResult::Sent;
        }

        $code = (string) $response->json('error.status');
        $detail = collect((array) $response->json('error.details'))->pluck('errorCode')->filter()->first();

        // Only unambiguous answers drop the token: INVALID_ARGUMENT is also
        // returned for a malformed message, which is our bug, not the phone's.
        if ($response->status() === 404 || in_array($detail, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true)) {
            return FcmResult::InvalidToken;
        }

        if ($response->status() === 401) {
            Cache::forget(self::TOKEN_CACHE_KEY);
        }

        Log::warning('FCM send rejected.', ['status' => $response->status(), 'code' => $code, 'detail' => $detail]);

        return FcmResult::Failed;
    }

    private function accessToken(): string
    {
        return Cache::remember(self::TOKEN_CACHE_KEY, self::TOKEN_TTL, function (): string {
            $credentials = $this->credentials();

            $response = Http::asForm()->timeout(10)->connectTimeout(5)->post($credentials['token_uri'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->assertion($credentials),
            ]);

            $token = $response->json('access_token');

            if (! $response->successful() || ! is_string($token) || $token === '') {
                throw new RuntimeException("FCM access token request failed ({$response->status()}).");
            }

            return $token;
        });
    }

    /**
     * @return array{client_email: string, private_key: string, token_uri: string}
     */
    private function credentials(): array
    {
        try {
            $data = json_decode((string) file_get_contents((string) config('services.firebase.credentials')), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('The Firebase credentials file is not valid JSON.');
        }

        if (! is_array($data) || ! is_string($data['client_email'] ?? null) || ! is_string($data['private_key'] ?? null)) {
            throw new RuntimeException('The Firebase credentials file lacks client_email or private_key.');
        }

        $tokenUri = is_string($data['token_uri'] ?? null) && str_starts_with($data['token_uri'], 'https://')
            ? $data['token_uri']
            : 'https://oauth2.googleapis.com/token';

        return ['client_email' => $data['client_email'], 'private_key' => $data['private_key'], 'token_uri' => $tokenUri];
    }

    /**
     * @param  array{client_email: string, private_key: string, token_uri: string}  $credentials
     */
    private function assertion(array $credentials): string
    {
        $now = time();
        $segments = [
            $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)),
            $this->base64Url(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => self::SCOPE,
                'aud' => $credentials['token_uri'],
                'iat' => $now,
                'exp' => $now + 3600,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        ];

        $key = openssl_pkey_get_private($credentials['private_key']);

        if ($key === false || ! openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The Firebase private key could not sign the token request.');
        }

        return implode('.', [...$segments, $this->base64Url($signature)]);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
