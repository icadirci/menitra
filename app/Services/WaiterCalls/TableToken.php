<?php

declare(strict_types=1);

namespace App\Services\WaiterCalls;

use App\Models\QrCode;

/**
 * Short-lived proof that a guest scanned a table QR code
 * (docs/architecture/notifications.md). Format "{code}.{expires}.{signature}":
 * the code is printed on the table anyway; the signature is an HMAC-SHA256
 * (first 128 bits, base64url) with a key derived from APP_KEY. Stateless:
 * nothing is stored, the page HTML stays cacheable (the token travels in the
 * redirect's URL fragment).
 */
final class TableToken
{
    public function issue(string $code, ?int $now = null): string
    {
        $expires = ($now ?? time()) + (int) config('waiter_calls.token_ttl');

        return "{$code}.{$expires}.".$this->sign($code, $expires);
    }

    /**
     * The QR code of a valid, unexpired token; null otherwise.
     */
    public function verify(string $token, ?int $now = null): ?string
    {
        $pattern = '/^(['.QrCode::ALPHABET.']{10})\.([0-9]{10})\.([A-Za-z0-9_-]{22})$/';

        if (strlen($token) > 64 || preg_match($pattern, $token, $parts) !== 1) {
            return null;
        }

        [, $code, $expires, $signature] = $parts;

        if (! hash_equals($this->sign($code, (int) $expires), $signature)) {
            return null;
        }

        return (int) $expires > ($now ?? time()) ? $code : null;
    }

    private function sign(string $code, int $expires): string
    {
        $mac = hash_hmac('sha256', "waiter-call|{$code}|{$expires}", $this->key(), true);

        return rtrim(strtr(base64_encode(substr($mac, 0, 16)), '+/', '-_'), '=');
    }

    private function key(): string
    {
        return hash_hmac('sha256', 'menitra.waiter-call-token', (string) config('app.key'), true);
    }
}
