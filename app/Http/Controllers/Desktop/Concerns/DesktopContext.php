<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop\Concerns;

use App\Models\DesktopDevice;
use App\Models\Location;
use App\Models\PosStaff;
use App\Models\PosStaffSession;
use Illuminate\Http\Request;

/**
 * The device, branch and signed-in staff member that the desktop middleware
 * (AuthenticateDesktopDevice, AuthenticatePosStaff) put on the request.
 */
trait DesktopContext
{
    protected function device(Request $request): DesktopDevice
    {
        return $request->attributes->get(DesktopDevice::class);
    }

    protected function location(Request $request): Location
    {
        return $this->device($request)->location;
    }

    protected function staff(Request $request): PosStaff
    {
        /** @var PosStaffSession $session */
        $session = $request->attributes->get(PosStaffSession::class);

        return $session->staff;
    }
}
