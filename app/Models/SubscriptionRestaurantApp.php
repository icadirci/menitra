<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasRestaurantAppConfiguration;
use App\Support\Billing\RestaurantAppSelection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * The restaurant app add-on of a subscription (docs/architecture/subscriptions.md
 * § Restaurant app add-on): quantities, the rates they were bought at, the
 * covered branches and a decrease waiting for the period end. Tenant-owned;
 * written only through SubscriptionService, so nothing is mass-assignable.
 */
class SubscriptionRestaurantApp extends Model
{
    use BelongsToTenant, HasRestaurantAppConfiguration;

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            ...$this->configurationCasts(),
            'pending_branches' => 'integer',
            'pending_extra_pos' => 'integer',
            'pending_extra_waiter' => 'integer',
            'pending_extra_kitchen' => 'integer',
            'pending_effective_at' => 'immutable_datetime',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * Covered branches (at most `branches`). tenant_id is set by the pivot
     * model (BelongsToTenant) for the composite foreign keys.
     */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'subscription_restaurant_app_locations')
            ->using(SubscriptionRestaurantAppLocation::class)
            ->withTimestamps();
    }

    /**
     * The branches $branches would cover: the covered ones that still exist
     * while they fit ($app null = none yet), then the tenant's other
     * branches, the default branch first. Read through the tenant scope.
     *
     * @return list<int>
     */
    public static function coverage(?self $app, int $branches): array
    {
        $keep = $app === null ? [] : array_slice($app->locations()->orderBy('locations.id')->pluck('locations.id')->all(), 0, $branches);
        $missing = $branches - count($keep);

        if ($missing > 0) {
            $keep = [...$keep, ...Location::query()
                ->whereNotIn('id', $keep)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->limit($missing)
                ->pluck('id')
                ->all()];
        }

        return array_map(intval(...), $keep);
    }

    public function hasPendingChange(): bool
    {
        return $this->pending_branches !== null;
    }

    /**
     * The add-on ends at the period end.
     */
    public function isPendingRemoval(): bool
    {
        return $this->pending_branches === 0;
    }

    /**
     * The decreased quantities that apply at the period end; null without a
     * pending change or when the add-on is being removed.
     */
    public function pendingSelection(): ?RestaurantAppSelection
    {
        if ($this->pending_branches === null || $this->pending_branches === 0) {
            return null;
        }

        return RestaurantAppSelection::make($this->pending_branches, $this->pending_extra_pos, $this->pending_extra_waiter, $this->pending_extra_kitchen);
    }
}
