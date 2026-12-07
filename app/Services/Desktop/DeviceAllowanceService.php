<?php

declare(strict_types=1);

namespace App\Services\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Exceptions\CrossTenantWriteException;
use App\Models\DesktopDevice;
use App\Models\SubscriptionRestaurantApp;
use App\Models\Tenant;
use App\Services\Subscription\FeatureGate;
use App\Support\Billing\RestaurantAppRates;
use App\Support\Billing\RestaurantAppSelection;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Keeps paired devices within the restaurant app add-on (decided
 * 2026-12-07: devices over the limit are suspended, the owner chooses which
 * keep working). A suspended device stays paired, keeps its data and may
 * still upload sales and unpair (`any-plan` routes); everything else answers
 * `device_suspended`.
 *
 * - sync(): after every subscription change (SubscriptionService). Trial:
 *   nothing is suspended. Otherwise devices outside the covered branches are
 *   suspended, and per role the devices that fit the limit keep working —
 *   those already in service first (the owner's choice), then the most
 *   recently seen; suspended devices that fit again are resumed. Without
 *   an add-on nothing changes (the API refuses those devices anyway).
 * - resume(): the owner's swap on the devices page.
 * - wouldSuspend(): the checkout warning before paying for $selection.
 */
final class DeviceAllowanceService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly FeatureGate $gate,
    ) {}

    /**
     * sync() for $tenantId, setting the context for it when another (or none) is set.
     */
    public function syncTenant(int $tenantId): void
    {
        if ($this->context->check() && $this->context->id() === $tenantId) {
            $this->sync();

            return;
        }

        $tenant = Tenant::query()->find($tenantId);

        if ($tenant === null) {
            return;
        }

        $previous = $this->context->check() ? $this->context->tenant() : null;
        $this->context->set($tenant);

        try {
            $this->sync();
        } finally {
            $previous === null ? $this->context->clear() : $this->context->set($previous);
        }
    }

    public function sync(): void
    {
        $tenant = $this->context->tenant();
        $this->gate->flush();
        $app = $this->gate->restaurantApp($tenant);

        if ($app === null) {
            return;
        }

        DB::transaction(function () use ($tenant, $app): void {
            $devices = DesktopDevice::query()->active()->lockForUpdate()->get();

            if ($this->gate->devicesUnlimited($tenant)) {
                $this->apply($devices, $devices->modelKeys());

                return;
            }

            $keep = $this->keep($devices, $app->locations->modelKeys(), fn (DesktopDeviceRole $role): int => (int) $this->gate->deviceLimit($tenant, $role));
            $this->apply($devices, $keep);
        });
    }

    /**
     * Devices that would stop working once $selection is paid ($selection
     * null: the add-on is dropped, so every paired device). $rates are the
     * rates it would be bought at.
     *
     * @return Collection<int, DesktopDevice>
     */
    public function wouldSuspend(?RestaurantAppSelection $selection, ?RestaurantAppRates $rates = null): Collection
    {
        $devices = DesktopDevice::query()->active()->with('location.translations')->get();

        if ($selection === null) {
            return $devices->values();
        }

        $rates ??= RestaurantAppRates::current();
        $app = $this->gate->restaurantApp($this->context->tenant());
        $covered = SubscriptionRestaurantApp::coverage($app, $selection->branches);
        $keep = $this->keep($devices, $covered, fn (DesktopDeviceRole $role): int => $rates->deviceLimit($selection, $role));

        return $devices->reject(fn (DesktopDevice $device): bool => in_array($device->getKey(), $keep, true))->values();
    }

    /**
     * Puts a suspended device back in service; when its role is at the
     * limit, $instead (a device of the same role in service) is suspended
     * in its place. The caller authorizes both devices' branches.
     *
     * @throws ValidationException
     */
    public function resume(DesktopDevice $device, ?DesktopDevice $instead = null): void
    {
        $tenant = $this->context->tenant();

        foreach (array_filter([$device, $instead]) as $record) {
            if ((int) $record->tenant_id !== $this->context->id()) {
                throw new CrossTenantWriteException('The device belongs to another tenant.');
            }
        }

        DB::transaction(function () use ($tenant, $device, $instead): void {
            $device = DesktopDevice::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            $app = $this->gate->restaurantApp($tenant);

            if ($device->isRevoked() || ! $device->isSuspended()) {
                return;
            }

            if ($app === null) {
                throw ValidationException::withMessages(['device' => __('desktop.pairing_refused.app_required')]);
            }

            if (! $this->gate->devicesUnlimited($tenant) && ! $app->locations->contains('id', $device->location_id)) {
                throw ValidationException::withMessages(['device' => __('desktop.pairing_refused.location_not_covered')]);
            }

            $limit = $this->gate->deviceLimit($tenant, $device->role);

            if ($limit !== null && $this->gate->deviceUsage($tenant, $device->role, withOpenCodes: false) >= $limit) {
                $instead = $instead === null ? null : DesktopDevice::query()->inService()->whereKey($instead->getKey())->where('role', $device->role)->lockForUpdate()->first();

                if ($instead === null) {
                    throw ValidationException::withMessages(['instead' => __('desktop.pairing_refused.device_limit', ['role' => $device->role->label(), 'limit' => $limit])]);
                }

                $instead->forceFill(['suspended_at' => now()])->save();
            }

            $device->forceFill(['suspended_at' => null])->save();
        });
    }

    /**
     * Ids of the devices that keep working: in a covered branch and within
     * their role's limit, in service before suspended, then most recently seen.
     *
     * @param  Collection<int, DesktopDevice>  $devices
     * @param  list<int>  $covered
     * @param  callable(DesktopDeviceRole): int  $limit
     * @return list<int>
     */
    private function keep(Collection $devices, array $covered, callable $limit): array
    {
        $keep = [];

        foreach (DesktopDeviceRole::cases() as $role) {
            $candidates = $devices
                ->filter(fn (DesktopDevice $device): bool => $device->role === $role && in_array((int) $device->location_id, $covered, true))
                ->sortBy([
                    fn (DesktopDevice $a, DesktopDevice $b): int => (int) $a->isSuspended() <=> (int) $b->isSuspended(),
                    fn (DesktopDevice $a, DesktopDevice $b): int => ($b->last_seen_at?->getTimestamp() ?? 0) <=> ($a->last_seen_at?->getTimestamp() ?? 0),
                    fn (DesktopDevice $a, DesktopDevice $b): int => $a->getKey() <=> $b->getKey(),
                ]);

            $keep = [...$keep, ...$candidates->take(max(0, $limit($role)))->modelKeys()];
        }

        return array_map(intval(...), $keep);
    }

    /**
     * @param  Collection<int, DesktopDevice>  $devices
     * @param  list<int>  $keep
     */
    private function apply(Collection $devices, array $keep): void
    {
        $resume = $devices->filter(fn (DesktopDevice $device): bool => $device->isSuspended() && in_array($device->getKey(), $keep, true))->modelKeys();
        $suspend = $devices->filter(fn (DesktopDevice $device): bool => ! $device->isSuspended() && ! in_array($device->getKey(), $keep, true))->modelKeys();

        if ($resume !== []) {
            DesktopDevice::query()->whereKey($resume)->update(['suspended_at' => null]);
        }

        if ($suspend !== []) {
            DesktopDevice::query()->whereKey($suspend)->update(['suspended_at' => now()]);
        }
    }
}
