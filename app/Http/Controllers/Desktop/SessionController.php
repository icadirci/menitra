<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Http\Controllers\Controller;
use App\Models\DesktopDevice;
use App\Services\Desktop\DesktopDeviceService;
use App\Services\Subscription\FeatureGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /session: who am I (device, business, branch, plan state).
 * DELETE /session: the device unpairs itself.
 * Both work without the restaurant app add-on and for a suspended device, so
 * the app can explain why and still be disconnected. `plan.desktop_pos` is
 * kept for older app versions and equals `restaurant_app.active`.
 */
class SessionController extends Controller
{
    public function show(Request $request, FeatureGate $gate): JsonResponse
    {
        $device = $request->attributes->get(DesktopDevice::class);

        $tenant = $device->tenant;
        $active = $gate->restaurantAppActive($tenant);
        $roles = DesktopDeviceRole::cases();

        return response()->json(DesktopPayload::session($device) + [
            'plan' => ['desktop_pos' => $active],
            'restaurant_app' => [
                'active' => $active,
                'unlimited' => $gate->devicesUnlimited($tenant),
                'device_suspended' => $device->isSuspended(),
                // null = unlimited (trial).
                'limits' => collect($roles)->mapWithKeys(fn (DesktopDeviceRole $role): array => [$role->value => $gate->deviceLimit($tenant, $role)])->all(),
                'usage' => collect($roles)->mapWithKeys(fn (DesktopDeviceRole $role): array => [$role->value => $gate->deviceUsage($tenant, $role, withOpenCodes: false)])->all(),
            ],
            'server_time' => now()->utc()->toIso8601ZuluString(),
        ]);
    }

    public function destroy(Request $request, DesktopDeviceService $devices): Response
    {
        $devices->revoke($request->attributes->get(DesktopDevice::class));

        return response()->noContent();
    }
}
