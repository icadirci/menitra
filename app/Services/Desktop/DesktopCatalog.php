<?php

declare(strict_types=1);

namespace App\Services\Desktop;

use App\Models\DesktopDevice;
use App\Models\Location;
use App\Models\LocationArea;
use App\Models\LocationItemState;
use App\Models\LocationTable;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\PosStaff;
use App\Services\Pos\LocationPosSettingsService;
use App\Support\VatRate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The branch catalog a Menitra Desktop device caches (GET /catalog,
 * docs/architecture/desktop-api.md § Catalog): business and branch details,
 * till settings, areas, tables, active staff with PIN hashes, and the
 * content of every menu attached to the branch. Names are in the tenant's
 * default language; money in kuruş; VAT in percent.
 *
 * Built fresh on each request in a fixed number of queries (no cache: the
 * ETag is a hash of the payload, so an unchanged catalog costs the queries
 * but no transfer). Everything is read through the tenant scope of the
 * device's own tenant.
 */
final class DesktopCatalog
{
    public function __construct(private readonly LocationPosSettingsService $settings) {}

    /**
     * @return array<string, mixed>
     */
    public function build(DesktopDevice $device): array
    {
        $tenant = $device->tenant;
        $location = $device->location;
        $locale = $tenant->default_locale;
        $now = CarbonImmutable::now();

        $location->loadMissing('translations');
        $tenant->loadMissing('translations');
        $setting = $this->settings->for($location);

        $menus = $location->menus()
            ->with([
                'translations',
                'categories' => fn (HasMany $q) => $q->orderBy('sort_order')->orderBy('id'),
                'categories.translations',
                'categories.items.translations',
                'categories.items.variants.translations',
            ])
            ->orderBy('location_menu.sort_order')
            ->orderBy('menus.id')
            ->get();

        $states = LocationItemState::query()
            ->where('location_id', $location->getKey())
            ->get()
            ->keyBy('menu_item_id');

        $categories = [];
        $items = [];

        foreach ($menus as $menu) {
            /** @var Menu $menu */
            foreach ($menu->categories as $category) {
                /** @var MenuCategory $category */
                $categories[] = [
                    'id' => $category->getKey(),
                    'menu_id' => $menu->getKey(),
                    'name' => $category->translate($locale)?->name ?? '',
                    'station' => $category->kitchen_station?->value ?? 'hot',
                    'vat_rate' => $category->vat_rate ?? VatRate::default(),
                    'visible' => $category->is_visible,
                    'sort_order' => $category->sort_order,
                ];

                foreach ($category->items as $item) {
                    /** @var MenuItem $item */
                    $state = $states->get($item->getKey());
                    $soldOut = $state?->isEffectivelySoldOut($now) ?? false;

                    $items[] = [
                        'id' => $item->public_id,
                        'category_id' => $category->getKey(),
                        'name' => $item->translate($locale)?->name ?? '',
                        'price' => $item->price,
                        'vat_rate' => $item->vat_rate ?? $category->vat_rate ?? VatRate::default(),
                        'vat_rate_override' => $item->vat_rate,
                        'visible' => $item->is_visible,
                        'available' => $item->is_available,
                        'sold_out' => $soldOut,
                        'sold_out_until' => $soldOut ? $state?->sold_out_until?->utc()->toIso8601ZuluString() : null,
                        'sort_order' => $item->sort_order,
                        'variants' => $item->variants->map(fn (MenuItemVariant $variant): array => [
                            'id' => $variant->public_id,
                            'name' => $variant->translate($locale)?->name ?? '',
                            'price' => $variant->price,
                            'default' => $variant->is_default,
                            'available' => $variant->is_available,
                        ])->values()->all(),
                    ];
                }
            }
        }

        return [
            'business' => [
                'name' => $tenant->translate($locale)?->name ?? $tenant->slug,
                'currency' => $tenant->currency,
                'locale' => $locale,
            ],
            'location' => [
                'id' => $location->getKey(),
                'name' => $location->translate($locale)?->name ?? $location->slug,
                'address' => implode(', ', array_filter([$location->address_line, $location->district, $location->city])),
                'phone' => $location->phone,
                'timezone' => $location->timezone,
            ],
            'pos' => [
                'tax_office' => $setting->tax_office,
                'tax_number' => $setting->tax_number,
                'receipt_footer' => $setting->receipt_footer,
                'service_charge_percent' => $setting->service_charge_percent ?? 0,
                'can_add_categories' => $setting->pos_menu_id !== null,
                'vat_rates' => VatRate::allowed(),
                'default_vat_rate' => VatRate::default(),
            ],
            'areas' => LocationArea::query()
                ->where('location_id', $location->getKey())
                ->orderBy('sort_order')->orderBy('id')
                ->get()
                ->map(fn (LocationArea $area): array => ['id' => $area->getKey(), 'name' => $area->name, 'sort_order' => $area->sort_order])
                ->all(),
            'tables' => LocationTable::query()
                ->where('location_id', $location->getKey())
                ->orderBy('sort_order')->orderBy('id')
                ->get()
                ->map(fn (LocationTable $table): array => [
                    'id' => $table->getKey(),
                    'area_id' => $table->location_area_id,
                    'name' => $table->name,
                    'capacity' => $table->capacity,
                    'x' => $table->pos_x,
                    'y' => $table->pos_y,
                    'width' => $table->pos_width,
                    'sort_order' => $table->sort_order,
                ])
                ->all(),
            'staff' => $this->staff($location),
            'menus' => $menus->map(fn (Menu $menu): array => [
                'id' => $menu->getKey(),
                'name' => $menu->translate($locale)?->name ?? $menu->slug,
                'active' => (bool) $menu->pivot->is_active,
            ])->values()->all(),
            'categories' => $categories,
            'items' => $items,
        ];
    }

    /**
     * Active staff of this branch (or every branch) with their PIN hash, so
     * the device can check PINs offline.
     *
     * @return list<array<string, mixed>>
     */
    private function staff(Location $location): array
    {
        return PosStaff::query()
            ->forLocation($location)
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->map(fn (PosStaff $staff): array => [
                'id' => $staff->public_id,
                'name' => $staff->name,
                'role' => $staff->role->value,
                'pin' => [
                    'algorithm' => 'pbkdf2-sha256',
                    'hash' => $staff->pin_hash,
                    'salt' => $staff->pin_salt,
                    'iterations' => $staff->pin_iterations,
                ],
            ])
            ->values()
            ->all();
    }
}
