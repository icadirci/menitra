<?php

declare(strict_types=1);

namespace App\Enums;

/** pos_payments.method. */
enum PosPaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case Meal = 'meal';
}
