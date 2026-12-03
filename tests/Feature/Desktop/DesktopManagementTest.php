<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop;

use App\Models\Location;
use App\Models\LocationArea;
use App\Models\LocationItemState;
use App\Models\LocationTable;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\PosStaff;
use App\Models\Tenant;
use App\Services\Pos\LocationPosSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Desktop\Concerns\PairsDesktopDevices;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Management writes of Menitra Desktop (docs/desktop-plan.md § Faz D4):
 * areas, tables, categories, items, sold-out, staff, POS settings.
 */
class DesktopManagementTest extends TestCase
{
    use BuildsMenus, PairsDesktopDevices, RefreshDatabase;

    private const string BASE = 'http://localhost/api/desktop/v1';

    private Tenant $tenant;

    private Location $moda;

    private Location $cihangir;

    private string $device;

    private PosStaff $manager;

    private string $staffToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak', ['desktop_pos' => 1, 'max_tables' => 3]);
        $this->moda = $this->location($this->tenant, 'moda', true);
        $this->cihangir = $this->location($this->tenant, 'cihangir');
        $this->device = $this->pairDevice($this->tenant, $this->moda);
        $this->manager = $this->posStaff($this->tenant, ['name' => 'Ayşe', 'location_id' => $this->moda->getKey()]);
        $this->staffToken = $this->staffToken($this->device, $this->manager);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function api(string $method, string $path, array $data = []): TestResponse
    {
        return $this->json($method, self::BASE.$path, $data, ['Authorization' => 'Bearer '.$this->device, 'X-Staff-Token' => $this->staffToken]);
    }

    public function test_areas_and_tables_are_written_for_the_device_branch(): void
    {
        $area = $this->api('POST', '/areas', ['name' => 'Bahçe'])->assertCreated()->json('id');
        $this->api('POST', '/areas', ['name' => 'Bahçe'])->assertUnprocessable();

        $table = $this->api('POST', '/tables', ['name' => 'B1', 'area_id' => $area, 'capacity' => 6, 'x' => 100, 'y' => 200])->assertCreated()->json('id');
        $this->api('PATCH', '/tables/'.$table, ['capacity' => 2])->assertOk();
        $this->api('PUT', '/tables/layout', ['tables' => [['id' => $table, 'x' => 300, 'y' => 40, 'width' => 150]]])->assertNoContent();

        $this->inTenant($this->tenant, function () use ($table, $area): void {
            $row = LocationTable::query()->findOrFail($table);
            $this->assertSame($this->moda->getKey(), $row->location_id);
            $this->assertSame($area, $row->location_area_id);
            $this->assertSame([2, 300, 40, 150, 'B1'], [$row->capacity, $row->pos_x, $row->pos_y, $row->pos_width, $row->name]);
            $this->assertNotNull($row->qrCode);
        });

        $this->api('PATCH', '/areas/'.$area, ['name' => 'Teras'])->assertOk();
        $this->api('DELETE', '/areas/'.$area)->assertNoContent();
        $this->api('DELETE', '/tables/'.$table)->assertNoContent();
        $this->inTenant($this->tenant, fn () => $this->assertSame(0, LocationTable::query()->count()));
    }

    public function test_another_branch_records_are_not_found(): void
    {
        [$area, $table] = $this->inTenant($this->tenant, function (): array {
            $area = LocationArea::query()->create(['location_id' => $this->cihangir->getKey(), 'name' => 'Salon']);
            $table = LocationTable::query()->create(['location_id' => $this->cihangir->getKey(), 'name' => 'X']);

            return [$area->getKey(), $table->getKey()];
        });

        $this->api('PATCH', '/areas/'.$area, ['name' => 'Ele geçir'])->assertNotFound()->assertJsonPath('error', 'not_found');
        $this->api('DELETE', '/tables/'.$table)->assertNotFound();
        $this->api('PUT', '/tables/layout', ['tables' => [['id' => $table, 'x' => 1, 'y' => 1]]])->assertUnprocessable();
        $this->api('POST', '/tables', ['name' => 'Y', 'area_id' => $area])->assertUnprocessable();
    }

