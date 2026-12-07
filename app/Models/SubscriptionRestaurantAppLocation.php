<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A branch covered by a subscription's restaurant app add-on
 * (subscription_restaurant_app_locations). A pivot model so tenant_id comes
 * from the context (BelongsToTenant) and the relation stays eager-loadable.
 */
class SubscriptionRestaurantAppLocation extends Pivot
{
    use BelongsToTenant;

    protected $table = 'subscription_restaurant_app_locations';

    public $incrementing = true;

    /** @var list<string> */
    protected $fillable = [
        'subscription_restaurant_app_id',
        'location_id',
    ];
}
