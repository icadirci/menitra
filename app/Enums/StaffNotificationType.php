<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a staff notification is about (staff_notifications.type,
 * docs/architecture/notifications.md).
 */
enum StaffNotificationType: string
{
    case WaiterCall = 'waiter_call';
    case BillRequest = 'bill_request';
    /** From phase N6 (needs sales data, desktop phase D5). */
    case OrderReady = 'order_ready';

    public static function forReason(WaiterCallReason $reason): self
    {
        return match ($reason) {
            WaiterCallReason::Waiter => self::WaiterCall,
            WaiterCallReason::Bill => self::BillRequest,
        };
    }

    /** Minutes until the notification is no longer delivered. */
    public function lifetimeMinutes(): int
    {
        return $this === self::OrderReady ? 30 : 15;
    }
}
