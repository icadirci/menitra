<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Models\Location;
use App\Models\MenuCategory;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Desktop\DesktopPairingService;
use App\Services\Locations\LocationAreaService;
use App\Services\Locations\LocationTableService;
use App\Services\Locations\StockService;
use App\Services\Pos\LocationPosSettingsService;
use App\Services\Pos\PosStaffService;
use App\Services\Subscription\FeatureGate;
use App\Support\PosPin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * GET /api/desktop/v1/catalog (docs/desktop-plan.md § Faz D3).
 */
class DesktopCatalogTest extends TestCase
{
    use BuildsMenus, RefreshDatabase;

    private const string CATALOG = 'http://localhost/api/desktop/v1/catalog';

    private Tenant $tenant;

    private Location $moda;

    private Location $cihangir;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak', ['desktop_pos' => 1]);
        $this->moda = $this->location($this->tenant, 'moda', true);
        $this->cihangir = $this->location($this->tenant, 'cihangir');
        $this->token = $this->pairDevice($this->tenant, $this->moda);
    }

    private function pairDevice(Tenant $tenant, Location $location): string
    {
        $code = $this->inTenant($tenant, fn (): string => app(DesktopPairingService::class)->createCode($location, DesktopDeviceRole::Pos, 'Kasa', null));
        app(FeatureGate::class)->flush();

        return $this->postJson('http://localhost/api/desktop/v1/pair', ['code' => $code])->assertCreated()->json('token');
    }

    private function catalog(array $headers = [], ?string $token = null): TestResponse
    {
        return $this->getJson(self::CATALOG, $headers + ['Authorization' => 'Bearer '.($token ?? $this->token)]);
    }

    /**
     * @return array{MenuCategory, MenuCategory}
     */
    private function content(): array
    {
        $menu = $this->menu($this->tenant, 'ana', [$this->moda], name: 'Akşam');
        $grill = $this->category($menu, 'Izgaralar');
        $drinks = $this->category($menu, 'İçecekler');
        $this->inTenant($this->tenant, function () use ($grill, $drinks): void {
            $grill->update(['kitchen_station' => 'grill']);
            $drinks->update(['kitchen_station' => 'bar', 'vat_rate' => 20]);
        });

        $adana = $this->item($grill, 'Adana', 45000);
        $this->item($grill, 'Gizli tabak', 10000, ['is_visible' => false]);
        $raki = $this->item($drinks, 'Rakı', null);
        $this->item($drinks, 'Ayran', 4000, ['vat_rate' => 10]);

        $this->inTenant($this->tenant, function () use ($raki, $adana): void {
            $raki->variants()->create(['price' => 30000, 'is_default' => true])->translations()->create(['locale' => 'tr', 'name' => '35 cl']);
            $raki->variants()->create(['price' => 55000])->translations()->create(['locale' => 'tr', 'name' => '70 cl']);
            app(StockService::class)->markSoldOut($this->moda, $adana);
        });

        // Another branch's menu never appears at moda.
        $this->item($this->category($this->menu($this->tenant, 'sube', [$this->cihangir]), 'Şube'), 'Başka şube ürünü');

        return [$grill, $drinks];
    }

    public function test_the_catalog_contains_the_branch_menu_with_vat_and_stations(): void
    {
        [$grill, $drinks] = $this->content();

        $response = $this->catalog()->assertOk()->assertHeader('ETag');

        $this->assertSame(['Akşam'], array_column($response->json('menus'), 'name'));
        $categories = collect($response->json('categories'))->keyBy('name');
        $this->assertSame('grill', $categories['Izgaralar']['station']);
        $this->assertSame(10, $categories['Izgaralar']['vat_rate']);
        $this->assertSame(20, $categories['İçecekler']['vat_rate']);

        $items = collect($response->json('items'))->keyBy('name');
        $this->assertEqualsCanonicalizing(['Adana', 'Gizli tabak', 'Rakı', 'Ayran'], $items->keys()->all());
        $this->assertSame(45000, $items['Adana']['price']);
        $this->assertTrue($items['Adana']['sold_out']);
        $this->assertFalse($items['Gizli tabak']['visible']);
        $this->assertSame(20, $items['Rakı']['vat_rate']);
        $this->assertNull($items['Rakı']['vat_rate_override']);
        $this->assertSame(10, $items['Ayran']['vat_rate']);
        $this->assertSame([30000, 55000], array_column($items['Rakı']['variants'], 'price'));
        $this->assertSame($grill->getKey(), $items['Adana']['category_id']);
        $this->assertSame([1, 10, 20], $response->json('pos.vat_rates'));
        $this->assertFalse($response->json('pos.can_add_categories'));
    }

    public function test_floor_plan_staff_and_settings_are_included(): void
    {
        $this->inTenant($this->tenant, function (): void {
            $salon = app(LocationAreaService::class)->create($this->moda, 'Salon');
            app(LocationTableService::class)->create($this->moda, ['name' => '1', 'location_area_id' => $salon->getKey(), 'capacity' => 2, 'pos_x' => 40, 'pos_y' => 60]);
            app(LocationTableService::class)->create($this->cihangir, ['name' => 'Başka']);

            $staff = app(PosStaffService::class);
            $staff->create(['name' => 'Ayşe', 'role' => 'manager', 'location_id' => null], '1234');
            $staff->create(['name' => 'Mehmet', 'role' => 'waiter', 'location_id' => $this->moda->getKey()], '5678');
            $staff->create(['name' => 'Başka şube', 'role' => 'waiter', 'location_id' => $this->cihangir->getKey()], '1111');
            $staff->update($staff->create(['name' => 'Ayrıldı', 'role' => 'waiter'], '2222'), ['is_active' => false]);

            app(LocationPosSettingsService::class)->save($this->moda, ['tax_office' => 'Kadıköy', 'receipt_footer' => 'Afiyet olsun', 'service_charge_percent' => 10]);
        });

        $response = $this->catalog()->assertOk();

        $this->assertSame(['Salon'], array_column($response->json('areas'), 'name'));
        $this->assertSame(['1'], array_column($response->json('tables'), 'name'));
        $this->assertSame(2, $response->json('tables.0.capacity'));
        $this->assertSame(40, $response->json('tables.0.x'));
        $this->assertSame($response->json('areas.0.id'), $response->json('tables.0.area_id'));

        $staff = collect($response->json('staff'))->keyBy('name');
        $this->assertEqualsCanonicalizing(['Ayşe', 'Mehmet'], $staff->keys()->all());
        $pin = $staff['Mehmet']['pin'];
        $this->assertSame('pbkdf2-sha256', $pin['algorithm']);
        $this->assertTrue(PosPin::verify('5678', $pin['hash'], $pin['salt'], $pin['iterations']));

        $this->assertSame('Kadıköy', $response->json('pos.tax_office'));
        $this->assertSame(10, $response->json('pos.service_charge_percent'));
    }

    public function test_an_unchanged_catalog_answers_304_and_a_change_a_new_etag(): void
    {
        [$grill] = $this->content();

        $etag = $this->catalog()->assertOk()->headers->get('ETag');
        $this->catalog(['If-None-Match' => $etag])->assertStatus(304);

        $this->inTenant($this->tenant, fn () => $grill->update(['kitchen_station' => 'hot']));

        $fresh = $this->catalog(['If-None-Match' => $etag])->assertOk()->headers->get('ETag');
        $this->assertNotSame($etag, $fresh);
    }

    public function test_another_tenant_never_leaks_into_the_catalog(): void
    {
        $this->content();

        $other = $this->subscribedTenant('baska', ['desktop_pos' => 1]);
        $otherBranch = $this->location($other, 'x', true);
        $this->item($this->category($this->menu($other, 'menu', [$otherBranch]), 'Yabancı'), 'Yabancı ürün');
        $this->inTenant($other, fn () => app(PosStaffService::class)->create(['name' => 'Yabancı', 'role' => 'manager'], '0000'));

        $mine = json_encode($this->catalog()->assertOk()->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Yabancı', $mine);

        $theirs = $this->catalog(token: $this->pairDevice($other, $otherBranch))->assertOk();
        $this->assertSame(['Yabancı ürün'], array_column($theirs->json('items'), 'name'));
    }

    public function test_the_catalog_needs_the_plan_feature(): void
    {
        $this->inTenant($this->tenant, fn () => Subscription::query()->update(['ended_at' => now()]));
        app(FeatureGate::class)->flush();

        $this->catalog()->assertForbidden()->assertJsonPath('error', 'feature_unavailable');
    }

    public function test_the_catalog_uses_a_bounded_number_of_queries(): void
    {
        $this->content();
        $this->catalog()->assertOk();

        DB::enableQueryLog();
        $this->catalog()->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Independent of the number of items: auth + gate + catalog.
        $this->assertLessThan(30, $count);
    }
}
