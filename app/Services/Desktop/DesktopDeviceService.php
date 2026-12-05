<?php

declare(strict_types=1);

namespace App\Services\Desktop;

use App\Exceptions\CrossTenantWriteException;
use App\Models\DesktopDevice;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Paired devices of the current tenant. The caller authorizes
 * (LocationPolicy::manageDesktopDevices in /app; the device itself through
 * its token for DELETE /session). Revoking keeps the row for the record
 * and forgets the device's push token.
 */
final class DesktopDeviceService
{
    public function __construct(private readonly TenantContext $context) {}

    public function revoke(DesktopDevice $device): void
    {
        $this->assertCurrentTenant($device);

        if ($device->isRevoked()) {
            return;
        }

        $device->forceFill(['revoked_at' => now(), 'push_token' => null, 'push_platform' => null, 'push_token_updated_at' => null])->save();
    }

    /**
     * The device's FCM token (docs/architecture/notifications.md). An app
     * install has one token: it is taken away from any other device row
     * first, also of another business (a reinstalled phone paired again),
     * by its exact value only. That update reads nothing and is the
     * documented exception in tenancy.md § Allowed scope bypasses.
     */
    public function setPushToken(DesktopDevice $device, string $token, string $platform): void
    {
        $this->assertCurrentTenant($device);

        DB::transaction(function () use ($device, $token, $platform): void {
            DB::table('desktop_devices')
                ->where('push_token', $token)
                ->where('id', '!=', $device->getKey())
                ->update(['push_token' => null, 'push_platform' => null, 'push_token_updated_at' => null]);

            $device->forceFill(['push_token' => $token, 'push_platform' => $platform, 'push_token_updated_at' => now()])->save();
        });
    }

    public function clearPushToken(DesktopDevice $device): void
    {
        $this->assertCurrentTenant($device);

        $device->forceFill(['push_token' => null, 'push_platform' => null, 'push_token_updated_at' => null])->save();
    }

    private function assertCurrentTenant(DesktopDevice $device): void
    {
        if ((int) $device->tenant_id !== $this->context->id()) {
            throw new CrossTenantWriteException('The device belongs to another tenant.');
        }
    }
}
