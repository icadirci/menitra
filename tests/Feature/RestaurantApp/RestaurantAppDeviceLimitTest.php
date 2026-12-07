<?php

declare(strict_types=1);

namespace Tests\Feature\RestaurantApp;

use App\Enums\BillingInterval;
use App\Enums\DesktopDeviceRole;
use App\Enums\PaymentMethod;
use App\Enums\PlanFeature;
use App\Exceptions\CrossTenantWriteException;
use App\Filament\App\Pages\Checkout;
use App\Filament\App\Pages\ManageDesktopDevices;
use App\Models\DesktopDevice;
use App\Models\Location;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanLimit;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RestaurantAppService;
use App\Services\Desktop\DesktopPairingService;
use App\Services\Desktop\DeviceAllowanceService;
use App\Services\Subscription\FeatureGate;
use App\Services\Subscription\SubscriptionService;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\PlanSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BuildsBilling;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Device limits of the restaurant app add-on (FeatureGate, DesktopPairingService,
 * AuthenticateDesktopDevice, DeviceAllowanceService): no add-on no devices,
 * unlimited during the trial, per role and covered branch afterwards, the
 * excess suspended (owner swaps), existing devices kept in grace.
 */
class RestaurantAppDeviceLimitTest extends TestCase
{
    use BuildsBilling, BuildsMenus, RefreshDatabase;

    private const string API = 'http://localhost/api/desktop/v1/';

    private Tenant $tenant;

    private Plan $plan;

    private Location $moda;

