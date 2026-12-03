<?php

declare(strict_types=1);

namespace App\Services\Desktop;

use App\Models\DesktopDevice;
use App\Models\Tenant;

/**
 * A device token (Authorization: Bearer) → the paired, non-revoked device
 * with its tenant, or null. Documented scope bypass (tenancy.md): the desktop
 * API has no session, the token identifies the tenant. The caller
 * (AuthenticateDesktopDevice) sets TenantContext only after checking that the
 * tenant is active.
 */
final class DesktopDeviceResolver
{
    public const string TOKEN_PREFIX = 'mdt_';

    public const int TOKEN_LENGTH = 48;

    public function resolve(string $token): ?DesktopDevice
    {
        if (preg_match('/^'.self::TOKEN_PREFIX.'[A-Za-z0-9]{'.self::TOKEN_LENGTH.'}$/', $token) !== 1) {
            return null;
        }

        $hash = self::hash($token);
        $device = DesktopDevice::withoutTenantScope()->where('token_hash', $hash)->whereNull('revoked_at')->first();

        if ($device === null || ! hash_equals($device->token_hash, $hash)) {
            return null;
        }

        // Soft-deleted tenants are not found: their devices are unauthenticated.
        $tenant = Tenant::query()->find($device->tenant_id);

        return $tenant === null ? null : $device->setRelation('tenant', $tenant);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
