<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/**
 * Pricing of the "Restoran & Kafe Uygulaması" add-on (platform data, single
 * row id = 1), edited in /admin by super admins (RestaurantAppSettingPolicy).
 * Monthly amounts in kuruş, KDV-inclusive: monthly_amount for the first
 * branch, additional_branch_amount for each further one. Checkout copies
 * them (RestaurantAppRates) into what a subscription bought.
 */
class RestaurantAppSetting extends Model
{
    public const SINGLETON_ID = 1;

    /** @var list<string> */
    protected $fillable = [
        'is_public',
        'is_early_access',
        'monthly_amount',
        'additional_branch_amount',
        'extra_pos_amount',
        'extra_waiter_amount',
        'extra_kitchen_amount',
        'included_pos_devices',
        'included_waiter_devices',
        'included_kitchen_displays',
        'yearly_months',
    ];

    /**
     * The launch pricing (decided 2026-12-07): slightly below the market, see
     * docs/architecture/subscriptions.md § Restaurant app add-on.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_public' => true,
        'is_early_access' => true,
        'monthly_amount' => 99_900,
        'additional_branch_amount' => 74_900,
        'extra_pos_amount' => 24_900,
        'extra_waiter_amount' => 6_900,
        'extra_kitchen_amount' => 14_900,
        'included_pos_devices' => 1,
        'included_waiter_devices' => 3,
        'included_kitchen_displays' => 1,
        'yearly_months' => 8,
        'currency' => 'TRY',
    ];

    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
            'is_early_access' => 'boolean',
            'monthly_amount' => 'integer',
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

    /**
     * The settings row, or the unsaved launch defaults.
     */
    public static function current(): self
    {
        return static::query()->find(self::SINGLETON_ID) ?? (new self)->forceFill(['id' => self::SINGLETON_ID]);
    }

    public function money(int $minor): Money
    {
        return Money::fromMinor($minor, $this->currency);
    }
}
