<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Enums\PlanFeature;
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
 * Both work without desktop_pos in the plan, so the app can explain a lapsed
 * plan and still be disconnected.
 */
class SessionController extends Controller
{
    public function show(Request $request, FeatureGate $gate): JsonResponse
    {
        $device = $request->attributes->get(DesktopDevice::class);

        return response()->json(DesktopPayload::session($device) + [
            'plan' => ['desktop_pos' => $gate->allows($device->tenant, PlanFeature::DesktopPos)],
            'server_time' => now()->utc()->toIso8601ZuluString(),
        ]);
    }

    public function destroy(Request $request, DesktopDeviceService $devices): Response
    {
        $devices->revoke($request->attributes->get(DesktopDevice::class));

        return response()->noContent();
    }
}
