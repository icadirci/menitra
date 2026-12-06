<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Http\Controllers\Controller;
use App\Models\DesktopDevice;
use App\Services\Notifications\StaffNotificationService;
use App\Services\Pos\PosSalesFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * GET /api/desktop/v1/feed?after={seq} (docs/architecture/desktop-api.md
 * § Sales): checks of the device's branch changed after `after`. Without
 * `after`: the open and recently closed checks (a device starting up). Kitchen
 * displays poll every 2 seconds, other devices every 5. Each poll also sends
 * due "order still waiting" reminders of the branch.
 */
class FeedController extends Controller
{
    public function __invoke(Request $request, PosSalesFeed $feed, StaffNotificationService $notifications): JsonResponse
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get(DesktopDevice::class);

        $after = $request->query('after');

        if ($after !== null && (! is_string($after) || preg_match('/^[0-9]{1,18}$/', $after) !== 1)) {
            throw ValidationException::withMessages(['after' => __('validation.integer', ['attribute' => 'after'])]);
        }

        $notifications->remindReadyTickets((int) $device->location_id);

        return response()->json($feed->forDevice($device, $after === null ? null : (int) $after));
    }
}
