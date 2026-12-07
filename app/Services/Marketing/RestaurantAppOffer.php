<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Support\Money;

/**
 * Display data of the "Restoran & Kafe Uygulaması" add-on for the marketing
 * pages (from RestaurantAppSetting). Monthly amounts are KDV-inclusive:
 * $monthly is the first branch, $additionalBranch each further one; a yearly
 * amount is yearlyMonths × the monthly amount.
 */
final readonly class RestaurantAppOffer
{
    public function __construct(
        public Money $monthly,
        public Money $additionalBranch,
        public Money $extraPos,
        public Money $extraWaiter,
        public Money $extraKitchen,
        public int $includedPos,
        public int $includedWaiters,
        public int $includedKitchen,
        public int $yearlyMonths,
        public bool $earlyAccess,
    ) {}

    /**
     * Whether further branches are cheaper than the first.
     */
    public function hasBranchDiscount(): bool
    {
        return $this->additionalBranch->minor < $this->monthly->minor;
    }

    public function yearly(): Money
    {
        return Money::fromMinor($this->monthly->minor * $this->yearlyMonths, $this->monthly->currency);
    }

    /**
     * Monthly equivalent of a yearly payment, for "/ay" labels in yearly mode.
     */
    public function perMonthWhenYearly(Money $monthly): Money
    {
        return Money::fromMinor(intdiv($monthly->minor * $this->yearlyMonths, 12), $monthly->currency);
    }

    /**
     * Amounts in minor units for the pricing calculator (Alpine).
     *
     * @return array{monthly: int, additional: int, pos: int, waiter: int, kitchen: int, yearlyMonths: int}
     */
    public function calculatorAmounts(): array
    {
        return [
            'monthly' => $this->monthly->minor,
            'additional' => $this->additionalBranch->minor,
            'pos' => $this->extraPos->minor,
            'waiter' => $this->extraWaiter->minor,
            'kitchen' => $this->extraKitchen->minor,
            'yearlyMonths' => $this->yearlyMonths,
        ];
    }
}
