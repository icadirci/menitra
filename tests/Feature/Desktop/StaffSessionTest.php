<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Models\DesktopDevice;
use App\Models\Location;
use App\Models\PosStaff;
use App\Models\PosStaffSession;
use App\Models\Tenant;
use App\Services\Desktop\DesktopDeviceService;
use App\Services\Pos\PosStaffService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Desktop\Concerns\PairsDesktopDevices;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * POST / DELETE /api/desktop/v1/staff-sessions and AuthenticatePosStaff
 * (docs/desktop-plan.md § Faz D4).
 */
class StaffSessionTest extends TestCase
{
    use BuildsMenus, PairsDesktopDevices, RefreshDatabase;

    private const string BASE = 'http://localhost/api/desktop/v1';

    private Tenant $tenant;

    private Location $moda;

    private string $device;

    private PosStaff $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak', ['desktop_pos' => 1]);
        $this->moda = $this->location($this->tenant, 'moda', true);
        $this->device = $this->pairDevice($this->tenant, $this->moda);
        $this->manager = $this->posStaff($this->tenant, ['name' => 'Ayşe', 'location_id' => $this->moda->getKey()]);
    }

    private function signIn(PosStaff $staff, string $pin, ?string $device = null): TestResponse
    {
        return $this->postJson(self::BASE.'/staff-sessions', ['staff_id' => $staff->public_id, 'pin' => $pin], ['Authorization' => 'Bearer '.($device ?? $this->device)]);
    }

    private function write(string $staffToken, ?string $device = null): TestResponse
    {
        return $this->postJson(self::BASE.'/areas', ['name' => 'Bahçe'], ['Authorization' => 'Bearer '.($device ?? $this->device), 'X-Staff-Token' => $staffToken]);
    }

    public function test_a_correct_pin_gives_a_hashed_staff_token(): void
    {
        $response = $this->signIn($this->manager, '1234')->assertCreated()->assertJsonPath('staff.role', 'manager');
        $token = $response->json('token');

        $this->assertStringStartsWith('mst_', $token);
        $this->inTenant($this->tenant, function () use ($token): void {
            $session = PosStaffSession::query()->sole();
            $this->assertSame(hash('sha256', $token), $session->token_hash);
            $this->assertTrue($session->expires_at->between(now()->addHours(7), now()->addHours(9)));
        });

        $this->write($token)->assertCreated();
    }

    public function test_wrong_pins_lock_the_staff_member(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->signIn($this->manager, '0000')->assertUnprocessable()->assertJsonPath('error', 'invalid_pin');
        }

        $this->signIn($this->manager, '1234')->assertStatus(429)->assertJsonPath('error', 'pin_locked');

        RateLimiter::clear('desktop-pin|'.$this->tenant->getKey().'|'.$this->manager->getKey());
        $this->signIn($this->manager, '1234')->assertCreated();
    }

    public function test_unknown_inactive_and_other_branch_staff_get_the_same_answer(): void
    {
        $other = $this->location($this->tenant, 'cihangir');
        $elsewhere = $this->posStaff($this->tenant, ['name' => 'Başka', 'location_id' => $other->getKey()]);
        $inactive = $this->posStaff($this->tenant, ['name' => 'Ayrıldı', 'location_id' => $this->moda->getKey()]);
        $this->inTenant($this->tenant, fn () => app(PosStaffService::class)->update($inactive, ['is_active' => false]));

        $this->signIn($elsewhere, '1234')->assertUnprocessable()->assertJsonPath('error', 'invalid_pin');
        $this->signIn($inactive, '1234')->assertUnprocessable()->assertJsonPath('error', 'invalid_pin');
        $this->postJson(self::BASE.'/staff-sessions', ['staff_id' => '01JUNKNOWN', 'pin' => '1234'], ['Authorization' => 'Bearer '.$this->device])
            ->assertUnprocessable()->assertJsonPath('error', 'invalid_pin');
    }

    public function test_writes_need_a_manager_on_a_till_device(): void
    {
        $this->write('mst_nonsense')->assertUnauthorized()->assertJsonPath('error', 'staff_unauthenticated');
        $this->postJson(self::BASE.'/areas', ['name' => 'Bahçe'], ['Authorization' => 'Bearer '.$this->device])->assertUnauthorized();

        $waiter = $this->posStaff($this->tenant, ['name' => 'Mehmet', 'role' => 'waiter', 'location_id' => $this->moda->getKey()], '5678');
        $this->write($this->staffToken($this->device, $waiter, '5678'))->assertForbidden()->assertJsonPath('error', 'staff_forbidden');

        $kitchen = $this->pairDevice($this->tenant, $this->moda, DesktopDeviceRole::Kitchen);
        $token = $this->staffToken($kitchen, $this->manager);
        $this->write($token, $kitchen)->assertForbidden()->assertJsonPath('error', 'device_forbidden');
    }

    public function test_a_token_works_only_on_its_own_device(): void
    {
        $token = $this->staffToken($this->device, $this->manager);
        $second = $this->pairDevice($this->tenant, $this->moda);

        $this->write($token, $second)->assertUnauthorized();
        $this->write($token)->assertCreated();
    }

    public function test_a_new_sign_in_ends_the_other_sessions_of_the_device_only(): void
    {
        $waiter = $this->posStaff($this->tenant, ['name' => 'Mehmet', 'role' => 'waiter', 'location_id' => $this->moda->getKey()], '5678');
        $second = $this->pairDevice($this->tenant, $this->moda);

        $first = $this->staffToken($this->device, $this->manager);
        $elsewhere = $this->staffToken($second, $this->manager);

        // The waiter takes over this device: the manager's session here ends
        // (notifications for the manager stop reaching it), not the one on the other device.
        $this->staffToken($this->device, $waiter, '5678');

        $this->write($first)->assertUnauthorized();
        $this->write($elsewhere, $second)->assertCreated();
        $this->inTenant($this->tenant, fn () => $this->assertSame(2, PosStaffSession::query()->whereNull('revoked_at')->count()));
    }

    public function test_sign_out_pin_change_and_deactivation_end_the_session(): void
    {
        $token = $this->staffToken($this->device, $this->manager);
        $this->deleteJson(self::BASE.'/staff-sessions', [], ['Authorization' => 'Bearer '.$this->device, 'X-Staff-Token' => $token])->assertNoContent();
        $this->write($token)->assertUnauthorized();

        $token = $this->staffToken($this->device, $this->manager);
        $this->inTenant($this->tenant, fn () => app(PosStaffService::class)->changePin($this->manager, '4321'));
        $this->write($token)->assertUnauthorized();

        $token = $this->staffToken($this->device, $this->manager, '4321');
        $this->inTenant($this->tenant, fn () => app(PosStaffService::class)->update($this->manager, ['is_active' => false]));
        $this->write($token)->assertUnauthorized();
    }

    public function test_an_expired_session_or_a_revoked_device_stops_writes(): void
    {
        $token = $this->staffToken($this->device, $this->manager);
        $this->travel(9)->hours();
        $this->write($token)->assertUnauthorized()->assertJsonPath('error', 'staff_unauthenticated');
        $this->travelBack();

        $token = $this->staffToken($this->device, $this->manager);
        $this->inTenant($this->tenant, fn () => app(DesktopDeviceService::class)->revoke(DesktopDevice::query()->sole()));
        $this->write($token)->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
    }

    public function test_every_branch_staff_can_sign_in_at_any_branch(): void
    {
        $owner = $this->posStaff($this->tenant, ['name' => 'Patron', 'location_id' => null], '9999');

        $this->write($this->staffToken($this->device, $owner, '9999'))->assertCreated();
    }
}
