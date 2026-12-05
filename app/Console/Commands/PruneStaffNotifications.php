<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\StaffNotification;
use App\Models\WaiterCall;
use App\Tenancy\TenantAgnostic;
use Illuminate\Console\Command;

/**
 * Retention of waiter calls (90 days) and staff notifications (2 days),
 * docs/architecture/notifications.md. TenantAgnostic: the scope bypass only
 * deletes rows by age, across tenants; it reads nothing.
 */
class PruneStaffNotifications extends Command implements TenantAgnostic
{
    /** Days a staff notification is kept (it expires after minutes). */
    public const int NOTIFICATION_DAYS = 2;

    protected $signature = 'notifications:prune';

    protected $description = 'Delete old waiter calls and staff notifications';

    public function handle(): int
    {
        $calls = WaiterCall::withoutTenantScope()
            ->where('created_at', '<', now()->subDays((int) config('waiter_calls.retention_days')))
            ->delete();

        $notifications = StaffNotification::withoutTenantScope()
            ->where('created_at', '<', now()->subDays(self::NOTIFICATION_DAYS))
            ->delete();

        $this->info("Deleted {$calls} waiter calls and {$notifications} staff notifications.");

        return self::SUCCESS;
    }
}
