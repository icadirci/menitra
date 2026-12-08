<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MenuTheme;
use App\Enums\PlanFeature;
use App\Support\Money;
use Illuminate\Support\Number;

/**
 * Display data of one public plan, already resolved for the current locale.
 *
 * $limits mirrors plan_limits: feature value => limit_value (null = unlimited,
 * 0/1 for boolean features); a feature without an entry is not included.
 * These are display values only — enforcement stays in FeatureGate.
 */
final readonly class PricingPlan
{
    /**
     * @param  array<string, int|null>  $limits
     */
    public function __construct(
        public string $code,
        public string $name,
        public ?string $description,
        public bool $featured,
        public Money $monthly,
        public ?Money $yearly,
        public ?Money $yearlyPerMonth,
        public ?int $yearlySavingPercent,
        public array $limits = [],
        public ?int $trialDays = null,
        public ?int $includedLocations = null,
        public ?Money $extraLocationMonthly = null,
        public ?Money $extraLocationYearly = null,
    ) {}

    /**
     * Whether the plan charges for branches beyond the included ones.
     */
    public function hasLocationPricing(): bool
    {
        return $this->extraLocationMonthly !== null || $this->extraLocationYearly !== null;
    }

    /**
     * Included: the feature is built, and a limit row exists and is unlimited
     * or at least 1. Unbuilt features are never advertised, whatever the row says.
     */
    public function includes(PlanFeature $feature): bool
    {
        if (! $feature->isAvailable() || ! array_key_exists($feature->value, $this->limits)) {
            return false;
        }

        $limit = $this->limits[$feature->value];

        return $limit === null || $limit >= 1;
    }

    /**
     * Display data for the Alpine calculators (pricing page, setup wizard),
     * amounts in minor units; null limits mean unlimited. The server prices
     * everything again at registration (BillingCalculator).
     *
     * @return array{code: string, name: string, monthly: int, yearly: int, maxLocations: ?int, maxTables: ?int, included: int, extraMonthly: ?int, extraYearly: ?int}
     */
    public function toCalculator(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'monthly' => $this->monthly->minor,
            'yearly' => $this->yearly?->minor ?? $this->monthly->minor * 12,
            'maxLocations' => $this->isUnlimited(PlanFeature::MaxLocations) ? null : ($this->limit(PlanFeature::MaxLocations) ?? 1),
            'maxTables' => $this->isUnlimited(PlanFeature::MaxTables) ? null : ($this->limit(PlanFeature::MaxTables) ?? 0),
            'included' => $this->includedLocations ?? 1,
            'extraMonthly' => $this->extraLocationMonthly?->minor,
            'extraYearly' => $this->extraLocationYearly?->minor
                ?? ($this->extraLocationMonthly ? $this->extraLocationMonthly->minor * 12 : null),
        ];
    }

    public function isUnlimited(PlanFeature $feature): bool
    {
        return ! $feature->isBoolean()
            && array_key_exists($feature->value, $this->limits)
            && $this->limits[$feature->value] === null;
    }

    public function limit(PlanFeature $feature): ?int
    {
        return $this->limits[$feature->value] ?? null;
    }

    /**
     * Comparison table cell text of an included count feature, e.g. "100" or "Sınırsız".
     */
    public function limitText(PlanFeature $feature): string
    {
        return $this->isUnlimited($feature)
            ? __('plans.unlimited')
            : (string) Number::format((int) $this->limit($feature), locale: app()->getLocale());
    }

    /**
     * Plan card bullet points, built only from included features
     * (e.g. "3 menus", "Unlimited products") plus the number of menu themes
     * the plan can use (basic themes always, the others with premium_themes).
     *
     * @return list<string>
     */
    public function highlights(): array
    {
        $points = [];

        foreach (PlanFeature::cases() as $feature) {
            if ($feature === PlanFeature::PremiumThemes) {
                $points[] = $this->themesHighlight();

                continue;
            }

            if (! $this->includes($feature)) {
                continue;
            }

            $points[] = match (true) {
                $feature->isBoolean() => $feature->label(),
                $this->isUnlimited($feature) => __("plans.allowance_unlimited.{$feature->value}"),
                default => trans_choice("plans.allowance.{$feature->value}", (int) $this->limit($feature), [
                    'count' => Number::format((int) $this->limit($feature), locale: app()->getLocale()),
                ]),
            };
        }

        return $points;
    }

    private function themesHighlight(): string
    {
        $themes = MenuTheme::cases();

        if ($this->includes(PlanFeature::PremiumThemes)) {
            return trans_choice('plans.themes_all', count($themes), ['count' => count($themes)]);
        }

        $basic = count(array_filter($themes, fn (MenuTheme $theme): bool => $theme->requiredFeature() === null));

        return trans_choice('plans.themes_basic', $basic, ['count' => $basic]);
    }
}
