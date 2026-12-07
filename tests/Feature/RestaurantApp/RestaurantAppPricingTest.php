<?php

declare(strict_types=1);

namespace Tests\Feature\RestaurantApp;

use App\Enums\BillingInterval;
use App\Enums\DesktopDeviceRole;
use App\Models\RestaurantAppSetting;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Rates and quantities of the restaurant app add-on: the first branch at full
 * price, further branches discounted, extra devices, yearly = yearly_months × monthly.
 */
class RestaurantAppPricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_launch_rates_come_from_the_settings_defaults(): void
    {
        $rates = RestaurantAppRates::current();

        $this->assertSame(99_900, $rates->firstBranchAmount);
        $this->assertSame(74_900, $rates->additionalBranchAmount);
        $this->assertSame(8, $rates->yearlyMonths);
        $this->assertSame('TRY', $rates->currency);
    }

    public function test_saved_settings_are_used(): void
    {
        RestaurantAppSetting::current()->fill(['monthly_amount' => 120_000, 'additional_branch_amount' => 90_000])->save();

        $rates = RestaurantAppRates::current();

        $this->assertSame(120_000, $rates->firstBranchAmount);
        $this->assertSame(90_000, $rates->additionalBranchAmount);
    }

    public function test_further_branches_are_cheaper_than_buying_each_separately(): void
    {
        $rates = RestaurantAppRates::current();

        $this->assertSame(99_900, $rates->monthly(RestaurantAppSelection::make(1)));
        $this->assertSame(99_900 + 74_900, $rates->monthly(RestaurantAppSelection::make(2)));
        $this->assertSame(99_900 + 4 * 74_900, $rates->monthly(RestaurantAppSelection::make(5)));
        $this->assertLessThan(5 * $rates->monthly(RestaurantAppSelection::make(1)), $rates->monthly(RestaurantAppSelection::make(5)));
    }

    public function test_extra_devices_and_intervals(): void
    {
        $rates = RestaurantAppRates::current();
        $selection = RestaurantAppSelection::make(2, 1, 2, 3);
        $monthly = 99_900 + 74_900 + 24_900 + 2 * 6_900 + 3 * 14_900;

        $this->assertSame($monthly, $rates->monthly($selection));
        $this->assertSame($monthly, $rates->amount($selection, BillingInterval::Monthly));
        $this->assertSame(8 * $monthly, $rates->amount($selection, BillingInterval::Yearly));
        $this->assertSame(3 * 8 * $monthly, $rates->amount($selection, BillingInterval::Yearly, 3));
    }

    public function test_device_limits_are_included_per_branch_plus_extras(): void
    {
        $rates = RestaurantAppRates::current();
        $selection = RestaurantAppSelection::make(2, 1, 2, 0);

        $this->assertSame(2 * 1 + 1, $rates->deviceLimit($selection, DesktopDeviceRole::Pos));
        $this->assertSame(2 * 3 + 2, $rates->deviceLimit($selection, DesktopDeviceRole::Waiter));
        $this->assertSame(2 * 1, $rates->deviceLimit($selection, DesktopDeviceRole::Kitchen));
    }

    /**
     * @return array<string, array{mixed, mixed, mixed, mixed, ?int}>
     */
    public static function invalidSelections(): array
    {
        return [
            'no branch' => [0, 0, 0, 0, null],
            'too many branches' => [51, 0, 0, 0, null],
            'over the plan' => [2, 0, 0, 0, 1],
            'negative extra' => [1, -1, 0, 0, null],
            'too many extras' => [1, 0, 51, 0, null],
            'fraction' => [1, '1.5', 0, 0, null],
            'text' => [1, 0, 0, 'abc', null],
            'array' => [[1], 0, 0, 0, null],
        ];
    }

    #[DataProvider('invalidSelections')]
    public function test_strict_selection_rejects_invalid_quantities(mixed $branches, mixed $pos, mixed $waiter, mixed $kitchen, ?int $max): void
    {
        $this->expectException(ValidationException::class);

        RestaurantAppSelection::make($branches, $pos, $waiter, $kitchen, $max);
    }

    public function test_strict_selection_accepts_numeric_strings_within_the_plan(): void
    {
        $selection = RestaurantAppSelection::make('3', '0', '50', 2, 3);

        $this->assertSame(['branches' => 3, 'extra_pos' => 0, 'extra_waiter' => 50, 'extra_kitchen' => 2], $selection->toArray());
    }

    public function test_url_selection_is_only_a_hint(): void
    {
        $this->assertNull(RestaurantAppSelection::fromQuery([]));
        $this->assertNull(RestaurantAppSelection::fromQuery(['app' => '0', 'branches' => '2']));
        $this->assertNull(RestaurantAppSelection::fromQuery(['app' => '1', 'pos' => '-1']));
        $this->assertNull(RestaurantAppSelection::fromQuery(['app' => '1', 'waiter' => ['1']]));
        $this->assertNull(RestaurantAppSelection::fromQuery(['app' => '1', 'kitchen' => '999']));

        $this->assertSame(
            ['branches' => 1, 'extra_pos' => 0, 'extra_waiter' => 1, 'extra_kitchen' => 2],
            RestaurantAppSelection::fromQuery(['app' => '1', 'branches' => '1', 'pos' => '0', 'waiter' => '1', 'kitchen' => '2'])?->toArray(),
        );
        // More branches than the plan allows are capped, not refused.
        $this->assertSame(1, RestaurantAppSelection::fromQuery(['app' => '1', 'branches' => '4'], 1)?->branches);
        // Without quantities: one branch, no extras.
        $this->assertSame(['branches' => 1, 'extra_pos' => 0, 'extra_waiter' => 0, 'extra_kitchen' => 0], RestaurantAppSelection::fromQuery(['app' => '1'])?->toArray());
    }
}
