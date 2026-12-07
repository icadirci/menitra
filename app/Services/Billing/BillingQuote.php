<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Plan;
use App\Models\PlanPrice;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use App\Support\Money;

/**
 * What $periods periods cost for a tenant: the plan price plus each branch
 * beyond plans.included_locations at plan_prices.extra_location_amount, plus
 * the restaurant app add-on when one is chosen (branches at the first /
 * additional branch rate, and extra devices), all multiplied by the number
 * of periods (multi-year payments).
 */
final readonly class BillingQuote
{
    public function __construct(
        public Plan $plan,
        public PlanPrice $price,
        public int $locations,
        public int $extraLocations,
        public Money $base,
        public Money $extra,
        public Money $total,
        public int $periods = 1,
        public ?RestaurantAppSelection $app = null,
        public ?RestaurantAppRates $appRates = null,
        public ?Money $appBranches = null,
        public ?Money $appDevices = null,
    ) {}

    public function hasApp(): bool
    {
        return $this->app !== null;
    }

    /**
     * The add-on's part of the total (zero without one).
     */
    public function appTotal(): Money
    {
        return Money::fromMinor(($this->appBranches?->minor ?? 0) + ($this->appDevices?->minor ?? 0), $this->total->currency);
    }
}
