<?php

declare(strict_types=1);

namespace Tests\Feature\RestaurantApp;

use App\Enums\BillingInterval;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentRestaurantApp;
use App\Models\Subscription;
use App\Models\SubscriptionRestaurantApp;
use App\Models\Tenant;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Tables of the restaurant app add-on: tenant-owned with composite foreign
 * keys, quantities and rates checked by the database, rates copied at
 * purchase time.
 */
class RestaurantAppSchemaTest extends TestCase
{
    use BuildsMenus, RefreshDatabase;

    private function subscriptionOf(Tenant $tenant): Subscription
    {
        return $this->inTenant($tenant, fn (): Subscription => Subscription::query()->firstOrFail());
    }

    private function addOn(Tenant $tenant, ?RestaurantAppSelection $selection = null): SubscriptionRestaurantApp
    {
        return $this->inTenant($tenant, function () use ($tenant, $selection): SubscriptionRestaurantApp {
            $app = new SubscriptionRestaurantApp;
            $app->fillConfiguration($selection ?? RestaurantAppSelection::make(2, 1, 0, 0), RestaurantAppRates::current())
                ->forceFill(['subscription_id' => $this->subscriptionOf($tenant)->getKey()])
                ->save();

            return $app;
        });
    }

    public function test_add_on_keeps_the_rates_it_was_bought_at(): void
    {
        $tenant = $this->subscribedTenant('deniz');
        $app = $this->addOn($tenant);

        DB::table('restaurant_app_settings')->insert(['id' => 1, 'monthly_amount' => 150_000, 'additional_branch_amount' => 100_000, 'created_at' => now(), 'updated_at' => now()]);

        $fresh = $this->inTenant($tenant, fn () => SubscriptionRestaurantApp::query()->findOrFail($app->getKey()));

        $this->assertSame(99_900, $fresh->rates()->firstBranchAmount);
        $this->assertSame(99_900 + 74_900 + 24_900, $fresh->rates()->monthly($fresh->selection()));
        $this->assertSame(150_000, RestaurantAppRates::current()->firstBranchAmount);
        $this->assertTrue($this->inTenant($tenant, fn () => $this->subscriptionOf($tenant)->restaurantApp?->is($fresh)));
    }

    public function test_one_add_on_per_subscription(): void
    {
        $tenant = $this->subscribedTenant('deniz');
        $this->addOn($tenant);

        $this->expectException(QueryException::class);
        $this->addOn($tenant);
    }

    public function test_quantities_are_checked_by_the_database(): void
    {
        $tenant = $this->subscribedTenant('deniz');
        $app = $this->addOn($tenant);

        foreach ([['branches' => 0], ['branches' => 51], ['extra_waiter' => 51], ['yearly_months' => 13], ['first_branch_amount' => -1]] as $values) {
            try {
                DB::transaction(fn () => DB::table('subscription_restaurant_apps')->where('id', $app->getKey())->update($values));
                $this->fail('Accepted '.json_encode($values));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_pending_change_is_all_or_nothing(): void
    {
        $tenant = $this->subscribedTenant('deniz');
        $app = $this->addOn($tenant);

        DB::table('subscription_restaurant_apps')->where('id', $app->getKey())->update(['pending_branches' => 0, 'pending_extra_pos' => 0, 'pending_extra_waiter' => 0, 'pending_extra_kitchen' => 0, 'pending_effective_at' => now()]);
        $fresh = $this->inTenant($tenant, fn () => SubscriptionRestaurantApp::query()->findOrFail($app->getKey()));
        $this->assertTrue($fresh->isPendingRemoval());
        $this->assertNull($fresh->pendingSelection());

        $this->expectException(QueryException::class);
        DB::table('subscription_restaurant_apps')->where('id', $app->getKey())->update(['pending_branches' => 1, 'pending_extra_pos' => null]);
    }

    public function test_an_add_on_can_not_point_at_another_tenants_subscription(): void
    {
        $tenant = $this->subscribedTenant('deniz');
        $other = $this->subscribedTenant('liman');
        $foreign = $this->subscriptionOf($other);

        $this->expectException(QueryException::class);

        $this->inTenant($tenant, function () use ($foreign): void {
            $app = new SubscriptionRestaurantApp;
            $app->fillConfiguration(RestaurantAppSelection::make(1), RestaurantAppRates::current())
                ->forceFill(['subscription_id' => $foreign->getKey()])
                ->save();
        });
    }

    public function test_covered_branches_stay_inside_the_tenant(): void
    {
        $tenant = $this->subscribedTenant('deniz');
        $own = $this->location($tenant, 'merkez', true);
        $foreign = $this->location($this->subscribedTenant('liman'), 'liman');
        $app = $this->addOn($tenant);

        $this->inTenant($tenant, fn () => $app->locations()->attach($own->getKey()));
        $this->assertSame([$own->getKey()], $this->inTenant($tenant, fn () => $app->locations()->pluck('locations.id')->all()));

        $this->expectException(QueryException::class);
        $this->inTenant($tenant, fn () => $app->locations()->attach($foreign->getKey()));
    }

    public function test_payment_add_on_belongs_to_a_payment_of_the_same_tenant(): void
    {
        $tenant = $this->subscribedTenant('deniz');
        $other = $this->subscribedTenant('liman');

        $payment = $this->inTenant($other, function (): Payment {
            $plan = Subscription::query()->firstOrFail()->plan;
            $price = $plan->prices()->create(['interval' => BillingInterval::Monthly, 'amount' => 30_000]);
            $payment = new Payment;
            $payment->forceFill([
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'interval' => BillingInterval::Monthly,
                'status' => PaymentStatus::Pending,
                'currency' => 'TRY',
                'provider' => 'iyzico',
                'billing_details' => [],
                'base_amount' => 99_900,
                'amount' => 99_900,
            ])->save();

            return $payment;
        });

        $this->expectException(QueryException::class);

        $this->inTenant($tenant, function () use ($payment): void {
            $row = new PaymentRestaurantApp;
            $row->fillConfiguration(RestaurantAppSelection::make(1), RestaurantAppRates::current())
                ->forceFill(['payment_id' => $payment->getKey(), 'amount' => 99_900])
                ->save();
        });
    }
}
