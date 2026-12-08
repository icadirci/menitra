<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The slot a device product fills in the setup wizard; the first active
 * device of a role (by sort order) is the one the wizard recommends. Keys
 * match marketing.setup.devices.
 */
enum SetupDeviceRole: string
{
    case PosPc = 'pos_pc';
    case ReceiptPrinter = 'receipt_printer';
    case KitchenDisplay = 'kitchen_display';
    case KitchenPrinter = 'kitchen_printer';
    case WaiterPhone = 'waiter_phone';

    public function label(): string
    {
        return __("marketing.setup.devices.{$this->value}.title");
    }
}
