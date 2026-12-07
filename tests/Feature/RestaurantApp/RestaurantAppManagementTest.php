<?php

declare(strict_types=1);

namespace Tests\Feature\RestaurantApp;

use App\Enums\BillingInterval;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\SubscriptionEventType;
use App\Filament\App\Pages\Checkout;
use App\Filament\App\Pages\ViewReceipt;
use App\Filament\App\Pages\ViewSubscription;
use App\Models\Location;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RestaurantAppService;
use App\Services\Subscription\SubscriptionService;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BuildsBilling;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * The add-on in /app: chosen and paid on the checkout page, managed on the
 * subscription page (trial choice, period-end decrease, covered branches),
 * owner-only, and a scheduled change applied by the lifecycle run.
 */
class RestaurantAppManagementTest extends TestCase
{
    use BuildsBilling, BuildsMenus, RefreshDatabase;

    private const int STARTER = 29_900;

    private Tenant $tenant;

    private Plan $plan;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Mail::fake();
        $this->fakeGateway();
        $this->tenant = Tenant::factory()->create(['slug' => 'deniz-kafe']);
        $this->plan = $this->pricedPlan('multi', self::STARTER, 8 * self::STARTER, [], ['max_locations' => 3]);
        app(SubscriptionService::class)->startTrial($this->tenant, $this->plan);
        $this->location = Location::factory()->for($this->tenant)->create(['is_default' => true]);
        $this->billingProfile($this->tenant);
    }

    private function app(int $branches, int $pos = 0, int $waiter = 0, int $kitchen = 0): RestaurantAppSelection
    {
        return RestaurantAppSelection::make($branches, $pos, $waiter, $kitchen);
    }

    private function subscription(): Subscription
    {
        return $this->inTenant($this->tenant, fn (): Subscription => Subscription::query()->latest('id')->firstOrFail()->load('restaurantApp.locations'));
    }

    private function chooseInTrial(?RestaurantAppSelection $app): void
    {
        $this->inTenant($this->tenant, fn () => app(SubscriptionService::class)->setRestaurantApp(Subscription::query()->sole(), $app, $app === null ? null : RestaurantAppRates::current(), 'registration'));
    }

    /**
     * A paid monthly period starting now with $app.
     */
    private function activate(?RestaurantAppSelection $app): void
    {
        $this->inTenant($this->tenant, function () use ($app): void {
            Subscription::query()->sole()->forceFill(['trial_ends_at' => CarbonImmutable::now()])->save();
            app(CheckoutService::class)->start($this->tenant, $this->ownerOf($this->tenant), $this->plan, BillingInterval::Monthly, '85.34.78.112', 'tr', 1, PaymentMethod::Card, $app);
        });
        $payment = $this->inTenant($this->tenant, fn (): Payment => Payment::query()->latest('id')->firstOrFail());
        $this->gateway->paid($payment->provider_token, $payment->public_id, $payment->amount, (string) random_int(10_000_000, 99_999_999));
        $this->post('/billing/iyzico/callback', ['token' => $payment->provider_token])->assertStatus(303);
    }

    private function enter(): void
    {
        app(TenantContext::class)->clear();
        $this->actingAs($this->ownerOf($this->tenant));
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->tenant);
        app(TenantContext::class)->set($this->tenant);
    }

    private function action(string $name): TestAction
    {
        return TestAction::make($name)->schemaComponent('restaurantApp', schema: 'content');
    }

    public function test_the_checkout_page_preselects_the_trial_choice_and_charges_it(): void
    {
        $this->chooseInTrial($this->app(1, waiter: 1));
        $this->enter();

        Livewire::test(Checkout::class)
            ->assertSet('data.app_enabled', true)
            ->assertSet('data.app_waiter', 1)
            ->assertSee(__('restaurant_app.checkout.section'))
            ->set('data.interval', 'monthly')
            ->assertSee(__('restaurant_app.checkout.summary_app', ['count' => 1]))
            ->assertSee(__('billing.checkout.pay_amount', ['amount' => '₺1.367,00']))
            ->set('data.app_branches', 2)
            ->assertSee(__('billing.checkout.pay_amount', ['amount' => '₺2.116,00']))
            ->set('data.terms', true)
            ->call('pay')
            ->assertRedirect('https://sandbox-cpp.iyzipay.com/?token=fake');

        $payment = Payment::query()->with('restaurantApp')->sole();
        // Plan 299 + first branch 999 + second branch 749 + waiter 69.
        $this->assertSame(self::STARTER + 99_900 + 74_900 + 6_900, $payment->amount);
        $this->assertSame(['branches' => 2, 'extra_pos' => 0, 'extra_waiter' => 1, 'extra_kitchen' => 0], $payment->restaurantApp->selection()->toArray());
    }

    public function test_switching_the_add_on_off_at_checkout_pays_the_plan_only(): void
    {
        $this->chooseInTrial($this->app(1));
        $this->enter();

        Livewire::test(Checkout::class)
            ->set('data.interval', 'monthly')
            ->set('data.app_enabled', false)
            ->set('data.terms', true)
            ->call('pay');

        $payment = Payment::query()->with('restaurantApp')->sole();
        $this->assertSame(self::STARTER, $payment->amount);
        $this->assertNull($payment->restaurantApp);
    }

    public function test_invalid_quantities_on_the_checkout_page_start_no_payment(): void
    {
        $this->enter();

        Livewire::test(Checkout::class)
            ->set('data.interval', 'monthly')
            ->set('data.app_enabled', true)
            ->set('data.app_branches', 4)
            ->set('data.app_waiter', 51)
            ->set('data.terms', true)
            ->call('pay')
            ->assertHasErrors(['data.app_branches', 'data.app_waiter']);

        $this->assertSame([], $this->gateway->started);
    }

    public function test_during_a_paid_period_the_page_only_adds_and_charges_it_prorated(): void
    {
        $this->activate($this->app(1, pos: 1));
        $this->travel(10)->days();
        $this->enter();

        $page = Livewire::test(Checkout::class)
            ->assertSet('data.app_pos', 1)
            ->assertSee(__('restaurant_app.checkout.decrease_note'))
            ->set('data.app_pos', 0)
            ->set('data.terms', true)
            ->call('pay')
            ->assertHasErrors(['data.app_pos']);

        $page->set('data.app_pos', 2)
            ->assertSee(__('restaurant_app.checkout.upgrade_title'))
            ->call('pay')
            ->assertHasNoErrors()
            ->assertRedirect('https://sandbox-cpp.iyzipay.com/?token=fake');

        $upgrade = Payment::query()->with('restaurantApp')->latest('id')->first();
        $this->assertSame(PaymentKind::Upgrade, $upgrade->kind);
        $this->assertSame(2, $upgrade->restaurantApp->extra_pos);
        $this->assertLessThan(24_900, $upgrade->amount);
    }

    public function test_the_owner_changes_the_choice_during_the_trial_on_the_subscription_page(): void
    {
        $this->enter();

        Livewire::test(ViewSubscription::class)
            ->assertSee(__('restaurant_app.subscription.none'))
            ->callAction($this->action('chooseApp'), data: ['enabled' => true, 'branches' => 1, 'pos' => 0, 'waiter' => 2, 'kitchen' => 0])
            ->assertHasNoActionErrors()
            ->assertNotified(__('restaurant_app.subscription.notifications.saved'));

        $app = $this->subscription()->restaurantApp;
        $this->assertSame(2, $app->extra_waiter);
        $this->assertSame([$this->location->getKey()], $app->locations->modelKeys());

        Livewire::test(ViewSubscription::class)
            ->assertSee(__('restaurant_app.subscription.trial_unlimited'))
            ->callAction($this->action('chooseApp'), data: ['enabled' => false]);

        $this->assertNull($this->subscription()->restaurantApp);
        $this->assertSame('owner', SubscriptionEvent::query()->where('type', SubscriptionEventType::RestaurantAppChanged)->latest('id')->first()->meta['reason']);
    }

    public function test_more_branches_than_the_plan_allows_are_refused_in_the_trial(): void
    {
        $this->expectException(ValidationException::class);

        $this->inTenant($this->tenant, fn () => app(RestaurantAppService::class)->choose($this->ownerOf($this->tenant), $this->app(4)));
    }

    public function test_the_trial_choice_is_not_a_free_way_to_change_a_paid_add_on(): void
    {
        $this->activate($this->app(1));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(__('restaurant_app.errors.not_in_trial'));

        $this->inTenant($this->tenant, fn () => app(RestaurantAppService::class)->choose($this->ownerOf($this->tenant), $this->app(1, pos: 3)));
    }

    public function test_a_decrease_is_scheduled_for_the_period_end_and_can_be_withdrawn(): void
    {
        $this->activate($this->app(2, waiter: 2));
        $this->enter();
        $end = $this->subscription()->current_period_ends_at;

        Livewire::test(ViewSubscription::class)
            ->callAction($this->action('decreaseApp'), data: ['remove' => false, 'branches' => 1, 'pos' => 0, 'waiter' => 1, 'kitchen' => 0])
            ->assertNotified(__('restaurant_app.subscription.notifications.scheduled'));

        $app = $this->subscription()->restaurantApp;
        $this->assertSame(2, $app->branches, 'nothing changes before the period end');
        $this->assertSame(['branches' => 1, 'extra_pos' => 0, 'extra_waiter' => 1, 'extra_kitchen' => 0], $app->pendingSelection()->toArray());
        $this->assertTrue($app->pending_effective_at->equalTo($end));

        Livewire::test(ViewSubscription::class)
            ->assertSee(__('restaurant_app.subscription.pending_change', [
                'date' => $end->setTimezone('Europe/Istanbul')->locale('tr')->isoFormat('LL'),
                'summary' => '1 şube · +1 garson cihazı',
            ]))
            ->callAction($this->action('withdrawAppChange'))
            ->assertNotified(__('restaurant_app.subscription.notifications.withdrawn'));

        $this->assertFalse($this->subscription()->restaurantApp->hasPendingChange());
    }

    public function test_an_increase_can_not_be_scheduled(): void
    {
        $this->activate($this->app(1));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(__('restaurant_app.errors.increase_is_payment'));

        $this->inTenant($this->tenant, fn () => app(RestaurantAppService::class)->scheduleDecrease($this->ownerOf($this->tenant), $this->app(1, pos: 1)));
    }

    public function test_a_scheduled_decrease_and_removal_are_applied_by_the_lifecycle_run(): void
    {
        $this->activate($this->app(2, waiter: 2));
        $second = Location::factory()->for($this->tenant)->create();
        $this->inTenant($this->tenant, fn () => app(RestaurantAppService::class)->chooseLocations($this->ownerOf($this->tenant), [$this->location->getKey(), $second->getKey()]));
        $this->inTenant($this->tenant, fn () => app(RestaurantAppService::class)->scheduleDecrease($this->ownerOf($this->tenant), $this->app(1)));
        app(TenantContext::class)->clear();

        $this->travel(20)->days();
        $this->artisan('subscriptions:process-lifecycle')->assertSuccessful();
        $this->assertSame(2, $this->subscription()->restaurantApp->branches, 'not due yet');

        $this->travelTo($this->subscription()->current_period_ends_at->subMinute());
        $this->inTenant($this->tenant, function (): void {
            app(SubscriptionService::class)->renew(Subscription::query()->sole(), Subscription::query()->sole()->current_period_ends_at->addMonth());
        });
        $this->travel(2)->minutes();
        $this->artisan('subscriptions:process-lifecycle')->assertSuccessful();

        $subscription = $this->subscription();
        $app = $subscription->restaurantApp;
        $this->assertSame(1, $app->branches);
        $this->assertSame(0, $app->extra_waiter);
        $this->assertFalse($app->hasPendingChange());
        $this->assertCount(1, $app->locations);
        $this->assertSame('active', $subscription->status->value);
        $event = $this->inTenant($this->tenant, fn () => SubscriptionEvent::query()->where('type', SubscriptionEventType::RestaurantAppChanged)->latest('id')->first());
        $this->assertSame('scheduled', $event->meta['reason']);

        // Removal at the next end.
        $this->inTenant($this->tenant, fn () => app(RestaurantAppService::class)->scheduleDecrease($this->ownerOf($this->tenant), null));
        app(TenantContext::class)->clear();
        $this->travelTo($subscription->current_period_ends_at->addMinute());
        $this->artisan('subscriptions:process-lifecycle')->assertSuccessful();

        $this->assertNull($this->subscription()->restaurantApp);
    }

    public function test_the_owner_chooses_covered_branches_within_the_branch_count_and_tenant(): void
    {
        $this->chooseInTrial($this->app(2));
        $second = Location::factory()->for($this->tenant)->create();
        $third = Location::factory()->for($this->tenant)->create();
        $foreign = Location::factory()->for(Tenant::factory()->create())->create();
        $owner = $this->ownerOf($this->tenant);
        $choose = fn (array $ids) => $this->inTenant($this->tenant, fn () => app(RestaurantAppService::class)->chooseLocations($owner, $ids));

        $choose([$second->getKey(), $third->getKey()]);
        $this->assertEqualsCanonicalizing([$second->getKey(), $third->getKey()], $this->subscription()->restaurantApp->locations->modelKeys());

        foreach ([[$this->location->getKey(), $second->getKey(), $third->getKey()], [$foreign->getKey()], [], ['1 OR 1=1']] as $ids) {
            try {
                $choose($ids);
                $this->fail('accepted '.json_encode($ids));
            } catch (ValidationException) {
            }
        }

        $this->assertEqualsCanonicalizing([$second->getKey(), $third->getKey()], $this->subscription()->restaurantApp->locations->modelKeys());

        $this->enter();
        Livewire::test(ViewSubscription::class)
            ->callAction($this->action('appLocations'), data: ['location_ids' => [$this->location->getKey()]])
            ->assertNotified(__('restaurant_app.subscription.notifications.saved'));
        $this->assertSame([$this->location->getKey()], $this->subscription()->restaurantApp->locations->modelKeys());
    }

    public function test_only_the_owner_manages_the_add_on(): void
    {
        $this->chooseInTrial($this->app(1));
        $manager = TenantMembership::factory()->manager()->for($this->tenant)->create()->user;
        $staff = TenantMembership::factory()->for($this->tenant)->create(['role' => 'branch_staff'])->user;
        app(TenantContext::class)->clear();

        foreach ([$manager, $staff] as $user) {
            $this->actingAs($user)->get('/app/deniz-kafe/subscription')->assertForbidden();
            $this->actingAs($user)->get('/app/deniz-kafe/subscription/checkout')->assertForbidden();

            foreach ([
                fn (RestaurantAppService $service) => $service->choose($user, $this->app(1, pos: 5)),
                fn (RestaurantAppService $service) => $service->scheduleDecrease($user, null),
                fn (RestaurantAppService $service) => $service->withdrawScheduledChange($user),
                fn (RestaurantAppService $service) => $service->chooseLocations($user, [$this->location->getKey()]),
            ] as $call) {
                try {
                    $this->inTenant($this->tenant, fn () => $call(app(RestaurantAppService::class)));
                    $this->fail('a non-owner changed the add-on');
                } catch (AuthorizationException) {
                }
            }
        }

        $this->assertSame(0, $this->subscription()->restaurantApp->extra_pos);
    }

    public function test_an_owner_of_another_tenant_can_not_change_this_add_on(): void
    {
        $this->chooseInTrial($this->app(1));
        $other = Tenant::factory()->create();
        app(SubscriptionService::class)->startTrial($other, $this->plan);
        $otherOwner = $this->ownerOf($other);

        // In this tenant's context the other owner has no rights here.
        $this->expectException(AuthorizationException::class);
        $this->inTenant($this->tenant, fn () => app(RestaurantAppService::class)->choose($otherOwner, null));
    }

    public function test_the_receipt_and_history_list_the_add_on(): void
    {
        $this->activate($this->app(2, pos: 1));
        $this->enter();
        $payment = Payment::query()->sole();
        $url = ViewReceipt::getUrl(['payment' => $payment->public_id]);

        $this->get($url)
            ->assertOk()
            ->assertSee(__('restaurant_app.checkout.section'))
            ->assertSee('2 şube · +1 kasa')
            // First branch 999 + second 749 + till 249.
            ->assertSee('₺1.997,00');

        Livewire::test(ViewSubscription::class)->assertSee('+ '.__('restaurant_app.checkout.section'));
    }

    public function test_the_subscription_page_shows_the_add_on(): void
    {
        $this->activate($this->app(2, pos: 1, kitchen: 1));
        app(TenantContext::class)->clear();

        $this->actingAs($this->ownerOf($this->tenant))
            ->get('/app/deniz-kafe/subscription')
            ->assertOk()
            ->assertSee(__('restaurant_app.subscription.title'))
            ->assertSee(__('restaurant_app.subscription.actions.increase'))
            ->assertSee(__('restaurant_app.subscription.actions.decrease'))
            ->assertSee(__('restaurant_app.subscription.fields.locations_free', ['count' => 1]));
    }
}
