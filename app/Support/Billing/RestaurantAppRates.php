<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Enums\BillingInterval;
use App\Enums\DesktopDeviceRole;
use App\Models\RestaurantAppSetting;
use App\Support\Money;

/**
 * Restaurant app add-on prices (kuruş, monthly, KDV-inclusive) and what a
 * branch includes: the current ones from restaurant_app_settings, or the
 * copy stored with a subscription or payment when it was bought.
 *
 * monthly = first branch + (branches − 1) × additional branch + extra devices
 * yearly  = yearly_months × monthly
 */
final readonly class RestaurantAppRates
{
    public function __construct(
        public int $firstBranchAmount,
        public int $additionalBranchAmount,
        public int $extraPosAmount,
        public int $extraWaiterAmount,
        public int $extraKitchenAmount,
        public int $includedPos,
        public int $includedWaiter,
        public int $includedKitchen,
        public int $yearlyMonths,
        public string $currency = 'TRY',
    ) {}

    public static function fromSettings(RestaurantAppSetting $settings): self
    {
        return new self(
            firstBranchAmount: $settings->monthly_amount,
            additionalBranchAmount: $settings->additional_branch_amount,
            extraPosAmount: $settings->extra_pos_amount,
            extraWaiterAmount: $settings->extra_waiter_amount,
            extraKitchenAmount: $settings->extra_kitchen_amount,
            includedPos: $settings->included_pos_devices,
            includedWaiter: $settings->included_waiter_devices,
            includedKitchen: $settings->included_kitchen_displays,
            yearlyMonths: $settings->yearly_months,
            currency: $settings->currency,
        );
    }

    public static function current(): self
    {
        return self::fromSettings(RestaurantAppSetting::current());
    }

    /**
     * Branches part of one month: the first branch at full price, the others discounted.
     */
    public function branchesMonthly(int $branches): int
    {
        return $branches < 1 ? 0 : $this->firstBranchAmount + ($branches - 1) * $this->additionalBranchAmount;
    }

    public function extraDevicesMonthly(RestaurantAppSelection $selection): int
    {
        return $selection->extraPos * $this->extraPosAmount
            + $selection->extraWaiter * $this->extraWaiterAmount
            + $selection->extraKitchen * $this->extraKitchenAmount;
    }

    public function monthly(RestaurantAppSelection $selection): int
    {
        return $this->branchesMonthly($selection->branches) + $this->extraDevicesMonthly($selection);
    }

    /**
     * One period of $interval: a month, or yearly_months months for a year.
     */
    public function multiplier(BillingInterval $interval): int
    {
        return $interval === BillingInterval::Yearly ? $this->yearlyMonths : 1;
    }

    /**
     * What $periods periods of $interval cost.
     */
    public function amount(RestaurantAppSelection $selection, BillingInterval $interval, int $periods = 1): int
    {
        return $this->monthly($selection) * $this->multiplier($interval) * max(1, $periods);
    }

    public function included(DesktopDeviceRole $role): int
    {
        return match ($role) {
            DesktopDeviceRole::Pos => $this->includedPos,
            DesktopDeviceRole::Waiter => $this->includedWaiter,
            DesktopDeviceRole::Kitchen => $this->includedKitchen,
        };
    }

    public function extraAmount(DesktopDeviceRole $role): int
    {
        return match ($role) {
            DesktopDeviceRole::Pos => $this->extraPosAmount,
            DesktopDeviceRole::Waiter => $this->extraWaiterAmount,
            DesktopDeviceRole::Kitchen => $this->extraKitchenAmount,
        };
    }

    /**
     * Devices of $role the selection allows: included per branch × branches + extras.
     */
    public function deviceLimit(RestaurantAppSelection $selection, DesktopDeviceRole $role): int
    {
        return $this->included($role) * $selection->branches + $selection->extra($role);
    }

    public function money(int $minor): Money
    {
        return Money::fromMinor($minor, $this->currency);
    }

    /**
     * Columns of subscription_restaurant_apps / payment_restaurant_apps.
     *
     * @return array<string, int|string>
     */
    public function toAttributes(): array
    {
        return [
            'first_branch_amount' => $this->firstBranchAmount,
            'additional_branch_amount' => $this->additionalBranchAmount,
            'extra_pos_amount' => $this->extraPosAmount,
            'extra_waiter_amount' => $this->extraWaiterAmount,
            'extra_kitchen_amount' => $this->extraKitchenAmount,
            'included_pos_devices' => $this->includedPos,
            'included_waiter_devices' => $this->includedWaiter,
            'included_kitchen_displays' => $this->includedKitchen,
            'yearly_months' => $this->yearlyMonths,
            'currency' => $this->currency,
        ];
    }
}
