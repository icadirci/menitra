<?php

declare(strict_types=1);

namespace App\Enums;

/** pos_checks.status: open until paid in full or cancelled. */
enum PosCheckStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
}
