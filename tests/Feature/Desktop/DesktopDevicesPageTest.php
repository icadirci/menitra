<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Filament\App\Pages\ManageDesktopDevices;
use App\Models\DesktopDevice;
use App\Models\DesktopPairingCode;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Desktop\DesktopPairingService;
use App\Services\Subscription\FeatureGate;
use App\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * /app → Desktop devices (ManageDesktopDevices).
 */
class DesktopDevicesPageTest extends TestCase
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
    }

    private function owner(): User
    {
        return TenantMembership::factory()->for($this->tenant)->create()->user;
    }

    private function member(string $role, Location ...$locations): User
    {
        $membership = TenantMembership::factory()->for($this->tenant)->{$role}()->create();
        $membership->locations()->attach(array_map(fn (Location $location) => $location->getKey(), $locations));

        return $membership->user;
    }

    private function page(User $user): Testable
    {
        $this->actingAs($user);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->tenant);
        app(TenantContext::class)->set($this->tenant);

        return Livewire::test(ManageDesktopDevices::class);
    }

    private function device(Location $location): DesktopDevice
    {
        $code = $this->inTenant($this->tenant, fn (): string => app(DesktopPairingService::class)->createCode($location, DesktopDeviceRole::Pos, 'Kasa '.$location->slug, null));
        app(FeatureGate::class)->flush();
        $this->postJson('http://localhost/api/desktop/v1/pair', ['code' => $code])->assertCreated();

        return DesktopDevice::withoutTenantScope()->latest('id')->firstOrFail();
    }

    public function test_page_access_by_role(): void
    {
        $this->actingAs($this->owner())->get('/app/konak/desktop-devices')->assertOk();
        $this->actingAs($this->member('manager', $this->moda))->get('/app/konak/desktop-devices')->assertOk();
        $this->actingAs($this->member('branchStaff', $this->moda))->get('/app/konak/desktop-devices')->assertForbidden();
    }

    public function test_owner_creates_a_pairing_code_shown_once(): void
    {
        $this->page($this->owner())
            ->callAction('pair', data: ['location_id' => $this->cihangir->getKey(), 'role' => 'waiter', 'name' => 'Garson 1'])
            ->assertHasNoActionErrors();

        $code = $this->inTenant($this->tenant, fn () => DesktopPairingCode::query()->sole());
        $this->assertSame($this->cihangir->getKey(), $code->location_id);
        $this->assertSame(DesktopDeviceRole::Waiter, $code->role);
        $this->assertSame('Garson 1', $code->name);
        $this->assertTrue($code->expires_at->isFuture());
    }

    public function test_a_manager_pairs_only_for_assigned_branches(): void
    {
        $this->page($this->member('manager', $this->moda))
            ->callAction('pair', data: ['location_id' => $this->cihangir->getKey(), 'role' => 'pos', 'name' => 'Kasa'])
            ->assertForbidden();

        $this->assertSame(0, DesktopPairingCode::withoutTenantScope()->count());
    }

    public function test_the_pair_action_is_disabled_without_the_plan_feature(): void
    {
        $basic = $this->subscribedTenant('temel');
        $this->location($basic, 'x', true);
        $this->tenant = $basic;

        $this->page(TenantMembership::factory()->for($basic)->create()->user)
            ->assertActionDisabled('pair')
            ->assertSee(__('panels.app.desktop.not_in_plan'));
    }

    public function test_devices_are_listed_per_accessible_branch_and_can_be_revoked(): void
    {
        $moda = $this->device($this->moda);
        $cihangir = $this->device($this->cihangir);

        $this->page($this->member('manager', $this->moda))
            ->assertCanSeeTableRecords([$moda])
            ->assertCanNotSeeTableRecords([$cihangir])
            ->callTableAction('revoke', $moda)
            ->assertNotified(__('panels.app.desktop.notifications.revoked'));

        $this->assertNotNull($moda->fresh()->revoked_at);
        $this->assertNull($cihangir->fresh()->revoked_at);
    }
}
