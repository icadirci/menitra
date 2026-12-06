<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Exceptions\DesktopApiException;
use App\Models\DesktopDevice;
use App\Models\PosStaff;
use App\Models\PosStaffSession;
use App\Support\PosPin;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * PIN sign-in of POS staff on a paired device (docs/architecture/desktop-api.md
 * § Staff sessions). Runs inside the device's tenant context, set by
 * AuthenticateDesktopDevice, so every lookup goes through the tenant scope.
 *
 * Wrong PINs are counted per staff member (not per device): after
 * desktop.pin_attempts the member is locked for desktop.pin_lock_seconds.
 * A session ends when it expires, on sign-out, on the next sign-in on the
 * same device, on a PIN change or deactivation, and with its device or
 * staff row.
 */
final class PosStaffSessionService
{
    public const string TOKEN_PREFIX = 'mst_';

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @return array{PosStaffSession, string} the session and its plain token (shown once)
     *
     * @throws DesktopApiException
     */
    public function start(DesktopDevice $device, mixed $staffId, #[SensitiveParameter] mixed $pin): array
    {
        $this->assertCurrentTenant($device);

        $staff = is_string($staffId) && $staffId !== ''
            ? PosStaff::query()->forLocation($device->location)->where('public_id', $staffId)->where('is_active', true)->first()
            : null;

        // Unknown, inactive or another branch's staff: the same answer as a wrong PIN.
        if ($staff === null) {
            throw DesktopApiException::invalidPin();
        }

        $key = $this->limiterKey($staff);

        if (RateLimiter::tooManyAttempts($key, (int) config('desktop.pin_attempts'))) {
            throw DesktopApiException::pinLocked(max(1, RateLimiter::availableIn($key)));
        }

        if (! is_string($pin) || ! PosPin::verify($pin, $staff->pin_hash, $staff->pin_salt, $staff->pin_iterations)) {
            RateLimiter::hit($key, (int) config('desktop.pin_lock_seconds'));

            throw DesktopApiException::invalidPin();
        }

        RateLimiter::clear($key);

        // One person at a time per device: a new sign-in ends the device's
        // other sessions, so notifications for the previous person stop
        // reaching it (docs/architecture/notifications.md § Who is on which device).
        PosStaffSession::query()
            ->where('desktop_device_id', $device->getKey())
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->update(['revoked_at' => now()]);

        $token = self::TOKEN_PREFIX.Str::random(48);
        $session = new PosStaffSession;
        $session->forceFill([
            'desktop_device_id' => $device->getKey(),
            'pos_staff_id' => $staff->getKey(),
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHours((int) config('desktop.staff_session_hours')),
        ])->save();

        return [$session->setRelation('staff', $staff), $token];
    }

    /**
     * The usable session of this device for a plain token, with its staff
     * member (active, still working at the device's branch), or null.
     */
    public function resolve(DesktopDevice $device, string $token): ?PosStaffSession
    {
        if (! str_starts_with($token, self::TOKEN_PREFIX) || strlen($token) > 128) {
            return null;
        }

        $session = PosStaffSession::query()
            ->where('token_hash', hash('sha256', $token))
            ->where('desktop_device_id', $device->getKey())
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();

        if ($session === null) {
            return null;
        }

        $staff = PosStaff::query()->forLocation($device->location)->whereKey($session->pos_staff_id)->where('is_active', true)->first();

        return $staff === null ? null : $session->setRelation('staff', $staff);
    }

    public function end(PosStaffSession $session): void
    {
        if ((int) $session->tenant_id !== $this->context->id()) {
            return;
        }

        $session->forceFill(['revoked_at' => now()])->save();
    }

    /**
     * Ends every open session of a staff member (PIN changed, deactivated).
     */
    public function endAllFor(PosStaff $staff): void
    {
        PosStaffSession::query()
            ->where('pos_staff_id', $staff->getKey())
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    private function limiterKey(PosStaff $staff): string
    {
        return 'desktop-pin|'.$staff->tenant_id.'|'.$staff->getKey();
    }

    private function assertCurrentTenant(DesktopDevice $device): void
    {
        if ((int) $device->tenant_id !== $this->context->id()) {
            throw DesktopApiException::unauthenticated();
        }
    }
}