    private Location $kadikoy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Mail::fake();
        $this->fakeGateway();
        $this->tenant = Tenant::factory()->create(['slug' => 'konak']);
        $this->plan = $this->pricedPlan('multi', 29_900, 239_200, [], ['max_locations' => 5]);
        app(SubscriptionService::class)->startTrial($this->tenant, $this->plan);
        $this->moda = $this->location($this->tenant, 'moda', true);
        $this->kadikoy = $this->location($this->tenant, 'kadikoy');
        $this->billingProfile($this->tenant);
    }

    private function app(int $branches, int $pos = 0, int $waiter = 0, int $kitchen = 0): RestaurantAppSelection
    {
        return RestaurantAppSelection::make($branches, $pos, $waiter, $kitchen);
    }

    private function chooseInTrial(?RestaurantAppSelection $app): void
    {
        $this->inTenant($this->tenant, fn () => app(SubscriptionService::class)->setRestaurantApp(Subscription::query()->sole(), $app, $app === null ? null : RestaurantAppRates::current(), 'test'));
    }

    /**
     * Pays a monthly period starting now with $app (card, callback).
     */
    private function pay(?RestaurantAppSelection $app): void
    {
        $this->inTenant($this->tenant, function () use ($app): void {
            $subscription = Subscription::query()->latest('id')->first();

            if ($subscription->status->value === 'trialing') {
                $subscription->forceFill(['trial_ends_at' => CarbonImmutable::now()])->save();
            }

            app(CheckoutService::class)->start($this->tenant, $this->ownerOf($this->tenant), $this->plan, BillingInterval::Monthly, '85.34.78.112', 'tr', 1, PaymentMethod::Card, $app);
        });
        $payment = $this->inTenant($this->tenant, fn (): Payment => Payment::query()->latest('id')->firstOrFail());
        $this->gateway->paid($payment->provider_token, $payment->public_id, $payment->amount, (string) random_int(10_000_000, 99_999_999));
        $this->post('/billing/iyzico/callback', ['token' => $payment->provider_token])->assertStatus(303);
        app(TenantContext::class)->clear();
    }

    private function code(DesktopDeviceRole $role = DesktopDeviceRole::Pos, ?Location $location = null, string $name = 'Kasa'): string
    {
        return $this->inTenant($this->tenant, fn (): string => app(DesktopPairingService::class)->createCode($location ?? $this->moda, $role, $name, null));
    }

    private function redeem(string $code): TestResponse
    {
        return $this->postJson(self::API.'pair', ['code' => $code], ['X-Menitra-Desktop' => '0.1.0']);
    }

    /**
     * Pairs a device and returns its token.
     */
    private function device(DesktopDeviceRole $role = DesktopDeviceRole::Pos, ?Location $location = null, string $name = 'Kasa', int $seenMinutesAgo = 0): string
    {
        $token = $this->redeem($this->code($role, $location, $name))->assertCreated()->json('token');
        DesktopDevice::withoutTenantScope()->where('token_hash', hash('sha256', $token))->update(['last_seen_at' => now()->subMinutes($seenMinutesAgo)]);
        app(TenantContext::class)->clear();

        return $token;
    }

    private function api(string $token, string $path = 'notifications'): TestResponse
    {
        $response = $this->getJson(self::API.$path, ['Authorization' => 'Bearer '.$token, 'X-Menitra-Desktop' => '0.1.0']);
        app(TenantContext::class)->clear();

        return $response;
    }

    private function deviceNamed(string $name): DesktopDevice
    {
        return DesktopDevice::withoutTenantScope()->where('name', $name)->sole();
    }

    private function refused(string $message, \Closure $call): void
    {
        try {
            $call();
            $this->fail('accepted');
        } catch (ValidationException $exception) {
            $this->assertSame($message, collect($exception->errors())->flatten()->first());
        }
    }

    public function test_desktop_pos_is_no_longer_a_plan_feature(): void
    {
        $this->assertNull(PlanFeature::tryFrom('desktop_pos'));

        $this->seed(PlanSeeder::class);
        $this->assertSame(0, PlanLimit::query()->where('feature', 'desktop_pos')->count());
    }

    public function test_without_the_add_on_nothing_pairs_and_paired_devices_are_refused(): void
    {
        $this->chooseInTrial($this->app(1));
        $token = $this->device();
        $this->chooseInTrial(null);

        $this->refused(__('desktop.pairing_refused.app_required'), fn () => $this->code());
        $this->api($token)->assertForbidden()->assertJsonPath('error', 'feature_unavailable');
        // Session info still answers, so the app can explain why.
        $this->api($token, 'session')->assertOk()
            ->assertJsonPath('restaurant_app.active', false)
            ->assertJsonPath('plan.desktop_pos', false);
    }

    public function test_the_trial_has_no_device_limit_in_any_branch(): void
    {
        $this->chooseInTrial($this->app(1));

        foreach (range(1, 6) as $i) {
            $this->device(DesktopDeviceRole::Waiter, $i % 2 === 0 ? $this->kadikoy : $this->moda, "Garson {$i}");
        }

        $this->assertSame(6, DesktopDevice::withoutTenantScope()->whereNull('suspended_at')->count());
        $this->api($this->device(), 'session')->assertOk()
            ->assertJsonPath('restaurant_app.unlimited', true)
            ->assertJsonPath('restaurant_app.limits.pos', null);
    }

    public function test_after_payment_codes_respect_the_role_limit_and_covered_branches(): void
    {
        $this->pay($this->app(1, waiter: 1));

        // 1 till included: an open code reserves the place.
        $this->code();
        $this->refused(__('desktop.pairing_refused.device_limit', ['role' => DesktopDeviceRole::Pos->label(), 'limit' => 1]), fn () => $this->code());
        // 3 + 1 waiter devices.
        foreach (range(1, 4) as $i) {
            $this->code(DesktopDeviceRole::Waiter, name: "Garson {$i}");
        }
        $this->refused(__('desktop.pairing_refused.device_limit', ['role' => DesktopDeviceRole::Waiter->label(), 'limit' => 4]), fn () => $this->code(DesktopDeviceRole::Waiter));
        // Kadıköy is not covered (one branch, the default one).
        $this->refused(__('desktop.pairing_refused.location_not_covered'), fn () => $this->code(DesktopDeviceRole::Kitchen, $this->kadikoy));
    }

    public function test_redeeming_over_the_limit_answers_device_limit(): void
    {
        $this->chooseInTrial($this->app(1));
        $this->device();
        $code = $this->code(name: 'Kasa 2');
        $this->pay($this->app(1));

        $this->redeem($code)->assertForbidden()
            ->assertJsonPath('error', 'device_limit')
            ->assertJsonPath('role', 'pos')
            ->assertJsonPath('limit', 1);
    }

    public function test_paying_for_less_suspends_the_least_recently_seen_devices_and_keeps_their_sales_route(): void
    {
        $this->chooseInTrial($this->app(1));
        $recent = $this->device(name: 'Kasa 1', seenMinutesAgo: 1);
        $older = $this->device(name: 'Kasa 2', seenMinutesAgo: 30);
        $oldest = $this->device(name: 'Kasa 3', seenMinutesAgo: 60);
        $elsewhere = $this->device(DesktopDeviceRole::Kitchen, $this->kadikoy, 'Mutfak Kadıköy');

        $this->pay($this->app(1, pos: 1));

        $this->assertFalse($this->deviceNamed('Kasa 1')->isSuspended());
        $this->assertFalse($this->deviceNamed('Kasa 2')->isSuspended());
        $this->assertTrue($this->deviceNamed('Kasa 3')->isSuspended());
        $this->assertTrue($this->deviceNamed('Mutfak Kadıköy')->isSuspended(), 'outside the covered branch');

        $this->api($recent)->assertOk();
        $this->api($older)->assertOk();
        $this->api($oldest)->assertForbidden()->assertJsonPath('error', 'device_suspended');
        $this->api($elsewhere)->assertForbidden()->assertJsonPath('error', 'device_suspended');
        $this->api($oldest, 'session')->assertOk()
            ->assertJsonPath('restaurant_app.device_suspended', true)
            ->assertJsonPath('restaurant_app.limits.pos', 2)
            ->assertJsonPath('restaurant_app.usage.pos', 2);
    }

    public function test_the_owner_swaps_a_suspended_device_and_more_devices_resume_it(): void
    {
        $this->chooseInTrial($this->app(1));
        $this->device(name: 'Kasa 1', seenMinutesAgo: 1);
        $this->device(name: 'Kasa 2', seenMinutesAgo: 30);
        $this->pay($this->app(1));
        $allowance = fn (): DeviceAllowanceService => app(DeviceAllowanceService::class);

        $this->refused(
            __('desktop.pairing_refused.device_limit', ['role' => DesktopDeviceRole::Pos->label(), 'limit' => 1]),
            fn () => $this->inTenant($this->tenant, fn () => $allowance()->resume($this->deviceNamed('Kasa 2'))),
        );

        $this->inTenant($this->tenant, fn () => $allowance()->resume($this->deviceNamed('Kasa 2'), $this->deviceNamed('Kasa 1')));
        $this->assertTrue($this->deviceNamed('Kasa 1')->isSuspended());
        $this->assertFalse($this->deviceNamed('Kasa 2')->isSuspended());

        // The swap survives the next sync; one more till (prorated upgrade) resumes the other.
        $this->travel(5)->days();
        $this->pay($this->app(1, pos: 1));
        $this->assertFalse($this->deviceNamed('Kasa 1')->isSuspended());
        $this->assertFalse($this->deviceNamed('Kasa 2')->isSuspended());
    }

    public function test_grace_keeps_existing_devices_but_pairs_no_new_ones_and_expiry_stops_them(): void
    {
        $this->chooseInTrial($this->app(1));
        $token = $this->device();
        $this->pay($this->app(1));

        $this->travelTo($this->inTenant($this->tenant, fn () => Subscription::query()->sole()->current_period_ends_at)->addMinute());
        $this->artisan('subscriptions:process-lifecycle')->assertSuccessful();

        $this->api($token)->assertOk();
        $this->refused(__('desktop.pairing_refused.app_inactive'), fn () => $this->code(DesktopDeviceRole::Kitchen));

        $this->travel(8)->days();
        $this->artisan('subscriptions:process-lifecycle')->assertSuccessful();
        $this->api($token)->assertForbidden()->assertJsonPath('error', 'feature_unavailable');
    }

    public function test_a_decrease_at_the_period_end_suspends_the_excess(): void
    {
        $this->chooseInTrial($this->app(1));
        $this->device(DesktopDeviceRole::Waiter, name: 'Garson 1', seenMinutesAgo: 1);
        $this->device(DesktopDeviceRole::Waiter, name: 'Garson 2', seenMinutesAgo: 2);
        $this->device(DesktopDeviceRole::Waiter, name: 'Garson 3', seenMinutesAgo: 3);
        $this->device(DesktopDeviceRole::Waiter, name: 'Garson 4', seenMinutesAgo: 4);
        $this->pay($this->app(1, waiter: 1));
        $this->assertSame(0, DesktopDevice::withoutTenantScope()->whereNotNull('suspended_at')->count());

        $this->inTenant($this->tenant, fn () => app(RestaurantAppService::class)->scheduleDecrease($this->ownerOf($this->tenant), $this->app(1)));
        app(TenantContext::class)->clear();
        $this->assertSame(0, DesktopDevice::withoutTenantScope()->whereNotNull('suspended_at')->count(), 'not before the period end');

        $end = $this->inTenant($this->tenant, fn () => Subscription::query()->sole()->current_period_ends_at);
        $this->travelTo($end->subMinute());
        $this->inTenant($this->tenant, fn () => app(SubscriptionService::class)->renew(Subscription::query()->sole(), $end->addMonth()));
        $this->travel(2)->minutes();
        $this->artisan('subscriptions:process-lifecycle')->assertSuccessful();

        $this->assertTrue($this->deviceNamed('Garson 4')->isSuspended());
        $this->assertSame(3, DesktopDevice::withoutTenantScope()->whereNull('suspended_at')->count());
    }

    public function test_changing_covered_branches_moves_the_devices_that_work(): void
    {
        $this->chooseInTrial($this->app(1));
        $this->device(DesktopDeviceRole::Kitchen, $this->moda, 'Mutfak Moda');
        $this->device(DesktopDeviceRole::Kitchen, $this->kadikoy, 'Mutfak Kadıköy');
        $this->pay($this->app(1));
        $this->assertTrue($this->deviceNamed('Mutfak Kadıköy')->isSuspended());

        $this->inTenant($this->tenant, fn () => app(RestaurantAppService::class)->chooseLocations($this->ownerOf($this->tenant), [$this->kadikoy->getKey()]));

        $this->assertTrue($this->deviceNamed('Mutfak Moda')->isSuspended());
        $this->assertFalse($this->deviceNamed('Mutfak Kadıköy')->isSuspended());
    }

    public function test_the_checkout_page_warns_which_devices_will_be_suspended(): void
    {
        $this->chooseInTrial($this->app(1));
        $this->device(name: 'Kasa 1', seenMinutesAgo: 1);
        $this->device(name: 'Kasa 2', seenMinutesAgo: 30);
        app(TenantContext::class)->clear();
        $this->actingAs($this->ownerOf($this->tenant));
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->tenant);
        app(TenantContext::class)->set($this->tenant);

        Livewire::test(Checkout::class)
            ->assertSee(__('restaurant_app.checkout.suspend_title'))
            ->assertSee('Kasa 2 ('.DesktopDeviceRole::Pos->label())
            ->set('data.app_pos', 1)
            ->assertDontSee(__('restaurant_app.checkout.suspend_title'))
            ->set('data.app_enabled', false)
            ->assertSee(trans_choice('restaurant_app.checkout.suspend_all', 2, ['count' => 2]));
    }

    public function test_the_devices_page_shows_suspended_devices_and_swaps_them(): void
    {
        $this->chooseInTrial($this->app(1));
        $this->device(name: 'Kasa 1', seenMinutesAgo: 1);
        $this->device(name: 'Kasa 2', seenMinutesAgo: 30);
        $this->pay($this->app(1));
        $this->actingAs($this->ownerOf($this->tenant));
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->tenant);
        app(TenantContext::class)->set($this->tenant);

        Livewire::test(ManageDesktopDevices::class)
            ->assertSee(__('panels.app.desktop.suspended'))
            ->assertSee(__('panels.app.desktop.limits', ['limits' => DesktopDeviceRole::Pos->label().' 1/1 · '.DesktopDeviceRole::Waiter->label().' 0/3 · '.DesktopDeviceRole::Kitchen->label().' 0/1']))
            ->callAction(TestAction::make('resume')->table($this->deviceNamed('Kasa 2')), data: ['instead' => $this->deviceNamed('Kasa 1')->getKey()])
            ->assertNotified(__('panels.app.desktop.notifications.resumed'));

        $this->assertTrue($this->deviceNamed('Kasa 1')->isSuspended());
        $this->assertFalse($this->deviceNamed('Kasa 2')->isSuspended());
    }

    public function test_only_the_tenants_own_devices_are_swapped(): void
    {
        $this->chooseInTrial($this->app(1));
        $this->device(name: 'Kasa 1');
        $this->device(name: 'Kasa 2', seenMinutesAgo: 10);
        $this->pay($this->app(1));

        $other = $this->subscribedTenant('baska', ['desktop_pos' => 1]);
        $foreign = $this->inTenant($other, function () use ($other): DesktopDevice {
            $location = Location::factory()->for($other)->create();
            $code = app(DesktopPairingService::class)->createCode($location, DesktopDeviceRole::Pos, 'Yabancı', TenantMembership::factory()->for($other)->create());
            app(TenantContext::class)->clear();
            $this->redeem($code)->assertCreated();

            return DesktopDevice::withoutTenantScope()->where('name', 'Yabancı')->sole();
        });

        $this->expectException(CrossTenantWriteException::class);
        $this->inTenant($this->tenant, fn () => app(DeviceAllowanceService::class)->resume($this->deviceNamed('Kasa 2'), $foreign));
    }

    public function test_feature_gate_reports_limits_and_usage(): void
    {
        $this->chooseInTrial($this->app(2, pos: 1, kitchen: 2));
        $gate = app(FeatureGate::class);

        $this->inTenant($this->tenant, function () use ($gate): void {
            $this->assertNull($gate->deviceLimit($this->tenant, DesktopDeviceRole::Pos));
        });

        $this->pay($this->app(2, pos: 1, kitchen: 2));

        $this->inTenant($this->tenant, function () use ($gate): void {
            $gate->flush();
            $this->assertSame(3, $gate->deviceLimit($this->tenant, DesktopDeviceRole::Pos));
            $this->assertSame(6, $gate->deviceLimit($this->tenant, DesktopDeviceRole::Waiter));
            $this->assertSame(4, $gate->deviceLimit($this->tenant, DesktopDeviceRole::Kitchen));
        });
    }
}
