<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Exceptions\DesktopApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Desktop\PushTokenRequest;
use App\Models\DesktopDevice;
use App\Services\Desktop\DesktopDeviceService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * PUT / DELETE /api/desktop/v1/push-token (docs/architecture/notifications.md
 * § Delivery): a phone registers or removes its FCM token. Kitchen displays
 * get no notifications, so they can't register one.
 */
class PushTokenController extends Controller
{
    public function update(PushTokenRequest $request, DesktopDeviceService $devices): Response
    {
        $device = $this->device($request);
        $devices->setPushToken($device, (string) $request->validated('token'), (string) $request->validated('platform'));

        return response()->noContent();
    }

    public function destroy(Request $request, DesktopDeviceService $devices): Response
    {
        $devices->clearPushToken($this->device($request));

        return response()->noContent();
    }

    private function device(Request $request): DesktopDevice
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get(DesktopDevice::class);

        if ($device->role === DesktopDeviceRole::Kitchen) {
            throw DesktopApiException::deviceForbidden();
        }

        return $device;
    }
}
