<?php

declare(strict_types=1);

namespace App\Services\Subscription;

use App\Enums\DesktopDeviceRole;
use App\Enums\PlanFeature;
use App\Enums\SubscriptionStatus;
use App\Exceptions\CrossTenantWriteException;
use App\Exceptions\DevicePairingRefusedException;
use App\Exceptions\PlanLimitExceededException;
use App\Models\DesktopDevice;
use App\Models\DesktopPairingCode;
use App\Models\Location;
use App\Models\LocationTable;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\QrCode;
use App\Models\Subscription;
use App\Models\SubscriptionRestaurantApp;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\TenantMembership;
use App\Tenancy\TenantContext;
use LogicException;

/**
 * The only place plan limits are evaluated (docs/architecture/subscriptions.md).
 *
 * - The plan of the live subscription applies while it is trialing, active,
 *   past_due or grace. Without one (expired or none) nothing new may be
 *   created and boolean features are off.
 * - It restricts creation and feature access only; viewing, editing and
 *   deleting existing records are never blocked here.
 * - Enforced by the backend services that create resources
 *   (ensureCanCreate()); UI hints are informational.
 *
 * - The restaurant app add-on (docs/architecture/subscriptions.md § Restaurant
 *   app add-on) is part of the same live subscription: its devices work
 *   while it is trialing, active, past_due or grace; new devices are paired
 *   only outside grace, in covered branches and within the per-role limit
 *   (included per branch × branches + extras). During the trial devices are
 *   not limited.
 *
 * Scoped singleton: limits are memoised per request/job.
 */
class FeatureGate
{
    /** @var array<int, Subscription|null> tenant id => live subscription in an applicable status */
    private array $subscriptions = [];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * null = unlimited; 0 = not included (or no applicable subscription).
     */
    public function limit(Tenant $tenant, PlanFeature $feature): ?int
    {
        $limits = $this->limitsFor($tenant);

        if ($limits === null || ! array_key_exists($feature->value, $limits)) {
            return 0;
        }

        return $limits[$feature->value];
    }

    /**
     * Boolean features: enabled. Count features: one more row fits
     * ($currentCount defaults to the current usage).
     */
    public function allows(Tenant $tenant, PlanFeature $feature, ?int $currentCount = null): bool
    {
        $limit = $this->limit($tenant, $feature);

        if ($feature->isBoolean()) {
            return $limit === null || $limit >= 1;
        }

        if ($limit === null) {
            return true;
        }

        return ($currentCount ?? $this->usage($tenant, $feature)) < $limit;
    }

    /**
     * @throws PlanLimitExceededException
     */
    public function ensureCanCreate(Tenant $tenant, PlanFeature $feature): void
    {
        if (! $this->allows($tenant, $feature)) {
            throw new PlanLimitExceededException($feature, $this->limit($tenant, $feature));
        }
    }

    /**
     * Count features have a countable usage.
     */
    public function tracksUsage(PlanFeature $feature): bool
    {
        return ! $feature->isBoolean();
    }

    /**
     * Current number of rows for a count feature. Soft-deleted rows don't
     * count (restoring one is a creation and must be checked).
     */
    public function usage(Tenant $tenant, PlanFeature $feature): int
    {
        $this->assertCurrentTenant($tenant);

        return match ($feature) {
            PlanFeature::MaxLocations => Location::query()->count(),
            PlanFeature::MaxMenus => Menu::query()->count(),
            PlanFeature::MaxLanguages => $tenant->locales()->count(),
            PlanFeature::MaxItems => MenuItem::query()->count(),
            // Table codes come with their table and count as tables only.
            PlanFeature::MaxQrCodes => QrCode::query()->whereNull('location_table_id')->count(),
            PlanFeature::MaxTables => LocationTable::query()->count(),
            PlanFeature::MaxMembers => $this->memberUsage($tenant),
            default => throw new LogicException("[{$feature->value}] is not a count feature."),
        };
    }

    /**
     * Active memberships (the owner included) plus pending invitations, in
     * one query. Memberships aren't tenant-scoped, hence the explicit
     * tenant_id; invitations go through the tenant scope.
     */
    private function memberUsage(Tenant $tenant): int
    {
        $row = TenantMembership::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('is_active', true)
            ->selectRaw('count(*) as members')
            ->selectSub(TenantInvitation::query()->pending()->selectRaw('count(*)'), 'invitations')
            ->toBase()
            ->first();

        return (int) $row->members + (int) $row->invitations;
    }

    /**
     * Forget memoised limits (after a plan or subscription change in the same request).
     */
    public function flush(): void
    {
        $this->subscriptions = [];
    }

