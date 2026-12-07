<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingInterval;
use App\Enums\PaymentKind;
use App\Enums\PaymentStatus;
use App\Enums\PlanFeature;
use App\Exceptions\CheckoutNotAllowedException;
use App\Models\Location;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\SubscriptionRestaurantApp;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * The only place a period's amount is computed. Branches are counted like
 * FeatureGate counts max_locations (every non-deleted branch of the tenant
 * in TenantContext). The restaurant app add-on is priced at the current
 * rates (restaurant_app_settings) for new payments; what a subscription
 * already bought keeps its copied rates (SubscriptionRestaurantApp).
 */
class BillingCalculator
{
    /** iyzico doesn't take tiny amounts; an upgrade costs at least this (kuruş). */
    public const int MINIMUM_UPGRADE_AMOUNT = 100;

    /** @var array<string, BillingQuote> */
    private array $quotes = [];

    /**
     * @param  int  $periods  how many periods of $interval one payment covers (≥ 1)
     *
     * @throws CheckoutNotAllowedException when the plan has no active price for the interval
     */
    public function quote(Plan $plan, BillingInterval $interval, int $periods = 1, ?RestaurantAppSelection $app = null): BillingQuote
    {
        $periods = max(1, $periods);
        $key = $plan->getKey().'|'.$interval->value.'|'.$periods.'|'.($app !== null ? implode(',', $app->toArray()) : '-');

        return $this->quotes[$key] ??= $this->computeQuote($plan, $interval, $periods, $app);
    }

    /**
     * The most branches the add-on may cover on $plan: its max_locations
     * limit (null = unlimited).
     */
    public function maxAppBranches(Plan $plan): ?int
    {
        $plan->loadMissing('limits');
        $limit = $plan->limits->first(fn ($limit): bool => $limit->feature === PlanFeature::MaxLocations);

        return $limit === null ? 0 : $limit->limit_value;
    }

    /**
     * The billing interval of a running paid period: its price's interval,
     * else guessed from the period length.
     */
    public function intervalOf(Subscription $subscription): BillingInterval
    {
        $price = $subscription->plan_price_id !== null ? PlanPrice::query()->find($subscription->plan_price_id) : null;

        if ($price !== null) {
            return $price->interval;
        }

        $start = $subscription->current_period_starts_at;
        $end = $subscription->current_period_ends_at;

        return $start !== null && $end !== null && $start->diffInDays($end) > 62 ? BillingInterval::Yearly : BillingInterval::Monthly;
    }

    /**
     * Upgrading the active subscription to $plan (and the restaurant app
     * add-on to $app, null = none) for all of its remaining prepaid time. The rate is one period ("unit") of the running interval:
     * the current segment's length divided by the periods its payment covered
     * (a renewal during an active period stacks a segment that starts at the
     * previous end, so the remaining time may exceed one segment).
     *
     * @throws CheckoutNotAllowedException when $plan has no price in the period's interval
     */
    public function upgradeQuote(Subscription $subscription, Plan $plan, ?RestaurantAppSelection $app = null, ?CarbonImmutable $now = null): UpgradeQuote
    {
        $now ??= CarbonImmutable::now();
        $interval = $this->intervalOf($subscription);
        $full = $this->quote($plan, $interval, 1, $app);
        $endsAt = $subscription->current_period_ends_at ?? throw CheckoutNotAllowedException::because('not_allowed');
        [$paidPerUnit, $units] = $this->paidForPeriod($subscription, $interval);
        $startsAt = $subscription->current_period_starts_at ?? $endsAt->subMonthsNoOverflow($interval->months() * $units);

        $unit = max(1, intdiv((int) $startsAt->diffInSeconds($endsAt, true), $units));
        $remaining = (int) max(0, $now->diffInSeconds($endsAt, false));

        $charge = intdiv($full->total->minor * $remaining, $unit);
        $credit = intdiv($paidPerUnit * $remaining, $unit);
        $currency = $full->total->currency;

        return new UpgradeQuote(
            full: $full,
            interval: $interval,
            periodEndsAt: $endsAt,
            remainingDays: (int) ceil($remaining / 86400),
            charge: Money::fromMinor($charge, $currency),
            credit: Money::fromMinor($credit, $currency),
            total: Money::fromMinor(max(self::MINIMUM_UPGRADE_AMOUNT, $charge - $credit), $currency),
        );
    }

