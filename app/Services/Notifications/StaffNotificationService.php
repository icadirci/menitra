<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\DesktopDeviceRole;
use App\Enums\KitchenTicketStatus;
use App\Enums\PosCheckStatus;
use App\Enums\PosStaffRole;
use App\Enums\StaffNotificationType;
use App\Jobs\SendStaffPush;
use App\Models\DesktopDevice;
use App\Models\PosCheck;
use App\Models\PosKitchenTicket;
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

    /** "Still waiting" reminders while a ticket stays ready (user decision 2026-12-06). */
    public const int READY_REMINDERS = 3;

    public const int READY_REMINDER_MINUTES = 3;

    /**
     * The kitchen marked a ticket ready: tell the check's waiter (else every
     * waiter of the branch). Managers are not told. Runs in the caller's
     * transaction (PosOperationService); the push goes after commit.
     */
    public function notifyOrderReady(PosKitchenTicket $ticket): StaffNotification
    {
        $check = PosCheck::query()->select(['id', 'location_table_id', 'waiter_pos_staff_id'])->findOrFail($ticket->pos_check_id);

        $notification = new StaffNotification;
        $notification->forceFill([
            'location_id' => $ticket->location_id,
            'type' => StaffNotificationType::OrderReady,
            'location_table_id' => $check->location_table_id,
            'pos_staff_id' => $this->reachable($check->waiter_pos_staff_id === null ? null : (int) $check->waiter_pos_staff_id),
            'notify_managers' => false,
            'pos_kitchen_ticket_id' => $ticket->getKey(),
            'expires_at' => now()->addMinutes(StaffNotificationType::OrderReady->lifetimeMinutes()),
        ])->save();

        SendStaffPush::dispatch((int) $notification->getKey())->afterCommit();

        return $notification;
    }

    /**
     * Tickets of the branch still waiting at the pass: every
     * READY_REMINDER_MINUTES another "order ready", at most READY_REMINDERS
     * times, while the check is open. Called from the sales feed, which the
     * kitchen display polls every 2 seconds; a conditional update makes sure
     * only one poll sends each reminder.
     */
    public function remindReadyTickets(int $locationId): int
    {
        $due = now()->subMinutes(self::READY_REMINDER_MINUTES);

        $tickets = PosKitchenTicket::query()
            ->where('location_id', $locationId)
            ->where('status', KitchenTicketStatus::Ready)
            ->where('reminders_sent', '<', self::READY_REMINDERS)
            ->where(fn (Builder $query) => $query
                ->where('reminded_at', '<=', $due)
                ->orWhere(fn (Builder $first) => $first->whereNull('reminded_at')->where('ready_at', '<=', $due)))
            ->whereHas('check', fn (Builder $check) => $check->where('status', PosCheckStatus::Open))
            ->limit(20)
            ->get();

        $sent = 0;

        foreach ($tickets as $ticket) {
            $won = PosKitchenTicket::query()
                ->whereKey($ticket->getKey())
                ->where('status', KitchenTicketStatus::Ready)
                ->where('reminders_sent', $ticket->reminders_sent)
                ->update(['reminders_sent' => $ticket->reminders_sent + 1, 'reminded_at' => now()]);

            if ($won === 1) {
                $this->notifyOrderReady($ticket);
                $sent++;
            }
        }

        return $sent;
    }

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

        SendStaffPush::dispatch((int) $notification->getKey())->afterCommit();

        return $notification;
    }

    /**
     * Devices with a push token that should get a push for this notification:
     * the same recipients as forDevice(), seen from the notification.
     *
     * @return Collection<int, DesktopDevice>
     */
    public function pushTargets(StaffNotification $notification): Collection
    {
        $live = fn (Builder $query) => $query->whereNull('revoked_at')->where('expires_at', '>', now());

        return DesktopDevice::query()
            ->whereNull('revoked_at')
            ->whereNotNull('push_token')
            ->where('location_id', $notification->location_id)
            ->whereIn('role', [DesktopDeviceRole::Waiter, DesktopDeviceRole::Pos])
            ->when($notification->pos_staff_id !== null, fn (Builder $query) => $query->whereHas('staffSessions', fn (Builder $sessions) => $live($sessions)
                ->where(function (Builder $who) use ($notification): void {
                    $who->where('pos_staff_id', $notification->pos_staff_id);

                    if ($notification->notify_managers) {
                        $who->orWhereHas('staff', fn (Builder $staff) => $staff->where('role', PosStaffRole::Manager));
                    }
                })))
            ->get();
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
            ->with(['table:id,name', 'staff:id,public_id', 'ticket:id,public_id,pos_check_id', 'ticket.check:id,public_id'])
            ->orderBy('id')
            ->limit(self::MAX_BATCH)
            ->get();
    }

    /**
     * The waiter looking after a table: the waiter of its open check (the
     * oldest one if two devices opened one each).
     */
    private function tableWaiter(int $tableId): ?int
    {
        $waiter = PosCheck::query()
            ->where('location_table_id', $tableId)
            ->where('status', PosCheckStatus::Open)
            ->whereNotNull('waiter_pos_staff_id')
            ->orderBy('opened_at')
            ->value('waiter_pos_staff_id');

        return $waiter === null ? null : (int) $waiter;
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
