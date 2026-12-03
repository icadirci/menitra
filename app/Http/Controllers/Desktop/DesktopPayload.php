<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Models\DesktopDevice;

/**
 * The device / tenant / branch objects shared by /pair and /session. Only
 * allow-listed fields; never internal ids of other records or secrets.
 */
final class DesktopPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function session(DesktopDevice $device): array
    {
        $tenant = $device->tenant;
        $location = $device->location;

        return [
            'device' => [
                'id' => $device->public_id,
                'name' => $device->name,
                'role' => $device->role->value,
            ],
            'tenant' => [
                'name' => $tenant->translate()?->name ?? $tenant->slug,
                'slug' => $tenant->slug,
                'currency' => $tenant->currency,
                'locale' => $tenant->default_locale,
            ],
            'location' => [
                'id' => $location->getKey(),
                'name' => $location->translate()?->name ?? $location->slug,
                'timezone' => $location->timezone,
            ],
        ];
    }
}
