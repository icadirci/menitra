<?php

declare(strict_types=1);

namespace Tests\Feature\RestaurantApp;

use App\Enums\BillingInterval;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionEventType;
use App\Enums\SubscriptionStatus;
use App\Exceptions\CheckoutNotAllowedException;
use App\Models\Location;
use App\Models\Payment;
use App\Models\PaymentRestaurantApp;
use App\Models\PaymentSetting;
use App\Models\Plan;
use App\Models\RestaurantAppSetting;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\SubscriptionRestaurantApp;
use App\Models\Tenant;
use App\Services\Billing\BillingCalculator;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentProcessor;
use App\Services\Subscription\SubscriptionService;
use App\Support\Billing\CheckoutLine;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BuildsBilling;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * The restaurant app add-on in BillingCalculator, CheckoutService and
 * PaymentProcessor: amounts only from the server, what was paid is applied
 * at the rates paid, card and bank transfer alike, increases are prorated
 * upgrades and decreases wait for the period end.
 */
class RestaurantAppBillingTest extends TestCase
{
    use BuildsBilling, BuildsMenus, RefreshDatabase;

    private const int STARTER = 29_900;

    private Tenant $tenant;

    private Plan $starter;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Mail::fake();
        $this->fakeGateway();
        $this->tenant = Tenant::factory()->create(['slug' => 'deniz-kafe']);
        $this->starter = $this->pricedPlan('starter', self::STARTER, 8 * self::STARTER, [], ['max_locations' => 1]);
        app(SubscriptionService::class)->startTrial($this->tenant, $this->starter);
        $this->location = Location::factory()->for($this->tenant)->create(['is_default' => true]);
        $this->billingProfile($this->tenant);
    }

    private function app(int $branches, int $pos = 0, int $waiter = 0, int $kitchen = 0): RestaurantAppSelection
    {
        return RestaurantAppSelection::make($branches, $pos, $waiter, $kitchen);
    }

    private function subscription(?Tenant $tenant = null): Subscription
    {
        return $this->inTenant($tenant ?? $this->tenant, fn (): Subscription => Subscription::query()->latest('id')->firstOrFail()->load('restaurantApp'));
    }

    private function start(?RestaurantAppSelection $app, ?Plan $plan = null, BillingInterval $interval = BillingInterval::Monthly, PaymentMethod $method = PaymentMethod::Card, ?Tenant $tenant = null): Payment
    {
        $tenant ??= $this->tenant;

        return $this->inTenant($tenant, function () use ($tenant, $app, $plan, $interval, $method): Payment {
            app(CheckoutService::class)->start($tenant, $this->ownerOf($tenant), $plan ?? $this->starter, $interval, '85.34.78.112', 'tr', 1, $method, $app);

            return Payment::query()->with('restaurantApp')->latest('id')->firstOrFail();
        });
    }

    private function pay(Payment $payment, ?int $amount = null): Payment
    {
        // A distinct provider payment id per payment (unique in payments).
        $this->gateway->paid($payment->provider_token, $payment->public_id, $amount ?? $payment->amount, (string) random_int(10_000_000, 99_999_999));
        $this->post('/billing/iyzico/callback', ['token' => $payment->provider_token])->assertStatus(303);

        return $this->inTenant($this->tenant, fn (): Payment => Payment::query()->findOrFail($payment->getKey()));
    }

    /**
     * The trial ends now, so a payment starts a monthly period now.
     */
    private function activateNow(?RestaurantAppSelection $app): Payment
    {
        $this->inTenant($this->tenant, fn () => Subscription::query()->sole()->forceFill(['trial_ends_at' => CarbonImmutable::now()])->save());

        return $this->pay($this->start($app));
    }

    /**
     * @return array{int, int} [remaining seconds, seconds of one period]
     */
    private function proration(): array
    {
        $subscription = $this->subscription();

        return [
            (int) CarbonImmutable::now()->diffInSeconds($subscription->current_period_ends_at),
            (int) $subscription->current_period_starts_at->diffInSeconds($subscription->current_period_ends_at),
        ];
    }

    public function test_the_quote_adds_the_add_on_to_the_plan_and_its_extra_branches(): void
    {
        $multi = $this->pricedPlan('multi-branch', 69_900, 559_200, ['included_locations' => 2]);
        Location::factory()->for($this->tenant)->count(2)->create();
        $selection = $this->app(3, 1, 2, 0);
        $appMonthly = 99_900 + 2 * 74_900 + 24_900 + 2 * 6_900;

        $monthly = $this->inTenant($this->tenant, fn () => app(BillingCalculator::class)->quote($multi, BillingInterval::Monthly, 1, $selection));
        $this->assertSame(69_900 + 20_000 + $appMonthly, $monthly->total->minor);
        $this->assertSame(99_900 + 2 * 74_900, $monthly->appBranches->minor);
        $this->assertSame(24_900 + 2 * 6_900, $monthly->appDevices->minor);
        $this->assertSame($appMonthly, $monthly->appTotal()->minor);

        $yearly = $this->inTenant($this->tenant, fn () => app(BillingCalculator::class)->quote($multi, BillingInterval::Yearly, 2, $selection));
        $this->assertSame(2 * (559_200 + 160_000 + 8 * $appMonthly), $yearly->total->minor);

        $without = $this->inTenant($this->tenant, fn () => app(BillingCalculator::class)->quote($multi, BillingInterval::Monthly));
        $this->assertFalse($without->hasApp());
        $this->assertSame(69_900 + 20_000, $without->total->minor);
    }

    public function test_a_checkout_charges_the_add_on_and_stores_what_was_bought(): void
    {
        $payment = $this->start($this->app(1, 0, 1, 0));
        $expected = self::STARTER + 99_900 + 6_900;

        $this->assertSame($expected, $payment->amount);
        $this->assertSame(['branches' => 1, 'extra_pos' => 0, 'extra_waiter' => 1, 'extra_kitchen' => 0], $payment->restaurantApp->selection()->toArray());
        $this->assertSame(99_900 + 6_900, $payment->restaurantApp->amount);
        $this->assertSame(99_900, $payment->restaurantApp->first_branch_amount);

        $request = $this->gateway->started[0];
        $this->assertSame($expected, $request->amount->minor);
        $this->assertSame($expected, array_sum(array_map(fn (CheckoutLine $line): int => $line->amount->minor, $request->lines)));
        $this->assertSame(['plan-starter', 'restaurant-app', 'restaurant-app-devices'], array_map(fn (CheckoutLine $line): string => $line->id, $request->lines));
    }

    public function test_more_branches_than_the_plan_allows_are_refused(): void
    {
        $this->expectException(CheckoutNotAllowedException::class);
        $this->expectExceptionMessage(__('billing.errors.restaurant_app_branches', ['max' => 1]));

        $this->start($this->app(2));
    }

    public function test_the_add_on_is_applied_at_the_rates_paid_even_after_a_price_change(): void
    {
        $payment = $this->start($this->app(1, 0, 1, 0));
        RestaurantAppSetting::current()->fill(['monthly_amount' => 150_000, 'extra_waiter_amount' => 9_900])->save();

        $payment = $this->pay($payment);

        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $subscription = $this->subscription();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame(['branches' => 1, 'extra_pos' => 0, 'extra_waiter' => 1, 'extra_kitchen' => 0], $subscription->restaurantApp->selection()->toArray());
        $this->assertSame(99_900, $subscription->restaurantApp->first_branch_amount);
        $this->assertSame(6_900, $subscription->restaurantApp->extra_waiter_amount);
        $this->assertSame([$this->location->getKey()], $this->inTenant($this->tenant, fn () => $subscription->restaurantApp->locations()->pluck('locations.id')->all()));

        $event = $this->inTenant($this->tenant, fn () => SubscriptionEvent::query()->where('type', SubscriptionEventType::RestaurantAppChanged)->sole());
        $this->assertSame('activation', $event->meta['reason']);
    }

    public function test_an_amount_paid_without_the_add_on_is_never_applied(): void
    {
        $payment = $this->pay($this->start($this->app(1)), self::STARTER);

        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertSame('verification_failed', $payment->failure_code);
        $this->assertSame(SubscriptionStatus::Trialing, $this->subscription()->status);
        $this->assertNull($this->subscription()->restaurantApp);
    }

    public function test_a_checkout_without_the_add_on_removes_a_trial_choice(): void
    {
        $this->inTenant($this->tenant, fn () => app(SubscriptionService::class)->setRestaurantApp(Subscription::query()->sole(), $this->app(1), RestaurantAppRates::current(), 'registration'));

        $payment = $this->pay($this->start(null));

        $this->assertSame(self::STARTER, $payment->amount);
        $this->assertNull($this->subscription()->restaurantApp);
    }

    public function test_card_and_bank_transfer_charge_and_apply_the_same(): void
    {
        $settings = PaymentSetting::persisted();
        $settings->fill(['card_enabled' => true, 'bank_transfer_enabled' => true, 'bank_account_holder' => 'Menitra Yazılım A.Ş.', 'bank_iban' => 'TR330006100519786457841326'])->save();
        $other = Tenant::factory()->create(['slug' => 'liman-kafe']);
        app(SubscriptionService::class)->startTrial($other, $this->starter);
        Location::factory()->for($other)->create(['is_default' => true]);
        $this->billingProfile($other);
        $selection = $this->app(1, 1, 0, 2);

        $card = $this->start($selection, interval: BillingInterval::Yearly);
        $transfer = $this->start($selection, interval: BillingInterval::Yearly, method: PaymentMethod::BankTransfer, tenant: $other);

        $this->assertSame(8 * (self::STARTER + 99_900 + 24_900 + 2 * 14_900), $card->amount);
        $this->assertSame($card->amount, $transfer->amount);
        $this->assertSame($card->restaurantApp->amount, $transfer->restaurantApp->amount);

        $this->pay($card);
        $this->inTenant($other, fn () => app(PaymentProcessor::class)->approveBankTransfer($transfer));

        $this->assertTrue($this->subscription()->restaurantApp->selection()->equals($selection));
        $this->assertTrue($this->subscription($other)->restaurantApp->selection()->equals($selection));
        $this->assertSame(SubscriptionStatus::Active, $this->subscription($other)->status);
    }

    public function test_more_devices_during_a_paid_period_is_a_prorated_upgrade_applied_at_once(): void
    {
        $first = $this->activateNow($this->app(1));
        $periodEnd = $this->subscription()->current_period_ends_at;
        $this->travel(10)->days();
        [$remaining, $unit] = $this->proration();

        $payment = $this->start($this->app(1, 0, 2, 0));

        $charge = intdiv((self::STARTER + 99_900 + 2 * 6_900) * $remaining, $unit);
        $credit = intdiv($first->amount * $remaining, $unit);
        $this->assertSame(PaymentKind::Upgrade, $payment->kind);
        $this->assertSame($charge - $credit, $payment->amount);
        $this->assertSame($credit, $payment->credit_amount);
        $this->assertCount(1, $this->gateway->started[1]->lines);

        $this->pay($payment);

        $subscription = $this->subscription();
        $this->assertSame(2, $subscription->restaurantApp->extra_waiter);
        $this->assertTrue($subscription->current_period_ends_at->equalTo($periodEnd), 'the period is unchanged');
        $this->assertSame($this->starter->id, $subscription->plan_id);
    }

    public function test_a_second_upgrade_credits_the_current_add_on_not_the_first_payment(): void
    {
        $this->activateNow($this->app(1));
        $this->travel(10)->days();
        $this->pay($this->start($this->app(1, 0, 2, 0)));
        $this->travel(5)->days();
        [$remaining, $unit] = $this->proration();

        $payment = $this->start($this->app(1, 1, 2, 0));

        // The first payment bought less than the period has now: its amount is no longer the credit.
        $current = self::STARTER + 99_900 + 2 * 6_900;
        $this->assertSame(intdiv(($current + 24_900) * $remaining, $unit) - intdiv($current * $remaining, $unit), $payment->amount);
    }

    public function test_an_add_on_upgrade_works_when_the_period_can_not_be_extended(): void
    {
        $this->activateNow($this->app(1));
        $this->inTenant($this->tenant, fn () => Subscription::query()->sole()->forceFill(['current_period_ends_at' => CarbonImmutable::now()->addYears(5)])->save());

        $payment = $this->start($this->app(1, 0, 0, 1));

        $this->assertSame(PaymentKind::Upgrade, $payment->kind);
        $this->assertGreaterThan(0, $payment->amount);
    }

    public function test_a_decrease_is_refused_at_checkout_during_a_paid_period(): void
    {
        $this->activateNow($this->app(1, 0, 1, 0));

        $this->expectException(CheckoutNotAllowedException::class);
        $this->expectExceptionMessage(__('billing.errors.restaurant_app_decrease'));

        $this->start($this->app(1));
    }

    public function test_a_mixed_change_is_refused_during_a_paid_period(): void
    {
        $this->activateNow($this->app(1, 0, 1, 0));

        $this->expectException(CheckoutNotAllowedException::class);

        $this->start($this->app(1, 1, 0, 0));
    }

    public function test_an_extension_is_priced_with_a_scheduled_decrease_which_waits_for_the_period_end(): void
    {
        $this->activateNow($this->app(1, 0, 1, 0));
        $periodEnd = $this->subscription()->current_period_ends_at;
        $this->inTenant($this->tenant, fn () => app(SubscriptionService::class)->scheduleRestaurantAppChange(Subscription::query()->sole(), null));

        $payment = $this->start(null);

        $this->assertSame(self::STARTER, $payment->amount);
        $this->assertNull($payment->restaurantApp);

        $this->pay($payment);

        $subscription = $this->subscription();
        $this->assertTrue($subscription->current_period_starts_at->equalTo($periodEnd), 'the extension starts at the current end');
        $this->assertSame(1, $subscription->restaurantApp->extra_waiter, 'the add-on runs until the period end');
        $this->assertTrue($subscription->restaurantApp->isPendingRemoval());
        $this->assertTrue($subscription->restaurantApp->pending_effective_at->equalTo($periodEnd));
    }

    public function test_an_extension_keeps_the_add_on_by_default(): void
    {
        $this->activateNow($this->app(1, 0, 1, 0));

        $payment = $this->start(null);

        $this->assertSame(self::STARTER + 99_900 + 6_900, $payment->amount);
        $this->assertSame(PaymentKind::Renewal, $this->pay($payment)->kind);
        $this->assertFalse($this->subscription()->restaurantApp->hasPendingChange());
    }

    public function test_a_plan_upgrade_keeps_the_add_on_and_prorates_both(): void
    {
        $pro = $this->pricedPlan('pro', 49_900, 8 * 49_900, [], ['max_locations' => 1]);
        $first = $this->activateNow($this->app(1));
        $this->travel(10)->days();
        [$remaining, $unit] = $this->proration();

        $payment = $this->start(null, $pro);

        $this->assertSame(intdiv((49_900 + 99_900) * $remaining, $unit) - intdiv($first->amount * $remaining, $unit), $payment->amount);
        $this->assertSame(1, $payment->restaurantApp->branches);

        $this->pay($payment);

        $subscription = $this->subscription();
        $this->assertSame($pro->id, $subscription->plan_id);
        $this->assertSame(1, $subscription->restaurantApp->branches);
    }

    public function test_nothing_but_quantities_reaches_the_payment(): void
    {
        $payment = $this->start($this->app(1));

        // The stored rates are the server's, whatever the form might have shown.
        $row = $this->inTenant($this->tenant, fn () => PaymentRestaurantApp::query()->where('payment_id', $payment->getKey())->sole());
        $this->assertSame(RestaurantAppSetting::current()->monthly_amount, $row->first_branch_amount);
        $this->assertSame(self::STARTER + $row->amount, $payment->amount);
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => SubscriptionRestaurantApp::query()->count()), 'nothing changes before the payment succeeds');
    }
}
