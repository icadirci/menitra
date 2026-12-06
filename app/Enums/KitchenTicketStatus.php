<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * pos_kitchen_tickets.status: new → prep → ready (the waiter is told) →
 * done (delivered to the table). The kitchen may step back.
 */
enum KitchenTicketStatus: string
{
    case New = 'new';
    case Prep = 'prep';
    case Ready = 'ready';
    case Done = 'done';
}
