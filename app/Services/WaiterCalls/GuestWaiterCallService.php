<?php

declare(strict_types=1);

namespace App\Services\WaiterCalls;

use App\Enums\WaiterCallReason;
use App\Exceptions\InvalidTableTokenException;
use App\Models\Location;
use App\Models\QrCode;
use App\Models\Tenant;
use App\Models\WaiterCall;
use App\Services\Menu\MenuCacheKeys;
use App\Services\Notifications\StaffNotificationService;
use App\Tenancy\ResolvedTenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The guest side of waiter calls (docs/architecture/notifications.md, phase N1):
 * a table token for the QR redirect and the call itself. The tenant comes
 * from the public resolver (URL or QR code); every record is read through the
 * tenant scope with the tenant's TenantContext set for the duration of the
 * call only.
 */
final class GuestWaiterCallService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly WaiterCallService $waiterCalls,
        private readonly TableToken $tokens,
        private readonly StaffNotificationService $notifications,
    ) {}

    /**
     * Token for the redirect of a table code, only while guests may call.
     */
    public function tokenFor(ResolvedTenant $tenant, string $code): ?string
    {
        $active = $this->withTenant($tenant, fn (Tenant $model): bool => $this->waiterCalls->isActive($model));

        return $active ? $this->tokens->issue($code) : null;
    }

    /**
     * Records a call and notifies the staff (devices poll staff_notifications;
     * /app reads waiter_calls). A repeat for the same table and reason inside the
     * repeat window is answered the same way but not recorded again.
     *
     * @throws InvalidTableTokenException token invalid or expired, or its table gone
     * @throws NotFoundHttpException calls are not offered (switch, plan, tenant offline)
     */
    public function call(ResolvedTenant $tenant, string $token, WaiterCallReason $reason): void
    {
        abort_unless($tenant->isOnline(), 404);

        $code = $this->tokens->verify($token) ?? throw new InvalidTableTokenException;

        $this->withTenant($tenant, function (Tenant $model) use ($code, $reason): void {
            abort_unless($this->waiterCalls->isActive($model), 404);

            // Through the tenant scope: another tenant's code is simply not found.
            $qr = QrCode::query()
                ->where('code', $code)
                ->where('is_active', true)
                ->whereNotNull('location_table_id')
                ->first();

            $active = $qr !== null && Location::query()->whereKey($qr->location_id)->where('is_active', true)->exists();

            if (! $active) {
                throw new InvalidTableTokenException;
            }

            $marker = MenuCacheKeys::waiterCallRepeat((int) $model->getKey(), (int) $qr->location_table_id, $reason->value);

            if (! Cache::add($marker, true, (int) config('waiter_calls.repeat_window'))) {
                return;
            }

            DB::transaction(function () use ($qr, $reason): void {
                $call = WaiterCall::query()->create([
                    'location_id' => $qr->location_id,
                    'location_table_id' => $qr->location_table_id,
                    'reason' => $reason,
                ]);

                $this->notifications->notifyWaiterCall($call);
            });
        });
    }

    /**
     * @template T
     *
     * @param  Closure(Tenant): T  $callback
     * @return T
     */
    private function withTenant(ResolvedTenant $tenant, Closure $callback): mixed
    {
        $model = Tenant::query()->findOrFail($tenant->id);
        $previous = $this->context->check() ? $this->context->tenant() : null;
        $this->context->set($model);

        try {
            return $callback($model);
        } finally {
            $previous !== null ? $this->context->set($previous) : $this->context->clear();
        }
    }
}
