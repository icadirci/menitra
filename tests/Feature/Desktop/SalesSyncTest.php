<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Enums\PosCheckStatus;
use App\Enums\StaffNotificationType;
use App\Jobs\SendStaffPush;
use App\Models\Location;
use App\Models\LocationTable;
use App\Models\PosCheck;
use App\Models\PosKitchenTicket;
use App\Models\PosOperation;
use App\Models\PosStaff;
use App\Models\StaffNotification;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\WaiterCall;
use App\Services\Locations\LocationTableService;
use App\Services\Notifications\StaffNotificationService;
use App\Services\Pos\LocationPosSettingsService;
use App\Services\Subscription\FeatureGate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Desktop\Concerns\PairsDesktopDevices;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Sales sync, phases D5/D6 and notifications N6 (docs/architecture/desktop-api.md
 * § Sales): POST /operations, GET /feed, "order ready" and its reminders.
 */
class SalesSyncTest extends TestCase
{
    use BuildsMenus, PairsDesktopDevices, RefreshDatabase;

    private const string BASE = 'http://localhost/api/desktop/v1';

    private Tenant $tenant;

    private Location $moda;

    private LocationTable $table;

    private string $phone;

    private string $kitchen;

    private PosStaff $waiter;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->tenant = $this->subscribedTenant('konak', ['desktop_pos' => 1, 'max_tables' => 10, 'waiter_call' => 1]);
        $this->moda = $this->location($this->tenant, 'moda', true);
        $this->table = $this->inTenant($this->tenant, fn (): LocationTable => app(LocationTableService::class)->create($this->moda, ['name' => 'Masa 5']));
        $this->phone = $this->pairDevice($this->tenant, $this->moda, DesktopDeviceRole::Waiter);
        $this->kitchen = $this->pairDevice($this->tenant, $this->moda, DesktopDeviceRole::Kitchen);
        $this->waiter = $this->posStaff($this->tenant, ['name' => 'Can', 'role' => 'waiter', 'location_id' => $this->moda->getKey()]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function op(string $type, array $payload, ?string $staff = null): array
    {
        return ['id' => (string) Str::ulid(), 'type' => $type, 'at' => now()->toIso8601String(), 'staff_id' => $staff ?? $this->waiter->public_id, 'payload' => $payload];
    }

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    private function upload(array $ops, ?string $device = null): TestResponse
    {
        return $this->postJson(self::BASE.'/operations', ['operations' => $ops], ['Authorization' => 'Bearer '.($device ?? $this->phone)]);
    }

    private function feed(?int $after = null, ?string $device = null): TestResponse
    {
        return $this->getJson(self::BASE.'/feed'.($after === null ? '' : '?after='.$after), ['Authorization' => 'Bearer '.($device ?? $this->kitchen)]);
    }

    /**
     * A check with one line of 2 sent to the kitchen.
     *
     * @return array{check: string, line: string, ticket: string}
     */
    private function order(): array
    {
        $ids = ['check' => (string) Str::ulid(), 'line' => (string) Str::ulid(), 'ticket' => (string) Str::ulid()];

        $this->upload([
            $this->op('check.open', ['check_id' => $ids['check'], 'table_id' => (string) $this->table->getKey(), 'local_no' => 7, 'service_percent' => 0]),
            $this->op('line.add', ['check_id' => $ids['check'], 'line_id' => $ids['line'], 'item_id' => null, 'name' => 'Köfte', 'unit_price' => 25000, 'qty' => 2, 'vat_rate' => 10, 'note' => 'az pişmiş', 'station' => 'grill']),
            $this->op('kitchen.send', ['check_id' => $ids['check'], 'ticket_id' => $ids['ticket'], 'items' => [['line_id' => $ids['line'], 'qty' => 2]]]),
        ])->assertOk()->assertJsonPath('results.*.status', ['applied', 'applied', 'applied']);

        return $ids;
    }

    public function test_an_order_from_a_phone_reaches_the_kitchen_feed(): void
    {
        $ids = $this->order();

        $check = $this->feed()->assertOk()->assertJsonPath('last_seq', 3)->json('checks.0');

        $this->assertSame($ids['check'], $check['id']);
        $this->assertSame(1, $check['number']);
        $this->assertSame((int) $this->table->getKey(), $check['table_id']);
        $this->assertSame($this->waiter->public_id, $check['waiter_id']);
        $this->assertSame(50000, $check['total']);
        $this->assertSame(2, $check['lines'][0]['sent_qty']);
        $this->assertSame('new', $check['tickets'][0]['status']);
        $this->assertSame(['line_id' => $ids['line'], 'qty' => 2, 'name' => 'Köfte', 'note' => 'az pişmiş', 'station' => 'grill'], $check['tickets'][0]['items'][0]);

        $this->feed(3)->assertOk()->assertJsonPath('checks', [])->assertJsonPath('last_seq', 3);
    }

    public function test_uploads_are_idempotent(): void
    {
        $open = $this->op('check.open', ['check_id' => (string) Str::ulid(), 'table_id' => $this->table->getKey()]);

        $this->upload([$open])->assertOk()->assertJsonPath('results.0.status', 'applied');
        $this->upload([$open])->assertOk()->assertJsonPath('results.0.status', 'applied')->assertJsonPath('last_seq', 1);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(1, PosCheck::query()->count());
            $this->assertSame(1, PosOperation::query()->count());
        });
    }

    public function test_a_rejected_operation_changes_nothing_and_the_rest_goes_on(): void
    {
        $check = (string) Str::ulid();

        $this->upload([
            $this->op('line.add', ['check_id' => (string) Str::ulid(), 'line_id' => (string) Str::ulid(), 'name' => 'Çay', 'unit_price' => 1000, 'qty' => 1, 'vat_rate' => 10]),
            $this->op('check.open', ['check_id' => $check, 'table_id' => 999999]),
            $this->op('check.open', ['check_id' => $check, 'table_id' => $this->table->getKey()]),
            $this->op('line.add', ['check_id' => $check, 'line_id' => (string) Str::ulid(), 'name' => 'Çay', 'unit_price' => -5, 'qty' => 1, 'vat_rate' => 10]),
        ])->assertOk()
            ->assertJsonPath('results.*.status', ['rejected', 'rejected', 'applied', 'rejected'])
            ->assertJsonPath('results.*.error', ['check_unknown', 'table_unknown', null, 'invalid'])
            ->assertJsonPath('last_seq', 1);
    }

    public function test_kitchen_marks_ready_and_the_waiter_is_notified_then_served(): void
    {
        $ids = $this->order();
        $session = $this->staffToken($this->phone, $this->waiter);
        $this->assertNotEmpty($session);

        $this->upload([$this->op('ticket.status', ['ticket_id' => $ids['ticket'], 'status' => 'prep'], '')], $this->kitchen)->assertJsonPath('results.0.status', 'applied');
        $this->upload([$this->op('ticket.status', ['ticket_id' => $ids['ticket'], 'status' => 'ready'], '')], $this->kitchen)->assertJsonPath('results.0.status', 'applied');

        $this->inTenant($this->tenant, function (): void {
            $notification = StaffNotification::query()->sole();
            $this->assertSame(StaffNotificationType::OrderReady, $notification->type);
            $this->assertSame($this->waiter->getKey(), $notification->pos_staff_id);
            $this->assertFalse($notification->notify_managers);
        });
        Queue::assertPushed(SendStaffPush::class);

        $poll = $this->getJson(self::BASE.'/notifications?after=0', ['Authorization' => 'Bearer '.$this->phone])->assertOk();
        $poll->assertJsonPath('notifications.0.type', 'order_ready')->assertJsonPath('notifications.0.ticket.id', $ids['ticket'])->assertJsonPath('notifications.0.ticket.check_id', $ids['check']);

        // The waiter delivers it from the phone.
        $this->upload([$this->op('ticket.served', ['ticket_id' => $ids['ticket']])])->assertJsonPath('results.0.status', 'applied');
        $this->feed(4)->assertJsonPath('checks.0.tickets.0.status', 'done');
    }

    public function test_a_kitchen_display_only_changes_tickets(): void
    {
        $this->upload([$this->op('check.open', ['check_id' => (string) Str::ulid(), 'table_id' => $this->table->getKey()])], $this->kitchen)
            ->assertOk()
            ->assertJsonPath('results.0.error', 'device_forbidden');
    }

    public function test_ready_tickets_are_reminded_three_times(): void
    {
        $ids = $this->order();
        $this->upload([$this->op('ticket.status', ['ticket_id' => $ids['ticket'], 'status' => 'ready'], '')], $this->kitchen);

        $count = fn (): int => $this->inTenant($this->tenant, fn (): int => StaffNotification::query()->count());
        $this->assertSame(1, $count());

        $this->feed(0)->assertOk();
        $this->assertSame(1, $count(), 'not yet due');

        for ($i = 1; $i <= 4; $i++) {
            $this->travel(StaffNotificationService::READY_REMINDER_MINUTES)->minutes();
            $this->feed(0)->assertOk();
            $this->feed(0)->assertOk();
        }

        $this->assertSame(1 + StaffNotificationService::READY_REMINDERS, $count());
    }

    public function test_a_waiter_call_goes_to_the_waiter_of_the_open_check(): void
    {
        $this->order();
        $this->staffToken($this->phone, $this->waiter);

        $notification = $this->inTenant($this->tenant, function (): StaffNotification {
            $call = new WaiterCall;
            $call->forceFill(['location_id' => $this->moda->getKey(), 'location_table_id' => $this->table->getKey(), 'reason' => 'waiter'])->save();

            return app(StaffNotificationService::class)->notifyWaiterCall($call);
        });

        $this->assertSame($this->waiter->getKey(), $notification->pos_staff_id);
    }

    public function test_payments_close_and_the_phone_is_stored_encrypted(): void
    {
        $check = (string) Str::ulid();

        $this->upload([
            $this->op('check.open', ['check_id' => $check, 'kind' => 'delivery', 'customer' => 'Ali', 'phone' => '05321234567']),
            $this->op('line.add', ['check_id' => $check, 'line_id' => (string) Str::ulid(), 'name' => 'Pide', 'unit_price' => 20000, 'qty' => 1, 'vat_rate' => 10]),
            $this->op('payment.add', ['check_id' => $check, 'payment_id' => (string) Str::ulid(), 'method' => 'cash', 'amount' => 20000, 'tendered' => 25000]),
            $this->op('check.close', ['check_id' => $check]),
            $this->op('line.add', ['check_id' => $check, 'line_id' => (string) Str::ulid(), 'name' => 'Ayran', 'unit_price' => 3000, 'qty' => 1, 'vat_rate' => 10]),
        ])->assertJsonPath('results.*.status', ['applied', 'applied', 'applied', 'applied', 'rejected'])->assertJsonPath('results.4.error', 'check_closed');

        $this->feed()->assertJsonPath('checks.0.status', 'paid')->assertJsonPath('checks.0.phone', '05321234567');

        $raw = DB::table('pos_checks')->value('customer_phone');
        $this->assertStringNotContainsString('0532', (string) $raw);
        $this->assertStringNotContainsString('0532', (string) DB::table('pos_operations')->where('type', 'check.open')->value('payload'));
    }

    public function test_another_tenant_never_reaches_a_check(): void
    {
        $other = $this->subscribedTenant('baska', ['desktop_pos' => 1]);
        $otherBranch = $this->location($other, 'merkez', true);
        $ids = $this->order();
        $otherDevice = $this->pairDevice($other, $otherBranch, DesktopDeviceRole::Waiter);

        $this->upload([$this->op('line.add', ['check_id' => $ids['check'], 'line_id' => (string) Str::ulid(), 'name' => 'X', 'unit_price' => 1, 'qty' => 1, 'vat_rate' => 10], null)], $otherDevice)
            ->assertJsonPath('results.0.error', 'check_unknown');
        $this->getJson(self::BASE.'/feed', ['Authorization' => 'Bearer '.$otherDevice])->assertOk()->assertJsonPath('checks', []);
    }

    public function test_sales_are_accepted_without_the_desktop_plan(): void
    {
        $this->inTenant($this->tenant, fn () => Subscription::query()->update(['ended_at' => now()]));
        app(FeatureGate::class)->flush();
        $this->getJson(self::BASE.'/catalog', ['Authorization' => 'Bearer '.$this->phone])->assertForbidden();

        $this->upload([$this->op('check.open', ['check_id' => (string) Str::ulid(), 'table_id' => $this->table->getKey()])])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'applied');
    }

    public function test_moving_and_merging_checks(): void
    {
        $a = $this->order();
        $second = $this->inTenant($this->tenant, fn (): LocationTable => app(LocationTableService::class)->create($this->moda, ['name' => 'Masa 6']));
        $b = (string) Str::ulid();

        $this->upload([
            $this->op('check.open', ['check_id' => $b, 'table_id' => $this->table->getKey()]),
            $this->op('check.move', ['check_id' => $b, 'table_id' => $second->getKey()]),
            $this->op('check.merge', ['into_check_id' => $b, 'from_check_id' => $a['check']]),
        ])->assertJsonPath('results.*.status', ['applied', 'applied', 'applied']);

        $this->inTenant($this->tenant, function () use ($a, $b, $second): void {
            $into = PosCheck::query()->where('public_id', $b)->sole();
            $this->assertSame((int) $second->getKey(), (int) $into->location_table_id);
            $this->assertSame(50000, $into->total);
            $this->assertSame($into->getKey(), PosKitchenTicket::query()->where('public_id', $a['ticket'])->value('pos_check_id'));
            $this->assertSame(PosCheckStatus::Cancelled, PosCheck::query()->where('public_id', $a['check'])->sole()->status);
        });
    }

    public function test_a_payment_can_be_taken_back_and_the_kind_changed(): void
    {
        $check = (string) Str::ulid();
        $payment = (string) Str::ulid();

        $this->upload([
            $this->op('check.open', ['check_id' => $check, 'kind' => 'take', 'customer' => 'Ali']),
            $this->op('payment.add', ['check_id' => $check, 'payment_id' => $payment, 'method' => 'card', 'amount' => 1000]),
            $this->op('payment.remove', ['check_id' => $check, 'payment_id' => $payment]),
            $this->op('check.update', ['check_id' => $check, 'kind' => 'dine']),
            $this->op('check.update', ['check_id' => $check, 'kind' => 'delivery']),
        ])->assertJsonPath('results.*.status', ['applied', 'applied', 'applied', 'rejected', 'applied']);

        $this->feed()->assertJsonPath('checks.0.payments', [])->assertJsonPath('checks.0.kind', 'delivery');
    }

    public function test_check_numbers_start_again_each_day_at_the_branchs_hour(): void
    {
        $this->inTenant($this->tenant, fn () => app(LocationPosSettingsService::class)->save($this->moda, ['check_number_reset_hour' => 5]));
        $open = fn (): string => (string) $this->upload([$this->op('check.open', ['check_id' => (string) Str::ulid(), 'table_id' => $this->table->getKey()])])
            ->assertJsonPath('results.0.status', 'applied')->json('last_seq');
        $numbers = fn (): array => $this->inTenant($this->tenant, fn (): array => PosCheck::query()->orderBy('id')->get()
            ->map(fn (PosCheck $c): string => $c->number_day->toDateString().'#'.$c->number)->all());

        $this->travelTo(CarbonImmutable::parse('2026-12-07 22:00', 'Europe/Istanbul'));
        $open();
        $open();
        // 02:00 is still the evening's business day.
        $this->travelTo(CarbonImmutable::parse('2026-12-08 02:00', 'Europe/Istanbul'));
        $open();
        // After 05:00 a new day starts at 1.
        $this->travelTo(CarbonImmutable::parse('2026-12-08 05:30', 'Europe/Istanbul'));
        $open();

        $this->assertSame(['2026-12-07#1', '2026-12-07#2', '2026-12-07#3', '2026-12-08#1'], $numbers());
        $this->feed()->assertJsonPath('checks.3.number', 1)->assertJsonPath('checks.3.number_day', '2026-12-08');
    }

    public function test_the_reset_hour_is_validated(): void
    {
        $this->expectException(ValidationException::class);
        $this->inTenant($this->tenant, fn () => app(LocationPosSettingsService::class)->save($this->moda, ['check_number_reset_hour' => 24]));
    }
}