    public function test_the_table_limit_is_a_json_refusal(): void
    {
        foreach (['1', '2', '3'] as $name) {
            $this->api('POST', '/tables', ['name' => $name])->assertCreated();
        }

        $this->api('POST', '/tables', ['name' => '4'])->assertUnprocessable()->assertJsonPath('error', 'plan_limit');
    }

    public function test_new_categories_go_to_the_pos_menu_chosen_on_the_web(): void
    {
        $menu = $this->menu($this->tenant, 'ana', [$this->moda]);

        $this->api('POST', '/categories', ['name' => 'Tatlılar', 'station' => 'cold'])->assertUnprocessable()->assertJsonPath('error', 'pos_menu_missing');

        $this->inTenant($this->tenant, fn () => app(LocationPosSettingsService::class)->save($this->moda, ['pos_menu_id' => $menu->getKey()]));
        $id = $this->api('POST', '/categories', ['name' => 'Tatlılar', 'station' => 'cold', 'vat_rate' => 20])->assertCreated()->json('id');

        $this->inTenant($this->tenant, function () use ($id, $menu): void {
            $category = MenuCategory::query()->findOrFail($id);
            $this->assertSame($menu->getKey(), $category->menu_id);
            $this->assertSame('Tatlılar', $category->translate('tr')?->name);
            $this->assertSame('cold', $category->kitchen_station->value);
            $this->assertSame(20, $category->vat_rate);
        });

        $this->api('PATCH', '/categories/'.$id, ['vat_rate' => 7])->assertUnprocessable();
    }

    public function test_items_are_saved_with_variants_and_the_description_is_kept(): void
    {
        $menu = $this->menu($this->tenant, 'ana', [$this->moda]);
        $category = $this->category($menu, 'İçecekler');
        $raki = $this->item($category, 'Rakı', null);
        $variant = $this->inTenant($this->tenant, function () use ($raki) {
            $raki->translations()->where('locale', 'tr')->update(['description' => 'Yeni Rakı']);
            $variant = $raki->variants()->create(['price' => 30000, 'is_default' => true]);
            $variant->translations()->create(['locale' => 'tr', 'name' => '35 cl']);
            $old = $raki->variants()->create(['price' => 1]);
            $old->translations()->create(['locale' => 'tr', 'name' => 'Eski']);

            return $variant;
        });

        $this->api('PUT', '/items/'.$raki->public_id, [
            'category_id' => $category->getKey(),
            'name' => 'Rakı (Yeni)',
            'price' => null,
            'vat_rate' => 20,
            'variants' => [
                ['id' => $variant->public_id, 'name' => '35 cl', 'price' => 32000, 'default' => true],
                ['name' => '70 cl', 'price' => 58000],
            ],
        ])->assertOk();

        $this->inTenant($this->tenant, function () use ($raki): void {
            $raki->refresh();
            $this->assertSame('Rakı (Yeni)', $raki->translate('tr')?->name);
            $this->assertSame('Yeni Rakı', $raki->translate('tr')?->description);
            $this->assertSame(20, $raki->vat_rate);
            $prices = $raki->variants()->orderBy('sort_order')->pluck('price')->all();
            $this->assertSame([32000, 58000], $prices);
        });

        $new = $this->api('POST', '/items', ['category_id' => $category->getKey(), 'name' => 'Ayran', 'price' => 4000])->assertCreated()->json('id');
        $this->inTenant($this->tenant, fn () => $this->assertSame(4000, MenuItem::query()->where('public_id', $new)->sole()->price));

        $this->api('DELETE', '/items/'.$new)->assertNoContent();
    }

    public function test_sold_out_is_branch_state(): void
    {
        $item = $this->item($this->category($this->menu($this->tenant, 'ana', [$this->moda]), 'Izgara'), 'Adana');

        $this->api('PUT', '/items/'.$item->public_id.'/sold-out', ['sold_out' => true])->assertNoContent();
        $this->inTenant($this->tenant, fn () => $this->assertTrue(LocationItemState::query()->where('location_id', $this->moda->getKey())->sole()->is_sold_out));

        $this->api('PUT', '/items/'.$item->public_id.'/sold-out', ['sold_out' => false])->assertNoContent();
        $this->inTenant($this->tenant, fn () => $this->assertSame(0, LocationItemState::query()->count()));
    }

