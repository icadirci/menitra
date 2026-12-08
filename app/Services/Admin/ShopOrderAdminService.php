<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\AdminAuditAction;
use App\Enums\DesktopDeviceRole;
use App\Enums\ShopOrderStatus;
use App\Enums\ShopProductKind;
use App\Models\Location;
use App\Models\Payment;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopProduct;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Desktop\DesktopPairingService;
use App\Services\Shop\ShopOrderService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Shop orders of every business for /admin (documented scope bypass,
 * tenancy.md § Admin bypass rules). The bypass only reads; a change first sets
 * TenantContext to the order's own tenant, goes through ShopOrderService
 * (tenant scope active), and restores the previous context. Super admins
 * only (ShopOrderPolicy::manage); every change is audited.
 */
class ShopOrderAdminService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ShopOrderService $orders,
        private readonly AdminAudit $audit,
        private readonly DesktopPairingService $pairing,
    ) {}

    /**
     * @return Builder<ShopOrder>
     */
    public function query(): Builder
    {
        return ShopOrder::withoutTenantScope()
            ->with(['tenant' => fn ($tenant) => $tenant->withTrashed()->with('translations')]);
    }

    /**
     * @return Collection<int, ShopOrderItem>
     */
    public function items(ShopOrder $order): Collection
    {
        return ShopOrderItem::withoutTenantScope()
            ->where('tenant_id', $order->tenant_id)
            ->where('shop_order_id', $order->getKey())
            ->orderBy('id')
            ->get();
    }

    public function payment(ShopOrder $order): ?Payment
    {
        return Payment::withoutTenantScope()
            ->where('tenant_id', $order->tenant_id)
            ->where('shop_order_id', $order->getKey())
            ->first();
    }

    /**
     * Whether devices sold with this order can be paired before shipping:
     * the order is paid or being prepared and holds at least one device.
     */
    public function canPairDevices(ShopOrder $order): bool
    {
        return in_array($order->status, [ShopOrderStatus::Paid, ShopOrderStatus::Preparing], true)
            && ShopProduct::query()
                ->where('kind', ShopProductKind::Device)
                ->whereIn('id', $this->items($order)->pluck('shop_product_id'))
                ->exists();
    }

    /**
     * The order's business' branches for the pairing form: [id => name].
     * Read in the order's own tenant context.
     *
     * @return array<int, string>
     */
    public function locations(ShopOrder $order): array
    {
        return $this->inTenant($order, fn (): array => Location::query()
            ->with('translations')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Location $location): array => [$location->getKey() => (string) ($location->translate()?->name ?? $location->slug)])
            ->all());
    }

    /**
     * Creates a pairing code for a device sold with the order, so it ships
     * already paired with the business (setup wizard S3). Goes through
     * DesktopPairingService in the order's tenant context, so the branch is
     * found only through the tenant scope and the restaurant app add-on
     * limits apply as in /app. Super admins only; audited without the code.
     *
     * @return string the code (XXXX-XXXX), shown once
     *
     * @throws ValidationException
     */
    public function pairDevice(User $actor, ShopOrder $order, int $locationId, DesktopDeviceRole $role, string $name): string
    {
        Gate::forUser($actor)->authorize('manage', $order);

        if (! $this->canPairDevices($order)) {
            throw ValidationException::withMessages(['location_id' => __('shop.admin.orders.pair_unavailable')]);
        }

        return $this->inTenant($order, function (Tenant $tenant) use ($actor, $order, $locationId, $role, $name): string {
            $location = Location::query()->find($locationId)
                ?? throw ValidationException::withMessages(['location_id' => __('shop.admin.orders.pair_unavailable')]);

            return DB::transaction(function () use ($actor, $order, $tenant, $location, $role, $name): string {
                $code = $this->pairing->createCode($location, $role, $name, null);
                $this->audit->record(AdminAuditAction::ShopOrderDevicePaired, $actor, $tenant, [
                    'order' => $order->order_number,
                    'location' => $location->getKey(),
                    'role' => $role->value,
                ]);

                return $code;
            });
        });
    }

    public function prepare(User $actor, ShopOrder $order): void
    {
        $this->change($actor, $order, AdminAuditAction::ShopOrderPreparing, fn (ShopOrder $order) => $this->orders->prepare($order));
    }

    public function ship(User $actor, ShopOrder $order, string $carrier, ?string $trackingNumber, ?string $trackingUrl): void
    {
        $this->change($actor, $order, AdminAuditAction::ShopOrderShipped, fn (ShopOrder $order) => $this->orders->ship($order, $carrier, $trackingNumber, $trackingUrl));
    }

    public function deliver(User $actor, ShopOrder $order): void
    {
        $this->change($actor, $order, AdminAuditAction::ShopOrderDelivered, fn (ShopOrder $order) => $this->orders->deliver($order));
    }

    public function cancel(User $actor, ShopOrder $order, string $reason): void
    {
        $this->change($actor, $order, AdminAuditAction::ShopOrderCancelled, fn (ShopOrder $order) => $this->orders->cancel($order, $reason));
    }

    public function markRefunded(User $actor, ShopOrder $order): void
    {
        $this->change($actor, $order, AdminAuditAction::ShopOrderRefunded, fn (ShopOrder $order) => $this->orders->markRefunded($order));
    }

    /**
     * Runs $callback with the order's tenant as the context, then restores it.
     *
     * @template T
     *
     * @param  Closure(Tenant): T  $callback
     * @return T
     */
    private function inTenant(ShopOrder $order, Closure $callback): mixed
    {
        $tenant = Tenant::withTrashed()->findOrFail($order->tenant_id);
        $previous = $this->context->check() ? $this->context->tenant() : null;
        $this->context->set($tenant);

        try {
            return $callback($tenant);
        } finally {
            $previous !== null ? $this->context->set($previous) : $this->context->clear();
        }
    }

    /**
     * @param  Closure(ShopOrder): mixed  $change
     */
    private function change(User $actor, ShopOrder $order, AdminAuditAction $action, Closure $change): void
    {
        Gate::forUser($actor)->authorize('manage', $order);

        $tenant = Tenant::withTrashed()->findOrFail($order->tenant_id);
        $previous = $this->context->check() ? $this->context->tenant() : null;
        $this->context->set($tenant);

        try {
            DB::transaction(function () use ($actor, $order, $tenant, $action, $change): void {
                $change(ShopOrder::query()->findOrFail($order->getKey()));
                $this->audit->record($action, $actor, $tenant, ['order' => $order->order_number]);
            });
        } finally {
            $previous !== null ? $this->context->set($previous) : $this->context->clear();
        }
    }
}
