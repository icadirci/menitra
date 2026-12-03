<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDesktopDevice;
use App\Http\Requests\Desktop\PairDeviceRequest;
use App\Services\Desktop\DesktopPairingService;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/desktop/v1/pair: a one-time code from /app → a device token,
 * returned only here.
 */
class PairDeviceController extends Controller
{
    public function __invoke(PairDeviceRequest $request, DesktopPairingService $pairing): JsonResponse
    {
        [$device, $token] = $pairing->pair((string) $request->validated('code'), AuthenticateDesktopDevice::appVersion($request));

        return response()->json(['token' => $token] + DesktopPayload::session($device), 201);
    }
}
