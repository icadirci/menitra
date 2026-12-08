<?php

declare(strict_types=1);

namespace App\Services\Shop;

use App\Models\ShopCartItem;
use App\Support\Money;
use Illuminate\Support\Collection;

final readonly class ShopQuote
{
    /**
     * @param  Collection<int, ShopCartItem>  $items
     */
    public function __construct(
        public Collection $items,
        public Money $subtotal,
        public Money $shipping,
        public Money $total,
        public ?Money $installation = null,
        public ?string $installationProvince = null,
    ) {}

    /**
     * Whether on-site installation was asked for and can be bought here.
     */
    public function hasInstallation(): bool
    {
        return $this->installation !== null;
    }

    public function isEmpty(): bool
    {
        return $this->items->isEmpty();
    }
}
