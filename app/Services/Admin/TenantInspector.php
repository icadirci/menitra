<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\Location;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\SubscriptionRestaurantApp;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Read-only cross-tenant reads for /admin tenant pages (documented scope
 * bypass, tenancy.md § Allowed scope bypasses): only the allow-listed models
 * Location, Subscription, SubscriptionEvent, Payment and the subscription's
 * restaurant app add-on (SubscriptionRestaurantApp with its covered branch
 * names), always constrained to one tenant. Nothing here writes.
 */
final class TenantInspector
{
    public function liveSubscription(Tenant $tenant): ?Subscription
    {
        return Subscription::withoutTenantScope()
            ->where('tenant_id', $tenant->getKey())
            ->whereNull('ended_at')
            ->with('plan.translations')
            ->latest('id')
            ->first();
    }

    /**
     * The add-on of $subscription (a subscription of $tenant) and the names
     * of its covered branches, read without the scope but constrained to the
     * tenant on every table.
     *
     * @return array{SubscriptionRestaurantApp, list<string>}|null
     */
    public function restaurantApp(Tenant $tenant, Subscription $subscription): ?array
    {
        if ((int) $subscription->tenant_id !== (int) $tenant->getKey()) {
            return null;
        }

        $app = SubscriptionRestaurantApp::withoutTenantScope()
            ->where('tenant_id', $tenant->getKey())
            ->where('subscription_id', $subscription->getKey())
            ->first();

        if ($app === null) {
            return null;
        }

        $locationIds = DB::table('subscription_restaurant_app_locations')
            ->where('tenant_id', $tenant->getKey())
            ->where('subscription_restaurant_app_id', $app->getKey())
            ->pluck('location_id');

        $names = Location::withoutTenantScope()
            ->with('translations')
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('id', $locationIds)
            ->orderBy('id')
            ->get()
            ->map(fn (Location $location): string => $location->translate()?->name ?? $location->slug)
            ->all();

        return [$app, $names];
    }

    /**
     * Relationship for a read-only relation manager (deleted branches excluded).
     */
    public function locations(Tenant $tenant): HasMany
    {
        return new HasMany(Location::withoutTenantScope(), $tenant, 'locations.tenant_id', 'id');
    }

    public function subscriptionEvents(Tenant $tenant): HasMany
    {
        return new HasMany(SubscriptionEvent::withoutTenantScope(), $tenant, 'subscription_events.tenant_id', 'id');
    }

    /**
     * Payments for a read-only relation manager (no billing details: the
     * table selects only allow-listed columns).
     */
    public function payments(Tenant $tenant): HasMany
    {
        return new HasMany(Payment::withoutTenantScope(), $tenant, 'payments.tenant_id', 'id');
    }
}
