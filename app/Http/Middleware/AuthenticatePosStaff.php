<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\DesktopDeviceRole;
use App\Enums\PosStaffRole;
use App\Exceptions\DesktopApiException;
use App\Models\DesktopDevice;
use App\Models\PosStaffSession;
use App\Services\Pos\PosStaffSessionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Management writes of Menitra Desktop (docs/architecture/desktop-api.md
 * § Management writes). Runs after AuthenticateDesktopDevice: the device
 * must be a till (`pos`) and the X-Staff-Token header must name a usable
 * session of this device whose staff member is a manager.
 *
 * The session is available as $request->attributes->get(PosStaffSession::class).
 */
class AuthenticatePosStaff
{
    public const string HEADER = 'X-Staff-Token';

    public function __construct(private readonly PosStaffSessionService $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $device = $request->attributes->get(DesktopDevice::class);

        if (! $device instanceof DesktopDevice) {
            throw DesktopApiException::unauthenticated();
        }

        if ($device->role !== DesktopDeviceRole::Pos) {
            throw DesktopApiException::deviceForbidden();
        }

        $session = $this->sessions->resolve($device, (string) $request->header(self::HEADER, ''))
            ?? throw DesktopApiException::staffUnauthenticated();

        if ($session->staff->role !== PosStaffRole::Manager) {
            throw DesktopApiException::staffForbidden();
        }

        $request->attributes->set(PosStaffSession::class, $session);

        return $next($request);
    }
}
