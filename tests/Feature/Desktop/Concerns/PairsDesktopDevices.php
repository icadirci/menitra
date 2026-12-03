<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop\Concerns;

use App\Enums\DesktopDeviceRole;
use App\Models\Location;
use App\Models\PosStaff;
use App\Models\Tenant;
use App\Services\Desktop\DesktopPairingService;
use App\Services\Pos\PosStaffService;
use App\Services\Subscription\FeatureGate;

/**
 * Pairs devices and signs staff in through the real endpoints.
 * Needs BuildsMenus.
 */
trait PairsDesktopDevices
{
    protected function pairDevice(Tenant $tenant, Location $location, DesktopDeviceRole $role = DesktopDeviceRole::Pos): string
    {
        $code = $this->inTenant($tenant, fn (): string => app(DesktopPairingService::class)->createCode($location, $role, 'Kasa', null));
        app(FeatureGate::class)->flush();

        return $this->postJson('http://localhost/api/desktop/v1/pair', ['code' => $code])->assertCreated()->json('token');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function posStaff(Tenant $tenant, array $data, string $pin = '1234'): PosStaff
    {
        return $this->inTenant($tenant, fn (): PosStaff => app(PosStaffService::class)->create($data + ['role' => 'manager'], $pin));
    }

    protected function staffToken(string $deviceToken, PosStaff $staff, string $pin = '1234'): string
    {
        return $this->postJson('http://localhost/api/desktop/v1/staff-sessions', ['staff_id' => $staff->public_id, 'pin' => $pin], ['Authorization' => 'Bearer '.$deviceToken])
            ->assertCreated()
            ->json('token');
    }
}
