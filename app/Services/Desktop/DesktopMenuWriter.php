<?php

declare(strict_types=1);

namespace App\Services\Desktop;

use App\Exceptions\DesktopApiException;
use App\Models\Location;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\PosStaff;
use App\Services\Locations\StockService;
use App\Services\Menus\MenuContentService;
use App\Services\Pos\LocationPosSettingsService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Menu writes from Menitra Desktop (docs/architecture/desktop-api.md
 * § Management writes), through MenuContentService and StockService like
 * /app. Runs in the device's tenant context with a manager staff session.
 *
 * Which menus a desktop manager may change mirrors MenuPolicy for web
 * managers: the menu must be attached to the device's branch, and a manager
 * who works only at this branch may not change a menu other branches use
 * too (staff working at every branch may). Sold-out is branch state and only
 * needs the item to be on one of the branch's menus.
 *
 * Names are written in the tenant's default language; other fields of that
 * translation and other languages are kept.
 */
final class DesktopMenuWriter
{
    public const int MAX_VARIANTS = 30;

    public function __construct(
        private readonly TenantContext $context,
        private readonly MenuContentService $content,
        private readonly StockService $stock,
        private readonly LocationPosSettingsService $settings,
    ) {}

    /**
     * @param  array{name: string, station?: string, vat_rate?: int}  $data
     *
     * @throws DesktopApiException
     * @throws ValidationException
     */
    public function createCategory(Location $location, PosStaff $staff, array $data): MenuCategory
    {
        $menuId = $this->settings->for($location)->pos_menu_id;
        $menu = $menuId === null ? null : $location->menus()->whereKey($menuId)->first();

        if ($menu === null) {
            throw DesktopApiException::posMenuMissing();
        }

        $this->assertMenuWritable($menu, $location, $staff);

        return $this->content->saveCategory($menu, [
            'is_visible' => true,
            'kitchen_station' => $data['station'] ?? 'hot',
            ...(array_key_exists('vat_rate', $data) ? ['vat_rate' => $data['vat_rate']] : []),
            'translations' => [$this->defaultLocale() => ['name' => $data['name']]],
        ]);
    }

    /**
     * @param  array{name?: string, station?: string, vat_rate?: int, visible?: bool}  $data
     *
     * @throws DesktopApiException
     * @throws ValidationException
     */
    public function updateCategory(MenuCategory $category, Location $location, PosStaff $staff, array $data): MenuCategory
    {
        $this->assertMenuWritable($category->menu, $location, $staff);

        $input = [];
        if (array_key_exists('station', $data)) {
            $input['kitchen_station'] = $data['station'];
        }
        if (array_key_exists('vat_rate', $data)) {
            $input['vat_rate'] = $data['vat_rate'];
        }
        if (array_key_exists('visible', $data)) {
            $input['is_visible'] = (bool) $data['visible'];
        }
        $input['translations'] = $this->translations($category, $data['name'] ?? null);

        return $this->content->saveCategory($category->menu, $input, $category);
    }

    /**
     * @throws DesktopApiException
     */
    public function deleteCategory(MenuCategory $category, Location $location, PosStaff $staff): void
    {
        $this->assertMenuWritable($category->menu, $location, $staff);
        $this->content->deleteCategory($category);
    }

    /**
     * New order of categories (ids, top first). Every category must be on a
     * menu this manager may change; each menu keeps its own order.
     *
     * @param  list<int>  $ids
     *
     * @throws DesktopApiException
     */
    public function orderCategories(Location $location, PosStaff $staff, array $ids): void
    {
        DB::transaction(function () use ($location, $staff, $ids): void {
            $categories = MenuCategory::query()->with('menu')->whereKey($ids)->get()->keyBy('id');

            foreach ($ids as $position => $id) {
                $category = $categories->get($id) ?? throw DesktopApiException::notFound();
                $this->assertMenuWritable($category->menu, $location, $staff);

                if ($category->sort_order !== $position) {
                    $category->update(['sort_order' => $position]);
                }
            }
        });
    }

