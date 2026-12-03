<?php

declare(strict_types=1);

namespace App\Services\Desktop;

use App\Exceptions\CrossTenantWriteException;
use App\Models\DesktopDevice;
use App\Tenancy\TenantContext;

/**
 * Paired devices of the current tenant. The caller authorizes
 * (LocationPolicy::manageDesktopDevices in /app; the device itself through
 * its token for DELETE /session). Revoking keeps the row for the record.
 */
final class DesktopDeviceService
{
    public function __construct(private readonly TenantContext $context) {}

    public function revoke(DesktopDevice $device): void
    {
        if ((int) $device->tenant_id !== $this->context->id()) {
            throw new CrossTenantWriteException('The device belongs to another tenant.');
        }

        if ($device->isRevoked()) {
            return;
        }

        $device->forceFill(['revoked_at' => now()])->save();
    }
}