    /**
     * The add-on of the applicable live subscription (null = none, or no
     * applicable subscription). Its devices may use the API.
     */
    public function restaurantApp(Tenant $tenant): ?SubscriptionRestaurantApp
    {
        // Loaded on first use, so plan-limit checks don't pay for it.
        return $this->subscriptionFor($tenant)?->loadMissing('restaurantApp.locations')->restaurantApp;
    }

    public function restaurantAppActive(Tenant $tenant): bool
    {
        return $this->restaurantApp($tenant) !== null;
    }

    /**
     * New devices may be paired (within the limits): the add-on outside grace.
     */
    public function canPairDevices(Tenant $tenant): bool
    {
        return $this->restaurantAppActive($tenant) && $this->subscriptionFor($tenant)->status !== SubscriptionStatus::Grace;
    }

    /**
     * Trial: any number of devices in any branch.
     */
    public function devicesUnlimited(Tenant $tenant): bool
    {
        return $this->restaurantAppActive($tenant) && $this->subscriptionFor($tenant)->status === SubscriptionStatus::Trialing;
    }

    /**
     * Devices of $role that may be in service: null = unlimited (trial), 0 without the add-on.
     */
    public function deviceLimit(Tenant $tenant, DesktopDeviceRole $role): ?int
    {
        $app = $this->restaurantApp($tenant);

        return match (true) {
            $app === null => 0,
            $this->devicesUnlimited($tenant) => null,
            default => $app->rates()->deviceLimit($app->selection(), $role),
        };
    }

    /**
     * Devices of $role in service plus open pairing codes for that role
     * (a code reserves its device's place).
     */
    public function deviceUsage(Tenant $tenant, DesktopDeviceRole $role, bool $withOpenCodes = true): int
    {
        $this->assertCurrentTenant($tenant);

        $devices = DesktopDevice::query()->inService()->where('role', $role)->count();

        return $devices + ($withOpenCodes
            ? DesktopPairingCode::query()->where('role', $role)->whereNull('used_at')->where('expires_at', '>', now())->count()
            : 0);
    }

    /**
     * Whether a device may be paired in $location: the add-on outside grace,
     * a covered branch (any branch in the trial) and room under the role's
     * limit. $redeeming: a code is being redeemed, whose place was reserved
     * when it was created, so only devices count.
     *
     * @throws DevicePairingRefusedException
     */
    public function ensureCanPairDevice(Tenant $tenant, DesktopDeviceRole $role, Location $location, bool $redeeming = false): void
    {
        $app = $this->restaurantApp($tenant);

        if ($app === null) {
            throw DevicePairingRefusedException::because('app_required', $role);
        }

        if ($this->subscriptionFor($tenant)->status === SubscriptionStatus::Grace) {
            throw DevicePairingRefusedException::because('app_inactive', $role);
        }

        if ($this->devicesUnlimited($tenant)) {
            return;
        }

        if (! $app->locations->contains('id', $location->getKey())) {
            throw DevicePairingRefusedException::because('location_not_covered', $role);
        }

        $limit = (int) $this->deviceLimit($tenant, $role);

        if ($this->deviceUsage($tenant, $role, withOpenCodes: ! $redeeming) >= $limit) {
            throw DevicePairingRefusedException::because('device_limit', $role, $limit);
        }
    }

    /**
     * @return array<string, int|null>|null
     */
    private function limitsFor(Tenant $tenant): ?array
    {
        return $this->subscriptionFor($tenant)?->plan?->limits
            ->mapWithKeys(fn ($limit): array => [$limit->feature->value => $limit->limit_value])
            ->all();
    }

    private function subscriptionFor(Tenant $tenant): ?Subscription
    {
        $this->assertCurrentTenant($tenant);

        $key = (int) $tenant->getKey();

        if (! array_key_exists($key, $this->subscriptions)) {
            $this->subscriptions[$key] = Subscription::query()
                ->whereNull('ended_at')
                ->whereIn('status', [
                    SubscriptionStatus::Trialing,
                    SubscriptionStatus::Active,
                    SubscriptionStatus::PastDue,
                    SubscriptionStatus::Grace,
                ])
                ->with('plan.limits')
                ->first();
        }

        return $this->subscriptions[$key];
    }

    /**
     * Subscriptions and usage are read through the tenant scope, so the gate
     * only answers for the tenant in TenantContext.
     */
    private function assertCurrentTenant(Tenant $tenant): void
    {
        if (! $this->context->check() || $this->context->id() !== (int) $tenant->getKey()) {
            throw new CrossTenantWriteException('FeatureGate can only evaluate the tenant in the current TenantContext.');
        }
    }
}
