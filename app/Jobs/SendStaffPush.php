<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DesktopDevice;
use App\Models\StaffNotification;
use App\Services\Desktop\DesktopDeviceService;
use App\Services\Notifications\FcmClient;
use App\Services\Notifications\FcmResult;
use App\Services\Notifications\StaffNotificationService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Push of one staff notification to the phones that should get it
 * (docs/architecture/notifications.md § Delivery). Tenant from the
 * dispatching context. Not retried: the notification is short-lived and
 * devices also poll. The payload carries the table name and the type only.
 */
class SendStaffPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $notificationId) {}

    public function handle(TenantContext $context, FcmClient $fcm, StaffNotificationService $notifications, DesktopDeviceService $devices): void
    {
        if (! $fcm->configured()) {
            if (Cache::add('fcm:not-configured-logged', true, now()->addDay())) {
                Log::info('Push notifications are not configured (services.firebase); devices only poll.');
            }

            return;
        }

        $notification = StaffNotification::query()->with('table:id,name')->find($this->notificationId);

        if ($notification === null || $notification->expires_at->isPast()) {
            return;
        }

        $locale = (string) $context->tenant()->default_locale;
        $message = $this->message($notification, $locale);

        foreach ($notifications->pushTargets($notification) as $device) {
            /** @var DesktopDevice $device */
            if ($fcm->send((string) $device->push_token, $message) === FcmResult::InvalidToken) {
                $devices->clearPushToken($device);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function message(StaffNotification $notification, string $locale): array
    {
        $type = $notification->type->value;
        $ttl = max(1, $notification->expires_at->getTimestamp() - time());

        return [
            'notification' => [
                'title' => $notification->table?->name ?? __('desktop.push.no_table', [], $locale),
                'body' => __("desktop.push.{$type}", [], $locale),
            ],
            // FCM data values must be strings.
            'data' => ['type' => $type, 'seq' => (string) $notification->id],
            'android' => [
                'priority' => 'high',
                'ttl' => "{$ttl}s",
                'notification' => ['channel_id' => 'staff_calls', 'sound' => 'default', 'tag' => "staff-{$notification->id}"],
            ],
            'apns' => [
                'headers' => ['apns-priority' => '10', 'apns-expiration' => (string) $notification->expires_at->getTimestamp()],
                'payload' => ['aps' => ['sound' => 'default']],
            ],
        ];
    }
}
