<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\DesktopApiException;
use App\Models\DesktopDevice;
use App\Models\Location;
use App\Services\Desktop\DesktopDeviceResolver;
use App\Services\Subscription\FeatureGate;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menitra Desktop API authentication (docs/architecture/desktop-api.md).
 *
 * Bearer device token → device → tenant (must be active) → TenantContext →
 * branch through the tenant scope (must not be deleted) → the restaurant app
 * add-on in the live subscription (trialing, active, past due, grace) and
 * the device not suspended (over the add-on's limits), unless the route is
 * marked `any-plan` (session info, unpairing, uploading sales), so a lapsed
 * subscription never loses data.
 *
 * The device is available as $request->attributes->get(DesktopDevice::class).
 */
class AuthenticateDesktopDevice
{
    public const string ANY_PLAN = 'any-plan';

    /** Seconds between last_seen_at writes. */
    private const int SEEN_INTERVAL = 60;

    public function __construct(
        private readonly TenantContext $context,
        private readonly DesktopDeviceResolver $resolver,
        private readonly FeatureGate $gate,
    ) {}

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $this->context->clear();

        $device = $this->resolver->resolve((string) $request->bearerToken()) ?? throw DesktopApiException::unauthenticated();
        $tenant = $device->tenant;

        if (! $tenant->isActive()) {
            throw DesktopApiException::tenantUnavailable();
        }

        $this->context->set($tenant);

        $location = Location::query()->find($device->location_id) ?? throw DesktopApiException::locationUnavailable();

        if ($mode !== self::ANY_PLAN && ! $this->gate->restaurantAppActive($tenant)) {
            throw DesktopApiException::featureUnavailable();
        }

        if ($mode !== self::ANY_PLAN && $device->isSuspended()) {
            throw DesktopApiException::deviceSuspended();
        }

        $this->markSeen($device, self::appVersion($request));

        $request->attributes->set(DesktopDevice::class, $device->setRelation('location', $location));

        return $next($request);
    }

    /**
     * The X-Menitra-Desktop header ("0.1.0"), or null when missing or malformed.
     */
    public static function appVersion(Request $request): ?string
    {
        $version = (string) $request->header('X-Menitra-Desktop', '');

        return preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $version) === 1 ? $version : null;
    }

    /**
     * At most once a minute, one conditional UPDATE without model events.
     */
    private function markSeen(DesktopDevice $device, ?string $version): void
    {
        $now = now();

        if ($device->last_seen_at !== null && $device->last_seen_at->diffInSeconds($now) < self::SEEN_INTERVAL && ($version === null || $version === $device->app_version)) {
            return;
        }

        DesktopDevice::query()
            ->whereKey($device->getKey())
            ->toBase()
            ->update(array_filter([
                'last_seen_at' => $now,
                'app_version' => $version,
            ], fn ($value): bool => $value !== null));
    }
}
