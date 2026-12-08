<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Availability of a shop product, set in /admin. In stock: stock_quantity is
 * taken when tracked (null = not counted). On order: no stock is held but the
 * product can always be supplied within supply_days; stock_quantity is
 * ignored. Out of stock: not orderable.
 */
enum ShopStockStatus: string
{
    case InStock = 'in_stock';
    case OnOrder = 'on_order';
    case OutOfStock = 'out_of_stock';

    public function label(): string
    {
        return __("shop.stock_statuses.{$this->value}");
    }
}
