<?php

declare(strict_types=1);

namespace Tests\Feature\RestaurantApp;

use App\Enums\BillingInterval;
use App\Enums\PaymentMethod;
use App\Enums\SubscriptionStatus;
use App\Filament\Admin\Resources\Tenants\Pages\ViewTenant;
use App\Models\Location;
use App\Models\Payment;
use App\Models\PaymentSetting;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Admin\PaymentAdminService;
use App\Services\Billing\CheckoutService;
use App\Services\Subscription\SubscriptionService;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use App\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Support\BuildsBilling;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * /admin: the add-on is shown read-only on the tenant page (TenantInspector,
 * one tenant only), and approving a bank transfer applies the add-on that
 * was bought with it.
 */
class RestaurantAppAdminTest extends TestCase
{
    use BuildsBilling, BuildsMenus, RefreshDatabase;

    private Tenant $tenant;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->fakeGateway();
        $this->tenant = Tenant::factory()->create(['slug' => 'konak']);
        $this->plan = $this->pricedPlan('multi', 29_900, 239_200, [], ['max_locations' => 5]);
        app(SubscriptionService::class)->startTrial($this->tenant, $this->plan);
        Location::factory()->for($this->tenant)->create(['is_default' => true, 'slug' => 'moda']);
        $this->billingProfile($this->tenant);
    }

    private function choose(Tenant $tenant, RestaurantAppSelection $app): void
    {
        $this->inTenant($tenant, fn () => app(SubscriptionService::class)->setRestaurantApp(Subscription::query()->sole(), $app, RestaurantAppRates::current(), 'test'));
    }

    public function test_the_tenant_page_shows_the_add_on_read_only_and_only_this_tenants(): void
    {
        $this->choose($this->tenant, RestaurantAppSelection::make(1, 1, 2, 0));
        $other = Tenant::factory()->create(['slug' => 'baska']);
        app(SubscriptionService::class)->startTrial($other, $this->plan);
        Location::factory()->for($other)->create(['is_default' => true, 'slug' => 'yabanci-sube']);
        $this->choose($other, RestaurantAppSelection::make(1, 7, 0, 0));
        app(TenantContext::class)->clear();

        foreach ([User::factory()->superAdmin()->create(), User::factory()->platformStaff()->create()] as $admin) {
            $this->actingAs($admin);
            Filament::setCurrentPanel('admin');

            Livewire::test(ViewTenant::class, ['record' => $this->tenant->getRouteKey()])
                ->assertOk()
                ->assertSee(__('admin.tenants.sections.restaurant_app'))
                // 1 + 1 tills, 3 + 2 waiter devices, 1 kitchen display.
                ->assertSee('2 / 5 / 1')
                ->assertSee('1 / 2 / 0')
                // 999 + 249 + 2 × 69.
                ->assertSee('₺1.386,00')
                ->assertDontSee('yabanci-sube')
                ->assertDontSee('7 / 0 / 0');
        }
    }

    public function test_the_section_is_hidden_without_the_add_on(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(ViewTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertOk()
            ->assertDontSee(__('admin.tenants.sections.restaurant_app'));
    }

    public function test_approving_a_bank_transfer_applies_the_add_on_bought(): void
    {
        PaymentSetting::persisted()->fill(['card_enabled' => true, 'bank_transfer_enabled' => true, 'bank_account_holder' => 'Menitra Yazılım A.Ş.', 'bank_iban' => 'TR330006100519786457841326'])->save();
        $selection = RestaurantAppSelection::make(2, 0, 1, 0);
        $transfer = $this->inTenant($this->tenant, function () use ($selection): Payment {
            app(CheckoutService::class)->start($this->tenant, $this->ownerOf($this->tenant), $this->plan, BillingInterval::Monthly, '85.34.78.112', 'tr', 1, PaymentMethod::BankTransfer, $selection);

            return Payment::query()->sole();
        });
        app(TenantContext::class)->clear();

        // Plan 299 + 999 + 749 + 69.
        $this->assertSame(29_900 + 99_900 + 74_900 + 6_900, $transfer->amount);

        app(PaymentAdminService::class)->approve(User::factory()->superAdmin()->create(), $transfer);

        $subscription = $this->inTenant($this->tenant, fn (): Subscription => Subscription::query()->with('restaurantApp')->sole());
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertTrue($subscription->restaurantApp->selection()->equals($selection));
    }
}
