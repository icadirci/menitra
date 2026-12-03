<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop;

use App\Enums\KitchenStation;
use App\Enums\PosStaffRole;
use App\Exceptions\CrossTenantWriteException;
use App\Filament\App\Pages\ManagePosStaff;
use App\Models\Location;
use App\Models\LocationArea;
use App\Models\LocationTable;
use App\Models\PosStaff;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Locations\LocationAreaService;
use App\Services\Locations\LocationTableService;
use App\Services\Menus\MenuContentService;
use App\Services\Pos\LocationPosSettingsService;
use App\Services\Pos\PosStaffService;
use App\Support\PosPin;
use App\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Menitra Desktop master data (docs/desktop-plan.md § Faz D2): VAT and
 * kitchen station, areas and table layout, till staff, till settings.
 */
class PosMasterDataTest extends TestCase
{
    use BuildsMenus, RefreshDatabase;

    private Tenant $tenant;

    private Location $moda;

    private Location $cihangir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak', ['desktop_pos' => 1]);
        $this->moda = $this->location($this->tenant, 'moda', true);
        $this->cihangir = $this->location($this->tenant, 'cihangir');
        app(TenantContext::class)->set($this->tenant);
    }

    private function assertInvalid(string $field, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected a validation error on [{$field}].");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    public function test_categories_get_the_default_vat_rate_and_a_kitchen_station(): void
    {
        $menu = $this->menu($this->tenant, 'ana', [$this->moda]);
        $service = app(MenuContentService::class);

        $category = $service->saveCategory($menu, ['translations' => ['tr' => ['name' => 'İçecekler']]]);
        $this->assertSame(10, $category->fresh()->vat_rate);
        $this->assertSame(KitchenStation::Hot, $category->fresh()->kitchen_station);

        $service->saveCategory($menu, ['vat_rate' => 20, 'kitchen_station' => 'bar', 'translations' => ['tr' => ['name' => 'İçecekler']]], $category);
        $this->assertSame(20, $category->fresh()->vat_rate);
        $this->assertSame(KitchenStation::Bar, $category->fresh()->kitchen_station);

        $this->assertInvalid('vat_rate', fn () => $service->saveCategory($menu, ['vat_rate' => 18, 'translations' => ['tr' => ['name' => 'X']]], $category));
        $this->assertInvalid('kitchen_station', fn () => $service->saveCategory($menu, ['kitchen_station' => 'oven', 'translations' => ['tr' => ['name' => 'X']]], $category));
    }

    public function test_items_may_override_the_vat_rate(): void
    {
        $category = $this->category($this->menu($this->tenant, 'ana', [$this->moda]), 'Ana yemek');
        $service = app(MenuContentService::class);

        $item = $service->saveItem(['menu_category_id' => $category->getKey(), 'price' => 25000, 'vat_rate' => 1, 'translations' => ['tr' => ['name' => 'Ekmek']]]);
        $this->assertSame(1, $item->fresh()->vat_rate);

        $service->saveItem(['vat_rate' => null, 'translations' => ['tr' => ['name' => 'Ekmek']]], $item);
        $this->assertNull($item->fresh()->vat_rate);

        $this->assertInvalid('vat_rate', fn () => $service->saveItem(['vat_rate' => 8, 'translations' => ['tr' => ['name' => 'Ekmek']]], $item));
    }

    public function test_areas_are_unique_per_branch_and_keep_their_tables_when_deleted(): void
    {
        $areas = app(LocationAreaService::class);
        $tables = app(LocationTableService::class);

        $salon = $areas->create($this->moda, ' Salon ');
        $areas->create($this->cihangir, 'Salon');
        $this->assertSame('Salon', $salon->name);
        $this->assertInvalid('name', fn () => $areas->create($this->moda, 'Salon'));

        $table = $tables->create($this->moda, ['name' => 'Masa 1', 'location_area_id' => $salon->getKey(), 'capacity' => 6]);
        $this->assertSame($salon->getKey(), $table->fresh()->location_area_id);
        $this->assertSame(6, $table->fresh()->capacity);

        $areas->delete($salon);
        $this->assertNull($table->fresh()->location_area_id);
        $this->assertSame(1, LocationTable::query()->count());
    }

    public function test_a_table_never_gets_an_area_of_another_branch(): void
    {
        $garden = app(LocationAreaService::class)->create($this->cihangir, 'Bahçe');

        $this->assertInvalid('location_area_id', fn () => app(LocationTableService::class)->create($this->moda, ['name' => 'Masa 1', 'location_area_id' => $garden->getKey()]));
        $this->assertSame(0, LocationTable::query()->count());

        // The composite FK refuses it too.
        $table = app(LocationTableService::class)->create($this->moda, ['name' => 'Masa 1']);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('location_tables')->where('id', $table->getKey())->update(['location_area_id' => $garden->getKey()]);
    }

    public function test_layout_updates_only_tables_of_the_branch(): void
    {
        $tables = app(LocationTableService::class);
        $one = $tables->create($this->moda, ['name' => '1']);
        $other = $tables->create($this->cihangir, ['name' => '1']);

        $tables->updateLayout($this->moda, [['id' => $one->getKey(), 'pos_x' => 120, 'pos_y' => 80, 'pos_width' => 160]]);
        $this->assertSame([120, 80, 160], [$one->fresh()->pos_x, $one->fresh()->pos_y, $one->fresh()->pos_width]);

        $this->assertInvalid('tables', fn () => $tables->updateLayout($this->moda, [['id' => $other->getKey(), 'pos_x' => 1, 'pos_y' => 1]]));
        $this->assertInvalid('pos_x', fn () => $tables->updateLayout($this->moda, [['id' => $one->getKey(), 'pos_x' => -5]]));
        $this->assertNull($other->fresh()->pos_x);
    }

    public function test_staff_pins_are_stored_only_as_pbkdf2_hashes(): void
    {
        $staff = app(PosStaffService::class)->create(['name' => 'Ayşe', 'role' => 'cashier', 'location_id' => $this->moda->getKey()], '1234');

        $row = DB::table('pos_staff')->where('id', $staff->getKey())->first();
        $this->assertNotSame('1234', $row->pin_hash);
        $this->assertSame(64, strlen($row->pin_hash));
        $this->assertSame(PosPin::ITERATIONS, (int) $row->pin_iterations);
        $this->assertTrue(PosPin::verify('1234', $row->pin_hash, $row->pin_salt, (int) $row->pin_iterations));
        $this->assertFalse(PosPin::verify('4321', $row->pin_hash, $row->pin_salt, (int) $row->pin_iterations));
        $this->assertArrayNotHasKey('pin_hash', $staff->toArray());

        app(PosStaffService::class)->changePin($staff, '9876');
        $staff->refresh();
        $this->assertTrue(PosPin::verify('9876', $staff->pin_hash, $staff->pin_salt, $staff->pin_iterations));

        $this->assertInvalid('pin', fn () => app(PosStaffService::class)->create(['name' => 'X', 'role' => 'waiter'], '12a4'));
        $this->assertInvalid('role', fn () => app(PosStaffService::class)->create(['name' => 'X', 'role' => 'owner'], '1234'));
    }

    public function test_staff_never_get_a_branch_of_another_tenant(): void
    {
        app(TenantContext::class)->clear();
        $other = $this->subscribedTenant('baska');
        $foreign = $this->location($other, 'x', true);
        app(TenantContext::class)->set($this->tenant);

        $this->assertInvalid('location_id', fn () => app(PosStaffService::class)->create(['name' => 'X', 'role' => 'waiter', 'location_id' => $foreign->getKey()], '1234'));

        $staff = $this->inTenant($other, fn () => app(PosStaffService::class)->create(['name' => 'Y', 'role' => 'waiter'], '1234'));
        $this->expectException(CrossTenantWriteException::class);
        app(PosStaffService::class)->delete($staff);
    }

    public function test_the_desktop_menu_must_be_attached_to_the_branch(): void
    {
        $attached = $this->menu($this->tenant, 'ana', [$this->moda]);
        $elsewhere = $this->menu($this->tenant, 'diger', [$this->cihangir]);
        $settings = app(LocationPosSettingsService::class);

        $this->assertInvalid('pos_menu_id', fn () => $settings->save($this->moda, ['pos_menu_id' => $elsewhere->getKey()]));

        $saved = $settings->save($this->moda, ['pos_menu_id' => $attached->getKey(), 'tax_number' => '12345678901', 'service_charge_percent' => 10]);
        $this->assertSame($attached->getKey(), $saved->fresh()->pos_menu_id);
        $this->assertSame('12345678901', $saved->fresh()->tax_number);
        // Encrypted at rest.
        $this->assertNotSame('12345678901', DB::table('location_pos_settings')->value('tax_number'));

        $this->assertInvalid('service_charge_percent', fn () => $settings->save($this->moda, ['service_charge_percent' => 40]));
    }

    private function staffPage(User $user): Testable
    {
        $this->actingAs($user);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->tenant);

        return Livewire::test(ManagePosStaff::class);
    }

    private function member(string $role, Location ...$locations): User
    {
        $membership = TenantMembership::factory()->for($this->tenant)->{$role}()->create();
        $membership->locations()->attach(array_map(fn (Location $location) => $location->getKey(), $locations));

        return $membership->user;
    }

    public function test_staff_page_access_and_branch_rules(): void
    {
        $owner = TenantMembership::factory()->for($this->tenant)->create()->user;
        $manager = $this->member('manager', $this->moda);

        $this->actingAs($this->member('branchStaff', $this->moda))->get('/app/konak/pos-staff')->assertForbidden();
        $this->actingAs($manager)->get('/app/konak/pos-staff')->assertOk();

        // Owner: every branch allowed.
        $this->staffPage($owner)
            ->callAction('create', data: ['name' => 'Ali', 'role' => 'manager', 'location_id' => null, 'pin' => '1111', 'pin_confirmation' => '1111'])
            ->assertHasNoActionErrors();
        $this->assertNull(PosStaff::query()->where('name', 'Ali')->sole()->location_id);

        // Manager: not "every branch", not another branch.
        $this->staffPage($manager)
            ->callAction('create', data: ['name' => 'Veli', 'role' => 'waiter', 'location_id' => $this->cihangir->getKey(), 'pin' => '2222', 'pin_confirmation' => '2222'])
            ->assertForbidden();
        $this->staffPage($manager)
            ->callAction('create', data: ['name' => 'Veli', 'role' => 'waiter', 'location_id' => $this->moda->getKey(), 'pin' => '2222', 'pin_confirmation' => '2222'])
            ->assertHasNoActionErrors();

        $this->assertSame(['Ali', 'Veli'], PosStaff::query()->orderBy('id')->pluck('name')->all());
        $this->assertSame(PosStaffRole::Waiter, PosStaff::query()->where('name', 'Veli')->sole()->role);

        // A manager can't change the owner's "every branch" staff.
        $this->assertFalse($manager->can('update', PosStaff::query()->where('name', 'Ali')->sole()));
    }

    public function test_pin_confirmation_must_match(): void
    {
        $this->staffPage(TenantMembership::factory()->for($this->tenant)->create()->user)
            ->callAction('create', data: ['name' => 'Ali', 'role' => 'waiter', 'location_id' => null, 'pin' => '1111', 'pin_confirmation' => '1112'])
            ->assertHasActionErrors(['pin_confirmation']);

        $this->assertSame(0, PosStaff::query()->count());
        $this->assertSame(0, LocationArea::query()->count());
    }
}