    /**
     * The value of one period of the running segment in its current
     * configuration and how many periods the segment covers: what was
     * actually paid for it per period (extra branches and add-on included)
     * while the plan and the add-on are still what that payment bought; else
     * the plan's list price plus the add-on at the rates it was bought at
     * (after an earlier upgrade, or a period not paid in the app).
     *
     * @return array{int, int} [value per period in kuruş, periods in the segment]
     */
    private function paidForPeriod(Subscription $subscription, BillingInterval $interval): array
    {
        $payment = Payment::query()
            ->with('restaurantApp')
            ->where('subscription_id', $subscription->getKey())
            ->where('status', PaymentStatus::Succeeded)
            ->where(fn ($query) => $query->whereNull('kind')->orWhere('kind', '!=', PaymentKind::Upgrade))
            ->where('period_ends_at', $subscription->current_period_ends_at)
            ->latest('id')
            ->first();

        $units = max(1, (int) ($payment?->period_count ?? 1));
        $current = SubscriptionRestaurantApp::query()->where('subscription_id', $subscription->getKey())->first();

        if ($payment !== null
            && (int) $payment->plan_id === (int) $subscription->plan_id
            && self::sameSelection($payment->restaurantApp?->selection(), $current?->selection())) {
            return [intdiv($payment->amount, $units), $units];
        }

        $plan = Plan::query()->with('prices')->find($subscription->plan_id);
        $planValue = $plan?->priceFor($interval) !== null ? $this->quote($plan, $interval)->total->minor : 0;
        $appValue = $current !== null ? $current->rates()->amount($current->selection(), $interval) : 0;

        return [$planValue + $appValue, $units];
    }

    private static function sameSelection(?RestaurantAppSelection $a, ?RestaurantAppSelection $b): bool
    {
        return $a === null || $b === null ? $a === $b : $a->equals($b);
    }

    private function computeQuote(Plan $plan, BillingInterval $interval, int $periods, ?RestaurantAppSelection $app): BillingQuote
    {
        $plan->loadMissing('prices');
        $price = $plan->priceFor($interval) ?? throw CheckoutNotAllowedException::because('no_price');

        $locations = Location::query()->count();
        $extraLocations = $plan->included_locations !== null && $price->extra_location_amount !== null
            ? max(0, $locations - $plan->included_locations)
            : 0;

        $base = $price->amount * $periods;
        $extra = $extraLocations * (int) $price->extra_location_amount * $periods;

        $rates = $app !== null ? RestaurantAppRates::current() : null;
        $factor = $rates !== null ? $rates->multiplier($interval) * $periods : 0;
        $appBranches = $rates !== null ? $rates->branchesMonthly($app->branches) * $factor : 0;
        $appDevices = $rates !== null ? $rates->extraDevicesMonthly($app) * $factor : 0;

        return new BillingQuote(
            plan: $plan,
            price: $price,
            locations: $locations,
            extraLocations: $extraLocations,
            base: Money::fromMinor($base, $price->currency),
            extra: Money::fromMinor($extra, $price->currency),
            total: Money::fromMinor($base + $extra + $appBranches + $appDevices, $price->currency),
            periods: $periods,
            app: $app,
            appRates: $rates,
            appBranches: $rates !== null ? Money::fromMinor($appBranches, $price->currency) : null,
            appDevices: $rates !== null ? Money::fromMinor($appDevices, $price->currency) : null,
        );
    }
}
