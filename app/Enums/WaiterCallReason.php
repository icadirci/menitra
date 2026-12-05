<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a guest called from a table QR menu (waiter_calls.reason).
 */
enum WaiterCallReason: string
{
    /** "Garson çağır". */
    case Waiter = 'waiter';

    /** "Hesabı iste". */
    case Bill = 'bill';

    public function label(): string
    {
        return __("menu.waiter_call.reasons.{$this->value}");
    }
}
