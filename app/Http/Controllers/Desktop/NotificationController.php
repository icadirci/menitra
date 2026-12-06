<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Exceptions\DesktopApiException;
use App\Http\Controllers\Controller;
use App\Models\DesktopDevice;
use App\Models\StaffNotification;
use App\Services\Notifications\StaffNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * GET /api/desktop/v1/notifications?after={seq} (docs/architecture/notifications.md
 * § Delivery). Without `after` only `last_seq` is answered, so a restarted
 * device starts without a backlog. Recent rows may come again (late commits):
 * devices drop ids they already have. Kitchen displays get no notifications.
 */
class NotificationController extends Controller
{
    public function __invoke(Request $request, StaffNotificationService $notifications): JsonResponse
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get(DesktopDevice::class);

        if ($device->role === DesktopDeviceRole::Kitchen) {
            throw DesktopApiException::deviceForbidden();
        }

        $after = $request->query('after');

        if ($after === null) {
            return response()->json(['last_seq' => $notifications->lastSeq($device), 'notifications' => []]);
        }

        if (! is_string($after) || preg_match('/^[0-9]{1,18}$/', $after) !== 1) {
            throw ValidationException::withMessages(['after' => __('validation.integer', ['attribute' => 'after'])]);
        }

        $rows = $notifications->forDevice($device, (int) $after);

        return response()->json([
            'last_seq' => max((int) $after, (int) $rows->max('id')),
            'notifications' => $rows->map(fn (StaffNotification $notification): array => [
                'id' => (int) $notification->id,
                'type' => $notification->type->value,
                'table' => $notification->table === null ? null : [
                    'id' => (int) $notification->table->id,
                    'name' => $notification->table->name,
                ],
                'staff_id' => $notification->staff?->public_id,
                'ticket' => $notification->ticket === null ? null : [
                    'id' => $notification->ticket->public_id,
                    'check_id' => $notification->ticket->check?->public_id,
                ],
                'managers' => $notification->notify_managers,
                'created_at' => $notification->created_at->toIso8601String(),
                'expires_at' => $notification->expires_at->toIso8601String(),
            ])->values()->all(),
        ]);
    }
}
