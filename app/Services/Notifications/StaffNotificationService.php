<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\PosStaffRole;
use App\Enums\StaffNotificationType;
use App\Models\DesktopDevice;
use App\Models\PosStaffSession;
use App\Models\StaffNotification;
use App\Models\WaiterCall;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Staff notifications of a branch (docs/architecture/notifications.md):
 * written here only, delivered to devices by polling (and push from N3).
 * Runs in the tenant's context; every query goes through the tenant scope.
 *
 * Recipients: a notification names one staff member (the table's waiter) or
 * nobody (every waiter of the branch). A named waiter without a live session
 * on any device would never see it, so it falls back to everybody. Waiter
 * calls and bill requests also go to managers.
 */
final class StaffNotificationService
{
    /** Most notifications in one poll answer. */
    public const int MAX_BATCH = 50;

    /**
     * Ids come from a sequence, so a transaction that commits late can add a
     * smaller id after a device already polled past it. Recent rows are
     * therefore always sent again; devices drop ids they already have.
     */
    public const int LATE_COMMIT_SECONDS = 10;

    public function notifyWaiterCall(WaiterCall $call): StaffNotification
    {
        $type = StaffNotificationType::forReason($call->reason);

        $notification = new StaffNotification;
        $notification->forceFill([
            'location_id' => $call->location_id,
            'type' => $type,
            'location_table_id' => $call->location_table_id,
            'pos_staff_id' => $this->reachable($this->tableWaiter((int) $call->location_table_id)),
            'notify_managers' => true,
            'expires_at' => now()->addMinutes($type->lifetimeMinutes()),
        ])->save();

        return $notification;
    }

    /**
     * The newest id of the device's branch: where a device starts after a
     * restart (no backlog).
     */
    public function lastSeq(DesktopDevice $device): int
    {
        return (int) StaffNotification::query()->where('location_id', $device->location_id)->max('id');
    }

    /**
     * Unexpired notifications of the device's branch after $after that are
     * meant for the staff signed in on this device.
     *
     * @return Collection<int, StaffNotification>
     */
    public function forDevice(DesktopDevice $device, int $after): Collection
    {
        $staff = $this->liveSessions()
            ->where('desktop_device_id', $device->getKey())
            ->with('staff:id,role')
            ->get()
            ->pluck('staff')
            ->filter();

        $staffIds = $staff->map(fn ($member): int => (int) $member->getKey())->values()->all();
        $hasManager = $staff->contains(fn ($member): bool => $member->role === PosStaffRole::Manager);

        return StaffNotification::query()
            ->where('location_id', $device->location_id)
            ->where('expires_at', '>', now())
            ->where(fn (Builder $query) => $query
                ->where('id', '>', $after)
                ->orWhere('created_at', '>=', now()->subSeconds(self::LATE_COMMIT_SECONDS)))
            ->where(function (Builder $query) use ($staffIds, $hasManager): void {
                $query->whereNull('pos_staff_id')->orWhereIn('pos_staff_id', $staffIds);

                if ($hasManager) {
                    $query->orWhere('notify_managers', true);
                }
            })
            ->with(['table:id,name', 'staff:id,public_id'])
            ->orderBy('id')
            ->limit(self::MAX_BATCH)
            ->get();
    }

    /**
     * The waiter looking after a table: the waiter of its open check. Sales
     * data arrives with desktop phase D5 (notifications phase N6); until then
     * nobody is known and the call goes to every waiter of the branch.
     */
    private function tableWaiter(int $tableId): ?int
    {
        return null;
    }

    private function reachable(?int $staffId): ?int
    {
        if ($staffId === null) {
            return null;
        }

        return $this->liveSessions()->where('pos_staff_id', $staffId)->exists() ? $staffId : null;
    }

    /**
     * @return Builder<PosStaffSession>
     */
    private function liveSessions(): Builder
    {
        return PosStaffSession::query()
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->whereHas('device', fn (Builder $query) => $query->whereNull('revoked_at'));
    }
}
