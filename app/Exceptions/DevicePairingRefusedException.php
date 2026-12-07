<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\DesktopDeviceRole;
use RuntimeException;

/**
 * FeatureGate::ensureCanPairDevice() said no. Reasons: app_required (no
 * add-on), app_inactive (grace), location_not_covered, device_limit. /app
 * shows the message; the desktop API maps it to feature_unavailable or
 * device_limit.
 */
final class DevicePairingRefusedException extends RuntimeException
{
    private function __construct(
        public readonly string $reason,
        public readonly DesktopDeviceRole $role,
        public readonly ?int $limit,
    ) {
        parent::__construct(__("desktop.pairing_refused.{$reason}", ['role' => $role->label(), 'limit' => $limit]));
    }

    public static function because(string $reason, DesktopDeviceRole $role, ?int $limit = null): self
    {
        return new self($reason, $role, $limit);
    }
}
