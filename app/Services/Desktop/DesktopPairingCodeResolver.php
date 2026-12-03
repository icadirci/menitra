<?php

declare(strict_types=1);

namespace App\Services\Desktop;

use App\Models\DesktopPairingCode;
use App\Models\QrCode;
use App\Models\Tenant;

/**
 * A pairing code typed on Menitra Desktop → the usable pairing code, or null.
 * Documented scope bypass (tenancy.md): the code identifies the tenant.
 *
 * Unknown, malformed, used and expired codes, and codes of suspended or
 * deleted tenants, all return null, so the API answers with one generic
 * error that reveals nothing.
 */
final class DesktopPairingCodeResolver
{
    public const int LENGTH = 8;

    public function resolve(string $code): ?DesktopPairingCode
    {
        $code = self::normalise($code);

        if (preg_match('/^['.QrCode::ALPHABET.']{'.self::LENGTH.'}$/', $code) !== 1) {
            return null;
        }

        $hash = self::hash($code);
        $pairing = DesktopPairingCode::withoutTenantScope()->where('code_hash', $hash)->first();

        if ($pairing === null || ! hash_equals($pairing->code_hash, $hash) || ! $pairing->isUsable()) {
            return null;
        }

        $tenant = Tenant::query()->find($pairing->tenant_id);

        if ($tenant === null || ! $tenant->isActive()) {
            return null;
        }

        return $pairing->setRelation('tenant', $tenant);
    }

    /**
     * Case-insensitive, dashes and spaces ignored, look-alike letters mapped
     * like QR codes (I/L → 1, O → 0, U → V).
     */
    public static function normalise(string $code): string
    {
        return QrCode::normalise((string) preg_replace('/[\s-]+/', '', $code));
    }

    public static function hash(string $normalisedCode): string
    {
        return hash('sha256', $normalisedCode);
    }
}