    public function test_menus_of_other_branches_are_out_of_reach_and_shared_menus_need_an_every_branch_manager(): void
    {
        $foreign = $this->item($this->category($this->menu($this->tenant, 'sube', [$this->cihangir]), 'Şube'), 'Başka');
        $this->api('PUT', '/items/'.$foreign->public_id.'/sold-out', ['sold_out' => true])->assertNotFound();

        $shared = $this->category($this->menu($this->tenant, 'ortak', [$this->moda, $this->cihangir]), 'Ortak');
        $this->api('PATCH', '/categories/'.$shared->getKey(), ['name' => 'Değişti'])->assertForbidden()->assertJsonPath('error', 'menu_shared');

        $boss = $this->posStaff($this->tenant, ['name' => 'Patron', 'location_id' => null], '9999');
        $this->staffToken = $this->staffToken($this->device, $boss, '9999');
        $this->api('PATCH', '/categories/'.$shared->getKey(), ['name' => 'Değişti'])->assertOk();
    }

    public function test_another_tenant_content_is_never_reached(): void
    {
        $other = $this->subscribedTenant('baska', ['desktop_pos' => 1]);
        $branch = $this->location($other, 'x', true);
        $item = $this->item($this->category($this->menu($other, 'm', [$branch]), 'Yabancı'), 'Yabancı');
        $staff = $this->posStaff($other, ['name' => 'Yabancı', 'location_id' => $branch->getKey()]);

        $this->api('PUT', '/items/'.$item->public_id.'/sold-out', ['sold_out' => true])->assertNotFound();
        $this->api('PATCH', '/categories/'.$item->menu_category_id, ['name' => 'x'])->assertNotFound();
        $this->api('PATCH', '/staff/'.$staff->public_id, ['name' => 'x'])->assertNotFound();
    }

    public function test_staff_of_the_branch_are_managed_but_not_yourself(): void
    {
        $id = $this->api('POST', '/staff', ['name' => 'Mehmet', 'role' => 'waiter', 'pin' => '5678'])->assertCreated()->json('id');

        $this->inTenant($this->tenant, function () use ($id): void {
            $staff = PosStaff::query()->where('public_id', $id)->sole();
            $this->assertSame($this->moda->getKey(), $staff->location_id);
        });

        $this->api('PATCH', '/staff/'.$id, ['role' => 'cashier', 'active' => false])->assertOk();
        $this->api('PUT', '/staff/'.$id.'/pin', ['pin' => '12'])->assertUnprocessable();
        $this->api('PUT', '/staff/'.$id.'/pin', ['pin' => '1111'])->assertNoContent();
        $this->api('DELETE', '/staff/'.$id)->assertNoContent();

        $this->api('PATCH', '/staff/'.$this->manager->public_id, ['role' => 'waiter'])->assertUnprocessable()->assertJsonPath('error', 'staff_self');
        $this->api('DELETE', '/staff/'.$this->manager->public_id)->assertUnprocessable();

        $everyBranch = $this->posStaff($this->tenant, ['name' => 'Patron', 'location_id' => null], '9999');
        $this->api('PATCH', '/staff/'.$everyBranch->public_id, ['name' => 'x'])->assertNotFound();
    }

    public function test_pos_settings_but_not_the_pos_menu(): void
    {
        $menu = $this->menu($this->tenant, 'ana', [$this->moda]);

        $this->api('PATCH', '/pos-settings', ['tax_office' => 'Kadıköy', 'service_charge_percent' => 10, 'pos_menu_id' => $menu->getKey()])->assertNoContent();

        $this->inTenant($this->tenant, function (): void {
            $setting = app(LocationPosSettingsService::class)->for($this->moda);
            $this->assertSame('Kadıköy', $setting->tax_office);
            $this->assertSame(10, $setting->service_charge_percent);
            $this->assertNull($setting->pos_menu_id);
        });

        $this->api('PATCH', '/pos-settings', ['service_charge_percent' => 40])->assertUnprocessable();
    }
}
