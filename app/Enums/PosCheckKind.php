<?php

declare(strict_types=1);

namespace App\Enums;

/** How a check is served (pos_checks.kind). */
enum PosCheckKind: string
{
    case Dine = 'dine';
    case Take = 'take';
    case Delivery = 'delivery';
}
