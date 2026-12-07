<?php

declare(strict_types=1);

namespace App\Services\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Exceptions\CrossTenantWriteException;
use App\Exceptions\DesktopApiException;
use App\Exceptions\DevicePairingRefusedException;
use App\Models\DesktopDevice;
use App\Models\DesktopPairingCode;
use App\Models\Location;
use App\Models\QrCode;
use App\Models\TenantMembership;
use App\Services\Subscription\FeatureGate;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pairs Menitra Desktop devices with a branch (docs/architecture/desktop-api.md).
 *
 * - createCode(): /app, inside the tenant's context. The caller authorizes
 *   (LocationPolicy::manageDesktopDevices); this service re-checks the branch
 *   and the restaurant app add-on (FeatureGate::ensureCanPairDevice(): add-on
 *   outside grace, covered branch, room under the role's device limit; an
 *   open code reserves its device's place).
 * - pair(): the public /pair endpoint. The code identifies the tenant
 *   (DesktopPairingCodeResolver); the context is set to that tenant only for
 *   the pairing and restored afterwards.
 *
 * The code and the token are returned once and stored only as hashes.
 */
final class DesktopPairingService
{
    public const int MAX_NAME_LENGTH = 64;

    public function __construct(
        private readonly TenantContext $context,
        private readonly FeatureGate $gate,
        private readonly DesktopPairingCodeResolver $resolver,
    ) {}

    /**
     * @return string the code as shown to the user (XXXX-XXXX)
     *
     * @throws ValidationException
     */
    public function createCode(Location $location, DesktopDeviceRole $role, mixed $name, ?TenantMembership $createdBy): string
    {
        $this->assertUsableLocation($location);
        $name = $this->name($name);

        try {
            $this->gate->ensureCanPairDevice($this->context->tenant(), $role, $location);
        } catch (DevicePairingRefusedException $exception) {
            throw ValidationException::withMessages([$exception->reason === 'location_not_covered' ? 'location_id' : 'role' => $exception->getMessage()]);
        }

        if ($createdBy !== null && (int) $createdBy->tenant_id !== $this->context->id()) {
            throw new CrossTenantWriteException('The membership belongs to another tenant.');
        }

        $code = $this->generateCode();

        $pairing = new DesktopPairingCode;
        $pairing->forceFill([
            'location_id' => $location->getKey(),
            'role' => $role,
            'name' => $name,
            'code_hash' => DesktopPairingCodeResolver::hash($code),
            'created_by_membership_id' => $createdBy?->getKey(),
            'expires_at' => now()->addMinutes((int) config('desktop.pairing_code_ttl')),
        ])->save();

        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    /**
     * @return array{DesktopDevice, string} the device (with tenant and location loaded) and its token
     *
     * @throws DesktopApiException
     */
    public function pair(string $code, ?string $appVersion): array
    {
        $pairing = $this->resolver->resolve($code) ?? throw DesktopApiException::invalidCode();
        $tenant = $pairing->tenant;

        $previous = $this->context->check() ? $this->context->tenant() : null;
        $this->context->set($tenant);

        try {
            return DB::transaction(function () use ($pairing, $appVersion, $tenant): array {
                // Re-read under a lock: two devices racing with one code.
                $locked = DesktopPairingCode::query()->whereKey($pairing->getKey())->lockForUpdate()->first();

                if ($locked === null || ! $locked->isUsable()) {
                    throw DesktopApiException::invalidCode();
                }

                // Through the tenant scope: deleted branches are not found.
                $location = Location::query()->find($locked->location_id) ?? throw DesktopApiException::invalidCode();

                try {
                    $this->gate->ensureCanPairDevice($tenant, $locked->role, $location, redeeming: true);
                } catch (DevicePairingRefusedException $exception) {
                    throw $exception->reason === 'device_limit'
                        ? DesktopApiException::deviceLimit($exception->role, (int) $exception->limit)
                        : DesktopApiException::featureUnavailable();
                }

                $token = DesktopDeviceResolver::TOKEN_PREFIX.Str::random(DesktopDeviceResolver::TOKEN_LENGTH);

                $device = new DesktopDevice;
                $device->forceFill([
                    'location_id' => $location->getKey(),
                    'name' => $locked->name,
                    'role' => $locked->role,
                    'token_hash' => DesktopDeviceResolver::hash($token),
                    'paired_by_membership_id' => $locked->created_by_membership_id,
                    'app_version' => $appVersion,
                    'last_seen_at' => now(),
                ])->save();

                $locked->forceFill(['used_at' => now(), 'desktop_device_id' => $device->getKey()])->save();

                $device->setRelation('tenant', $tenant);
                $device->setRelation('location', $location);

                return [$device, $token];
            });
        } finally {
            $previous === null ? $this->context->clear() : $this->context->set($previous);
        }
    }

    private function generateCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < DesktopPairingCodeResolver::LENGTH; $i++) {
                $code .= QrCode::ALPHABET[random_int(0, 31)];
            }
            // Global uniqueness of the hash: a plain table query, not a scope bypass.
        } while (DB::table('desktop_pairing_codes')->where('code_hash', DesktopPairingCodeResolver::hash($code))->exists());

        return $code;
    }

    /**
     * @throws ValidationException
     */
    private function name(mixed $value): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');

        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw ValidationException::withMessages(['name' => __('desktop.errors.name', ['max' => self::MAX_NAME_LENGTH])]);
        }

        return $name;
    }

    /**
     * @throws ValidationException
     */
    private function assertUsableLocation(Location $location): void
    {
        if ((int) $location->tenant_id !== $this->context->id()) {
            throw new CrossTenantWriteException('The location belongs to another tenant.');
        }

        if ($location->trashed()) {
            throw ValidationException::withMessages(['location_id' => __('panels.app.qr_codes.errors.location_deleted')]);
        }
    }
}
