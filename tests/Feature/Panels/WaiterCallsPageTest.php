<?php

declare(strict_types=1);

namespace Tests\Feature\Panels;

use App\Enums\WaiterCallReason;
use App\Filament\App\Livewire\WaiterCallAlerts;
use App\Filament\App\Pages\WaiterCalls;
use App\Models\Location;
use App\Models\LocationTable;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Models\WaiterCall;
use App\Services\Locations\LocationTableService;
use App\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Waiter calls in /app (docs/architecture/notifications.md, phase N2): the
 * calls page (every member, own branches) and the pop-ups for owners and
 * managers (WaiterCallAlerts).
 */
class WaiterCallsPageTest extends TestCase
{
    use BuildsMenus, RefreshDatabase;

    private Tenant $tenant;

    private Location $moda;

    private Location $cihangir;

    private LocationTable $modaTable;

    private LocationTable $cihangirTable;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak', ['waiter_call' => 1]);
        $this->tenant->forceFill(['waiter_calls_enabled' => true])->save();
        $this->moda = $this->location($this->tenant, 'moda', true);
        $this->cihangir = $this->location($this->tenant, 'cihangir');

        [$this->modaTable, $this->cihangirTable] = $this->inTenant($this->tenant, fn (): array => [
            app(LocationTableService::class)->create($this->moda, ['name' => 'Masa 1']),
            app(LocationTableService::class)->create($this->cihangir, ['name' => 'Bahçe 2']),
        ]);
    }

    private function member(string $role, Location ...$locations): User
    {
        $membership = TenantMembership::factory()->for($this->tenant)->{$role}()->create();
        $membership->locations()->attach(array_map(fn (Location $location) => $location->getKey(), $locations));

        return $membership->user;
    }

    private function owner(): User
    {
        return TenantMembership::factory()->for($this->tenant)->create()->user;
    }

    private function enter(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->tenant);
        app(TenantContext::class)->set($this->tenant);
    }

    private function callFrom(LocationTable $table, WaiterCallReason $reason = WaiterCallReason::Waiter): WaiterCall
    {
        return $this->inTenant($this->tenant, fn (): WaiterCall => WaiterCall::query()->create([
            'location_id' => $table->location_id,
            'location_table_id' => $table->id,
            'reason' => $reason,
        ]));
    }

    public function test_members_see_the_calls_of_their_own_branches(): void
    {
        $moda = $this->callFrom($this->modaTable);
        $cihangir = $this->callFrom($this->cihangirTable, WaiterCallReason::Bill);

        $this->enter($this->owner());
        Livewire::test(WaiterCalls::class)->assertCanSeeTableRecords([$moda, $cihangir]);

        $this->enter($this->member('branchStaff', $this->moda));
        Livewire::test(WaiterCalls::class)
            ->assertCanSeeTableRecords([$moda])
            ->assertCanNotSeeTableRecords([$cihangir])
            ->assertActionHidden('enableAlerts');

        $this->enter($this->member('manager', $this->cihangir));
        Livewire::test(WaiterCalls::class)
            ->assertCanSeeTableRecords([$cihangir])
            ->assertCanNotSeeTableRecords([$moda])
            ->assertActionVisible('enableAlerts');
    }

    public function test_the_page_is_reachable_over_http_with_the_alerts_component(): void
    {
        $this->actingAs($this->owner())
            ->get('http://localhost/app/konak/waiter-calls')
            ->assertOk()
            ->assertSee(__('panels.app.waiter_calls.title'))
            ->assertSeeLivewire(WaiterCallAlerts::class);
    }

    public function test_owners_get_a_pop_up_for_each_new_call(): void
    {
        $this->callFrom($this->modaTable); // older than the page: not announced

        $this->enter($this->owner());
        $alerts = Livewire::test(WaiterCallAlerts::class)->assertSet('active', true);

        $this->callFrom($this->cihangirTable, WaiterCallReason::Bill);
        $title = __('panels.app.waiter_calls.alert.bill', ['table' => 'Bahçe 2']);

        $alerts->call('check')
            ->assertNotified($title)
            ->assertDispatched('menitra-waiter-call', title: $title);

        // Already announced: the next poll is silent.
        $alerts->call('check')->assertNotDispatched('menitra-waiter-call');
    }

    public function test_managers_get_pop_ups_only_for_their_branches_and_branch_staff_none(): void
    {
        $this->enter($this->member('manager', $this->cihangir));
        $alerts = Livewire::test(WaiterCallAlerts::class)->assertSet('active', true);

        $this->callFrom($this->modaTable);
        $alerts->call('check')->assertNotDispatched('menitra-waiter-call');

        $this->callFrom($this->cihangirTable);
        $alerts->call('check')->assertDispatched('menitra-waiter-call');

        $this->enter($this->member('branchStaff', $this->moda, $this->cihangir));
        Livewire::test(WaiterCallAlerts::class)
            ->assertSet('active', false)
            ->assertDontSeeHtml('wire:poll');
    }

    public function test_no_pop_ups_while_calls_are_switched_off(): void
    {
        $this->tenant->forceFill(['waiter_calls_enabled' => false])->save();

        $this->enter($this->owner());
        Livewire::test(WaiterCallAlerts::class)->assertSet('active', false);
    }

    public function test_a_client_cannot_move_the_last_seen_call(): void
    {
        $this->enter($this->owner());

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(WaiterCallAlerts::class)->set('lastId', 0);
    }
}
