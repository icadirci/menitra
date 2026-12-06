<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\DesktopDeviceRole;
use App\Enums\StaffNotificationType;
use App\Models\Location;
use App\Models\LocationTable;
use App\Models\PosStaff;
use App\Models\PosStaffSession;
use App\Models\QrCode;
use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\WaiterCall;
use App\Services\Locations\LocationTableService;
use App\Services\Notifications\StaffNotificationService;
use App\Services\WaiterCalls\TableToken;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Desktop\Concerns\PairsDesktopDevices;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Staff notifications, phase N2 (docs/architecture/notifications.md):
 * creation from guest calls, GET /api/desktop/v1/notifications and pruning.
 */
class StaffNotificationsTest extends TestCase
{
    use BuildsMenus, PairsDesktopDevices, RefreshDatabase;

    private const string API = 'http://localhost/api/desktop/v1/notifications';

    private Tenant $tenant;

    private Location $moda;

    private LocationTable $table;

    private QrCode $code;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak', ['waiter_call' => 1, 'desktop_pos' => 1]);
        $this->tenant->forceFill(['waiter_calls_enabled' => true])->save();
        $this->moda = $this->location($this->tenant, 'moda', true);
        $this->menu($this->tenant, 'menu', [$this->moda]);

        $this->table = $this->inTenant($this->tenant, fn (): LocationTable => app(LocationTableService::class)->create($this->moda, ['name' => 'Masa 5']));
        $this->code = $this->inTenant($this->tenant, fn (): QrCode => $this->table->qrCode()->sole());
    }

    private function guestCall(string $reason = 'waiter'): TestResponse
    {
        return $this->postJson('http://localhost/m/konak/waiter-calls', ['token' => app(TableToken::class)->issue($this->code->code), 'reason' => $reason]);
    }

    private function poll(string $deviceToken, ?int $after = null): TestResponse
    {
        return $this->getJson(self::API.($after === null ? '' : '?after='.$after), ['Authorization' => 'Bearer '.$deviceToken]);
    }

    /**
     * @return list<int>
     */
    private function ids(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('notifications'), 'id');
    }

    private function notification(?PosStaff $staff = null, bool $managers = false, ?Location $location = null, int $minutes = 15): StaffNotification
    {
        return $this->inTenant($this->tenant, function () use ($staff, $managers, $location, $minutes): StaffNotification {
            $notification = new StaffNotification;
            $notification->forceFill([
                'location_id' => ($location ?? $this->moda)->id,
                'type' => StaffNotificationType::WaiterCall,
                'location_table_id' => $location === null ? $this->table->id : null,
                'pos_staff_id' => $staff?->id,
                'notify_managers' => $managers,
                'expires_at' => now()->addMinutes($minutes),
            ])->save();

            return $notification;
        });
    }

    public function test_a_guest_call_notifies_every_waiter_and_the_managers(): void
    {
        $this->guestCall('bill')->assertStatus(202);
        $this->guestCall('bill')->assertStatus(202); // repeat inside the window: no second notification

        $rows = $this->inTenant($this->tenant, fn () => StaffNotification::query()->get());

        $this->assertCount(1, $rows);
        $this->assertSame(StaffNotificationType::BillRequest, $rows[0]->type);
        $this->assertSame((int) $this->table->id, (int) $rows[0]->location_table_id);
        $this->assertNull($rows[0]->pos_staff_id);
        $this->assertTrue($rows[0]->notify_managers);
        $this->assertEqualsWithDelta(now()->addMinutes(15)->getTimestamp(), $rows[0]->expires_at->getTimestamp(), 5);
    }

    public function test_a_device_polls_from_the_last_sequence_without_a_backlog(): void
    {
        $device = $this->pairDevice($this->tenant, $this->moda, DesktopDeviceRole::Waiter);
        $old = $this->notification();

        $start = $this->poll($device)->assertOk()->assertExactJson(['last_seq' => (int) $old->id, 'notifications' => []]);

        $this->travel(1)->minute();
        $this->guestCall('waiter')->assertStatus(202);

        $response = $this->poll($device, $start->json('last_seq'))->assertOk();
        $new = $this->inTenant($this->tenant, fn () => StaffNotification::query()->latest('id')->firstOrFail());

        $response->assertJsonPath('last_seq', (int) $new->id)
            ->assertJsonPath('notifications.0', [
                'id' => (int) $new->id,
                'type' => 'waiter_call',
                'table' => ['id' => (int) $this->table->id, 'name' => 'Masa 5'],
                'staff_id' => null,
                'ticket' => null,
                'managers' => true,
                'created_at' => $new->created_at->toIso8601String(),
                'expires_at' => $new->expires_at->toIso8601String(),
            ])
            ->assertJsonCount(1, 'notifications');
    }

    public function test_recent_rows_are_sent_again_for_late_commits_and_expired_ones_never(): void
    {
        $device = $this->pairDevice($this->tenant, $this->moda, DesktopDeviceRole::Waiter);
        $recent = $this->notification();

        // Already past it, but it is only seconds old: sent again (the device drops duplicates).
        $this->assertSame([(int) $recent->id], $this->ids($this->poll($device, (int) $recent->id)));

        $this->travel(StaffNotificationService::LATE_COMMIT_SECONDS + 1)->seconds();
        $this->assertSame([], $this->ids($this->poll($device, (int) $recent->id)));

        $this->travel(15)->minutes();
        $this->assertSame([], $this->ids($this->poll($device, 0)));
    }

    public function test_targeted_notifications_reach_only_that_waiters_devices_and_managers(): void
    {
        $ali = $this->posStaff($this->tenant, ['name' => 'Ali', 'role' => 'waiter', 'location_id' => $this->moda->id]);
        $ayse = $this->posStaff($this->tenant, ['name' => 'Ayşe', 'role' => 'waiter', 'location_id' => $this->moda->id]);
        $mert = $this->posStaff($this->tenant, ['name' => 'Mert', 'role' => 'manager', 'location_id' => $this->moda->id]);

        $aliPhone = $this->pairDevice($this->tenant, $this->moda, DesktopDeviceRole::Waiter);
        $aysePhone = $this->pairDevice($this->tenant, $this->moda, DesktopDeviceRole::Waiter);
        $till = $this->pairDevice($this->tenant, $this->moda);
        $idle = $this->pairDevice($this->tenant, $this->moda, DesktopDeviceRole::Waiter);
        $this->staffToken($aliPhone, $ali);
        $this->staffToken($aysePhone, $ayse);
        $this->staffToken($till, $mert);

        $forAli = $this->notification($ali, managers: true);
        $forAliOnly = $this->notification($ali);
        $broadcast = $this->notification();

        $this->assertSame([(int) $forAli->id, (int) $forAliOnly->id, (int) $broadcast->id], $this->ids($this->poll($aliPhone, 0)));
        $this->assertSame([(int) $broadcast->id], $this->ids($this->poll($aysePhone, 0)));
        $this->assertSame([(int) $forAli->id, (int) $broadcast->id], $this->ids($this->poll($till, 0)));
        $this->assertSame([(int) $broadcast->id], $this->ids($this->poll($idle, 0)));

        // Ali signs out (session revoked): his notifications no longer reach that phone.
        $this->inTenant($this->tenant, fn () => PosStaffSession::query()->where('pos_staff_id', $ali->id)->update(['revoked_at' => now()]));
        $this->assertSame([(int) $broadcast->id], $this->ids($this->poll($aliPhone, 0)));
    }

    public function test_kitchen_displays_other_branches_and_other_tenants_get_nothing(): void
    {
        $kitchen = $this->pairDevice($this->tenant, $this->moda, DesktopDeviceRole::Kitchen);
        $this->poll($kitchen, 0)->assertForbidden()->assertJsonPath('error', 'device_forbidden');

        $cihangir = $this->location($this->tenant, 'cihangir');
        $otherBranch = $this->pairDevice($this->tenant, $cihangir, DesktopDeviceRole::Waiter);

        app(TenantContext::class)->clear(); // left over from the API requests above

        $other = $this->subscribedTenant('baska', ['desktop_pos' => 1]);
        $otherTenant = $this->pairDevice($other, $this->location($other, 'merkez', true), DesktopDeviceRole::Waiter);

        $this->notification();

        $this->assertSame([], $this->ids($this->poll($otherBranch, 0)));
        $this->assertSame([], $this->ids($this->poll($otherTenant, 0)));
        $this->poll($otherTenant)->assertJsonPath('last_seq', 0);
    }

    public function test_after_must_be_a_sequence_number(): void
    {
        $device = $this->pairDevice($this->tenant, $this->moda, DesktopDeviceRole::Waiter);

        foreach (['-1', 'abc', '1.5'] as $after) {
            $this->getJson(self::API.'?after='.$after, ['Authorization' => 'Bearer '.$device])->assertStatus(422);
        }

        $this->getJson(self::API.'?after=0')->assertUnauthorized();
    }

    public function test_pruning_removes_old_calls_and_notifications_of_every_tenant(): void
    {
        $this->guestCall()->assertStatus(202);
        $this->travel(3)->days();
        $this->guestCall('bill')->assertStatus(202);

        $this->artisan('notifications:prune')->assertSuccessful();

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(2, WaiterCall::query()->count());
            $this->assertSame(['bill_request'], StaffNotification::query()->pluck('type')->map->value->all());
        });

        $this->travel(91)->days();
        $this->artisan('notifications:prune')->assertSuccessful();

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(0, WaiterCall::query()->count());
            $this->assertSame(0, StaffNotification::query()->count());
        });
    }
}

