<?php

declare(strict_types=1);

namespace App\Services\Shop;

use App\Enums\SetupDeviceRole;
use App\Enums\ShopProductKind;
use App\Models\ShopProduct;
use App\Models\ShopSetting;
use Illuminate\Database\Eloquent\Collection;

/**
 * What is on sale now (platform data). Scoped singleton, memoised per request.
 */
class ShopCatalog
{
    private ?ShopSetting $settings = null;

    /** @var Collection<int, ShopProduct>|null */
    private ?Collection $products = null;

    public function settings(): ShopSetting
    {
        return $this->settings ??= ShopSetting::current();
    }

    /**
     * Open = switched on in /admin and at least one active product.
     */
    public function isOpen(): bool
    {
        return $this->products()->isNotEmpty();
    }

    /**
     * Active products in display order; empty while the shop is closed.
     *
     * @return Collection<int, ShopProduct>
     */
    public function products(): Collection
    {
        return $this->products ??= $this->settings()->is_enabled
            ? ShopProduct::query()->active()->with(['translations', 'images', 'components.translations'])->orderBy('sort_order')->orderBy('id')->get()
            : new Collection;
    }

    /**
     * QR stands on sale (marketing stands page, registration).
     *
     * @return Collection<int, ShopProduct>
     */
    public function stands(): Collection
    {
        return $this->products()->where('kind', ShopProductKind::QrStand)->values();
    }

    /**
     * Devices on sale.
     *
     * @return Collection<int, ShopProduct>
     */
    public function devices(): Collection
    {
        return $this->products()->where('kind', ShopProductKind::Device)->values();
    }

    /**
     * The device the setup wizard recommends for a role: the first one on
     * sale with that role (sort order), or null.
     */
    public function recommended(SetupDeviceRole $role): ?ShopProduct
    {
        return $this->devices()->first(fn (ShopProduct $product): bool => ! $product->isBundle() && $product->setup_role === $role && $product->availableQuantity() > 0);
    }

    /**
     * Sets on sale that cover at least one wizard role, in display order.
     *
     * @return Collection<int, ShopProduct>
     */
    public function bundles(): Collection
    {
        return $this->devices()
            ->filter(fn (ShopProduct $product): bool => $product->isBundle() && $product->coveredRoles() !== [] && $product->availableQuantity() > 0)
            ->values();
    }

    /**
     * The setup wizard's ?cart[public_id]=quantity hint for the registration
     * form. Visitor input: unknown products and invalid quantities are
     * dropped, quantities are capped at what one order may contain.
     *
     * @return array<string, int> public_id => quantity
     */
    public function selectionFromQuery(mixed $query): array
    {
        if (! is_array($query)) {
            return [];
        }

        $selection = [];

        foreach ($query as $publicId => $quantity) {
            $product = $this->find($publicId);
            $quantity = is_string($quantity) || is_int($quantity) ? filter_var($quantity, FILTER_VALIDATE_INT) : false;

            if ($product !== null && $quantity !== false && $quantity > 0 && $product->availableQuantity() > 0) {
                $selection[$product->public_id] = min($quantity, $product->availableQuantity());
            }
        }

        return $selection;
    }

    public function find(mixed $publicId): ?ShopProduct
    {
        return is_string($publicId) ? $this->products()->firstWhere('public_id', $publicId) : null;
    }
}
