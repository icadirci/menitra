<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a shop product is (docs/architecture/setup-wizard.md § S2): a QR stand
 * printed with the business' codes, or a device (till computer, printer, …)
 * recommended by the setup wizard. Devices are never personalised.
 */
enum ShopProductKind: string
{
    case QrStand = 'qr_stand';
    case Device = 'device';

    public function label(): string
    {
        return __("shop.kinds.{$this->value}");
    }
}
