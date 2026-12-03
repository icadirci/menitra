<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Till staff PINs (pos_staff): 4 digits, stored as PBKDF2-SHA256 with a
 * per-staff random salt. Paired desktop devices receive hash, salt and
 * iteration count in the catalog and verify offline with WebCrypto
 * (PBKDF2, SHA-256, 32-byte key, salt as its hex string's UTF-8 bytes).
 *
 * A 4-digit PIN can't resist an offline guess, so the hash goes only to
 * authenticated devices of the tenant; management writes additionally need
 * a server-issued staff session (phase D4).
 */
final class PosPin
{
    public const int ITERATIONS = 100_000;

    /**
     * @throws ValidationException
     */
    public static function validate(#[SensitiveParameter] mixed $pin): string
    {
        $pin = (string) $pin;

        if (preg_match('/^\d{4}$/', $pin) !== 1) {
            throw ValidationException::withMessages(['pin' => __('desktop.errors.pin')]);
        }

        return $pin;
    }

    /**
     * @return array{pin_hash: string, pin_salt: string, pin_iterations: int}
     */
    public static function hash(#[SensitiveParameter] string $pin): array
    {
        $salt = bin2hex(random_bytes(16));

        return [
            'pin_hash' => hash_pbkdf2('sha256', $pin, $salt, self::ITERATIONS, 64),
            'pin_salt' => $salt,
            'pin_iterations' => self::ITERATIONS,
        ];
    }

    public static function verify(#[SensitiveParameter] string $pin, string $hash, string $salt, int $iterations): bool
    {
        return hash_equals($hash, hash_pbkdf2('sha256', $pin, $salt, $iterations, 64));
    }
}