    /**
     * @param  array{category_id: int, name: string, price: int|null, vat_rate?: int|null, visible?: bool, variants?: list<array<string, mixed>>}  $data
     *
     * @throws DesktopApiException
     * @throws ValidationException
     */
    public function saveItem(Location $location, PosStaff $staff, array $data, ?MenuItem $item = null): MenuItem
    {
        $category = $this->category($location, (int) $data['category_id']);
        $this->assertMenuWritable($category->menu, $location, $staff);

        if ($item !== null) {
            $this->assertMenuWritable($item->category->menu, $location, $staff);
        }

        return DB::transaction(function () use ($category, $data, $item): MenuItem {
            $input = [
                'menu_category_id' => $category->getKey(),
                'price' => $data['price'],
                'translations' => $this->translations($item, $data['name']),
            ];
            if (array_key_exists('vat_rate', $data)) {
                $input['vat_rate'] = $data['vat_rate'];
            }
            if (array_key_exists('visible', $data)) {
                $input['is_visible'] = (bool) $data['visible'];
            }
            if ($item === null) {
                $input['is_visible'] ??= true;
                $input['is_available'] = true;
            }

            $item = $this->content->saveItem($input, $item);

            if (array_key_exists('variants', $data)) {
                $this->syncVariants($item, (array) $data['variants']);
            }

            return $item;
        });
    }

    /**
     * @throws DesktopApiException
     */
    public function deleteItem(MenuItem $item, Location $location, PosStaff $staff): void
    {
        $this->assertMenuWritable($item->category->menu, $location, $staff);
        $this->content->deleteItem($item);
    }

    /**
     * Sold out at this branch until turned back on, or available again.
     *
     * @throws ValidationException
     */
    public function setSoldOut(MenuItem $item, Location $location, bool $soldOut): void
    {
        if ($soldOut) {
            $this->stock->markSoldOut($location, $item);
        } else {
            $this->stock->markAvailable($location, $item);
        }
    }

    /**
     * A category on one of the branch's menus.
     *
     * @throws DesktopApiException
     */
    public function category(Location $location, int $id): MenuCategory
    {
        $category = MenuCategory::query()->with('menu')->find($id);

        if ($category === null || ! $this->onBranchMenu($location, (int) $category->menu_id)) {
            throw DesktopApiException::notFound();
        }

        return $category;
    }

    /**
     * An item (by public id) on one of the branch's menus.
     *
     * @throws DesktopApiException
     */
    public function item(Location $location, string $publicId): MenuItem
    {
        $item = MenuItem::query()->with('category.menu')->where('public_id', $publicId)->first();

        if ($item === null || ! $this->onBranchMenu($location, (int) $item->category->menu_id)) {
            throw DesktopApiException::notFound();
        }

        return $item;
    }

    /**
     * Variants the device knows (available ones) are matched by id: listed
     * ones are updated or created, missing ones deleted. Unavailable
     * variants are not sent to devices and stay untouched.
     *
     * @param  list<array<string, mixed>>  $rows  id (optional), name, price, default
     *
     * @throws ValidationException
     */
    private function syncVariants(MenuItem $item, array $rows): void
    {
        $existing = $item->variants()->get()->keyBy('public_id');
        $kept = [];

        foreach ($rows as $row) {
            $variant = isset($row['id']) && is_string($row['id']) ? $existing->get($row['id']) : null;

            $this->content->saveVariant($item, [
                'price' => $row['price'],
                'is_default' => (bool) ($row['default'] ?? false),
                ...($variant === null ? ['is_available' => true] : []),
                'translations' => $this->translations($variant, $row['name']),
            ], $variant);

            if ($variant !== null) {
                $kept[] = $variant->public_id;
            }
        }

        $existing
            ->filter(fn (MenuItemVariant $variant): bool => $variant->is_available && ! in_array($variant->public_id, $kept, true))
            ->each(fn (MenuItemVariant $variant) => $this->content->deleteVariant($variant));
    }

    /**
     * @throws DesktopApiException
     */
    private function assertMenuWritable(?Menu $menu, Location $location, PosStaff $staff): void
    {
        if ($menu === null || $menu->trashed() || ! $this->onBranchMenu($location, (int) $menu->getKey())) {
            throw DesktopApiException::notFound();
        }

        if ($staff->location_id !== null && $menu->locations()->whereKeyNot($location->getKey())->exists()) {
            throw DesktopApiException::menuShared();
        }
    }

    private function onBranchMenu(Location $location, int $menuId): bool
    {
        return $location->menus()->whereKey($menuId)->exists();
    }

    /**
     * The default-language translation with a new name; its other fields
     * (description …) are kept. null keeps the name as well.
     *
     * @return array<string, array<string, mixed>>
     */
    private function translations(?Model $model, ?string $name): array
    {
        $locale = $this->defaultLocale();
        $values = [];

        if ($model !== null) {
            $fields = array_values(array_diff($model->translations()->getRelated()->getFillable(), ['locale']));
            $values = $model->translations()->where('locale', $locale)->first()?->only($fields) ?? [];
        }

        if ($name !== null) {
            $values['name'] = $name;
        }

        return [$locale => $values];
    }

    private function defaultLocale(): string
    {
        return $this->context->tenant()->default_locale;
    }
}
