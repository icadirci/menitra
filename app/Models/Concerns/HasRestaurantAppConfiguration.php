<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;

/**
 * Quantities and the copied rates of a restaurant app add-on row
 * (subscription_restaurant_apps, payment_restaurant_apps).
 */
trait HasRestaurantAppConfiguration
{
    /**
     * @return array<string, string>
     */
    protected function configurationCasts(): array
    {
        return [
            'branches' => 'integer',
            'extra_pos' => 'integer',
            'extra_waiter' => 'integer',
            'extra_kitchen' => 'integer',
            'first_branch_amount' => 'integer',
            'additional_branch_amount' => 'integer',
            'extra_pos_amount' => 'integer',
            'extra_waiter_amount' => 'integer',
            'extra_kitchen_amount' => 'integer',
            'included_pos_devices' => 'integer',
            'included_waiter_devices' => 'integer',
            'included_kitchen_displays' => 'integer',
            'yearly_months' => 'integer',
        ];
    }

    public function selection(): RestaurantAppSelection
    {
        return RestaurantAppSelection::make($this->branches, $this->extra_pos, $this->extra_waiter, $this->extra_kitchen);
    }

    public function rates(): RestaurantAppRates
    {
        return new RestaurantAppRates(
            firstBranchAmount: $this->first_branch_amount,
            additionalBranchAmount: $this->additional_branch_amount,
            extraPosAmount: $this->extra_pos_amount,
            extraWaiterAmount: $this->extra_waiter_amount,
            extraKitchenAmount: $this->extra_kitchen_amount,
            includedPos: $this->included_pos_devices,
            includedWaiter: $this->included_waiter_devices,
            includedKitchen: $this->included_kitchen_displays,
            yearlyMonths: $this->yearly_months,
            currency: $this->currency,
        );
    }

    /**
     * Sets quantities and rates (service code only; nothing is mass-assignable).
     */
    public function fillConfiguration(RestaurantAppSelection $selection, RestaurantAppRates $rates): static
    {
        return $this->forceFill([...$selection->toArray(), ...$rates->toAttributes()]);
    }
}
