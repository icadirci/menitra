<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Enums\DesktopDeviceRole;
use App\Enums\KitchenStation;
use App\Enums\KitchenTicketStatus;
use App\Enums\PosCheckKind;
use App\Enums\PosCheckStatus;
use App\Enums\PosPaymentMethod;
use App\Models\DesktopDevice;
use App\Models\LocationTable;
use App\Models\PosCheck;
use App\Models\PosCheckLine;
use App\Models\PosCheckVoid;
use App\Models\PosKitchenTicket;
use App\Models\PosKitchenTicketItem;
use App\Models\PosLocationSync;
use App\Models\PosOperation;
use App\Models\PosPayment;
use App\Models\PosStaff;
use App\Services\Notifications\StaffNotificationService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Applies uploaded sales operations of one device (docs/architecture/desktop-api.md
 * § Sales, phase D5). Runs in the device's tenant context; every record is
 * looked up through the tenant scope and the device's branch.
 *
 * - The branch's sync row is locked for the whole upload, so operations of a
 *   branch are applied one upload at a time and sequence numbers commit in
 *   order (the feed never skips one).
 * - Idempotent: an operation id already stored answers its earlier result.
 * - Each operation runs in a savepoint: a rejected one changes nothing and is
 *   recorded with an error code; the rest of the batch goes on. Sales data is
 *   never refused for plan reasons.
 * - Every applied operation gets the next sequence number, which also becomes
 *   the `seq` of each check it touched (the feed sends changed checks).
 */
final class PosOperationService
{
    public const int MAX_BATCH = 200;

    public const array TYPES = [
        'check.open', 'check.update', 'check.move', 'check.merge', 'check.cancel', 'check.close',
        'line.add', 'line.update', 'line.remove', 'line.void',
        'payment.add', 'payment.remove',
        'kitchen.send', 'ticket.status', 'ticket.served',
    ];

    /** A kitchen display only changes ticket states. */
    private const array KITCHEN_TYPES = ['ticket.status', 'ticket.served'];

    /** Client clocks may be off; a time further ahead than this becomes "now". */
    private const int CLOCK_SKEW_SECONDS = 300;

    /** @var array<string, PosStaff|null> */
    private array $staff = [];

    /** @var array<int, PosCheck> checks touched by the current operation */
    private array $touched = [];

    /** @var list<PosKitchenTicket> tickets that became ready in the current operation */
    private array $readyTickets = [];

    public function __construct(
        private readonly StaffNotificationService $notifications,
        private readonly LocationPosSettingsService $settings,
    ) {}

    /**
     * @param  list<array{id: string, type: string, at: string, staff_id?: string|null, payload: array<string, mixed>}>  $operations
     * @return array{results: list<array<string, mixed>>, last_seq: int}
     */
    public function upload(DesktopDevice $device, array $operations): array
    {
        $this->staff = [];

        return DB::transaction(function () use ($device, $operations): array {
            $sync = $this->lockSync((int) $device->location_id);
            $results = [];

            foreach ($operations as $operation) {
                $results[] = $this->one($device, $sync, $operation);
            }

            $sync->save();

            return ['results' => $results, 'last_seq' => (int) $sync->seq];
        });
    }

    /**
     * @param  array{id: string, type: string, at: string, staff_id?: string|null, payload: array<string, mixed>}  $operation
     * @return array<string, mixed>
     */
    private function one(DesktopDevice $device, PosLocationSync $sync, array $operation): array
    {
        $existing = PosOperation::query()->where('public_id', $operation['id'])->first();

        if ($existing !== null) {
            return ['id' => $operation['id'], 'status' => $existing->status, 'error' => $existing->error];
        }

        $staff = $this->staffMember($device, $operation['staff_id'] ?? null);
        $at = $this->time($operation['at']);
        $this->touched = [];
        $this->readyTickets = [];
        $error = null;

        try {
            DB::transaction(function () use ($device, $sync, $operation, $staff, $at): void {
                if ($device->role === DesktopDeviceRole::Kitchen && ! in_array($operation['type'], self::KITCHEN_TYPES, true)) {
                    throw new PosOperationRejected('device_forbidden');
                }

                $this->apply($device, $sync, $operation['type'], $operation['payload'], $staff, $at);
            });
        } catch (PosOperationRejected $rejected) {
            $error = $rejected->code_;
            $this->touched = [];
            $this->readyTickets = [];
        } catch (Throwable $e) {
            report($e);
            $error = 'server_error';
            $this->touched = [];
            $this->readyTickets = [];
        }

        $seq = null;

        if ($error === null) {
            $seq = ++$sync->seq;

            foreach ($this->touched as $check) {
                $check->seq = $seq;
                $check->total = $this->total($check);
                $check->save();
            }

            foreach ($this->readyTickets as $ticket) {
                $this->notifications->notifyOrderReady($ticket);
            }
        }

        $log = new PosOperation;
        $log->forceFill([
            'location_id' => $device->location_id,
            'public_id' => $operation['id'],
            'desktop_device_id' => $device->getKey(),
            'pos_staff_id' => $staff?->getKey(),
            'type' => $operation['type'],
            'payload' => $this->stored($operation['payload']),
            'occurred_at' => $at,
            'status' => $error === null ? 'applied' : 'rejected',
            'error' => $error,
            'seq' => $seq,
        ])->save();

        return ['id' => $operation['id'], 'status' => $log->status, 'error' => $error];
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function apply(DesktopDevice $device, PosLocationSync $sync, string $type, array $p, ?PosStaff $staff, CarbonImmutable $at): void
    {
        match ($type) {
            'check.open' => $this->checkOpen($device, $sync, $p, $staff, $at),
            'check.update' => $this->checkUpdate($device, $p),
            'check.move' => $this->checkMove($device, $p),
            'check.merge' => $this->checkMerge($device, $p, $at),
            'check.cancel' => $this->checkCancel($device, $p, $staff, $at),
            'check.close' => $this->checkClose($device, $p, $staff, $at),
            'line.add' => $this->lineAdd($device, $p, $staff, $at),
            'line.update' => $this->lineUpdate($device, $p),
            'line.remove' => $this->lineRemove($device, $p),
            'line.void' => $this->lineVoid($device, $p, $staff, $at),
            'payment.add' => $this->paymentAdd($device, $p, $staff, $at),
            'payment.remove' => $this->paymentRemove($device, $p),
            'kitchen.send' => $this->kitchenSend($device, $p, $staff, $at),
            'ticket.status' => $this->ticketStatus($device, $p, $at),
            'ticket.served' => $this->ticketStatus($device, $p + ['status' => KitchenTicketStatus::Done->value], $at),
            default => throw new PosOperationRejected('unknown_type'),
        };
    }

    // ----- checks -----

    /**
     * @param  array<string, mixed>  $p
     */
    private function checkOpen(DesktopDevice $device, PosLocationSync $sync, array $p, ?PosStaff $staff, CarbonImmutable $at): void
    {
        $p = $this->valid($p, [
            'check_id' => ['required', 'string', 'ulid'],
            'kind' => ['nullable', Rule::enum(PosCheckKind::class)],
            'table_id' => ['nullable'],
            'local_no' => ['nullable', 'integer', 'min:0', 'max:4000000000'],
            'guests' => ['nullable', 'integer', 'min:0', 'max:99'],
            'service_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'discount_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'customer' => ['nullable', 'string', 'max:200'],
            'phone' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:500'],
            'waiter_id' => ['nullable', 'string'],
        ]);

        if (PosCheck::query()->where('public_id', $p['check_id'])->exists()) {
            throw new PosOperationRejected('check_exists');
        }

        $kind = PosCheckKind::tryFrom((string) ($p['kind'] ?? '')) ?? PosCheckKind::Dine;
        $table = $this->table($device, $p['table_id'] ?? null);

        if ($kind === PosCheckKind::Dine && $table === null) {
            throw new PosOperationRejected('table_unknown');
        }

        $waiter = array_key_exists('waiter_id', $p) ? $this->staffMember($device, $p['waiter_id']) : $staff;

        // Numbers start at 1 each business day (the branch's reset hour). The
        // day is taken when the server receives the check, so a check
        // uploaded late still gets a number of the current day.
        $day = $this->settings->numberDay($device->location);
        if ($sync->number_day === null || $sync->number_day->lessThan($day)) {
            $sync->number_day = $day;
            $sync->next_check_number = 1;
        }

        $check = new PosCheck;
        $check->forceFill([
            'location_id' => $device->location_id,
            'public_id' => $p['check_id'],
            'number' => $sync->next_check_number++,
            'number_day' => $sync->number_day,
            'local_number' => $p['local_no'] ?? null,
            'kind' => $kind,
            'location_table_id' => $table?->getKey(),
            'status' => PosCheckStatus::Open,
            'guests' => (int) ($p['guests'] ?? 0),
            'waiter_pos_staff_id' => $waiter?->getKey(),
            'customer_name' => $this->text($p['customer'] ?? null),
            'customer_phone' => $this->text($p['phone'] ?? null),
            'note' => $this->text($p['note'] ?? null),
            'discount_percent' => (int) ($p['discount_percent'] ?? 0),
            'service_percent' => (int) ($p['service_percent'] ?? 0),
            'opened_at' => $at,
            'opened_by_pos_staff_id' => $staff?->getKey(),
        ])->save();

        $this->touch($check);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function checkUpdate(DesktopDevice $device, array $p): void
    {
        $p = $this->valid($p, [
            'check_id' => ['required', 'string'],
            'guests' => ['sometimes', 'integer', 'min:0', 'max:99'],
            'waiter_id' => ['sometimes', 'nullable', 'string'],
            'service_percent' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'discount_percent' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'customer' => ['sometimes', 'nullable', 'string', 'max:200'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'kind' => ['sometimes', Rule::enum(PosCheckKind::class)],
        ]);
        $check = $this->openCheck($device, $p['check_id']);

        if (array_key_exists('kind', $p)) {
            $check->kind = PosCheckKind::from($p['kind']);

            if ($check->kind === PosCheckKind::Dine && $check->location_table_id === null) {
                throw new PosOperationRejected('table_unknown');
            }
        }

        $map = ['guests' => 'guests', 'service_percent' => 'service_percent', 'discount_percent' => 'discount_percent'];
        foreach ($map as $key => $column) {
            if (array_key_exists($key, $p)) {
                $check->{$column} = (int) $p[$key];
            }
        }
        foreach (['customer' => 'customer_name', 'phone' => 'customer_phone', 'note' => 'note'] as $key => $column) {
            if (array_key_exists($key, $p)) {
                $check->{$column} = $this->text($p[$key]);
            }
        }
        if (array_key_exists('waiter_id', $p)) {
            $check->waiter_pos_staff_id = $this->staffMember($device, $p['waiter_id'])?->getKey();
        }

        $this->touch($check);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function checkMove(DesktopDevice $device, array $p): void
    {
        $p = $this->valid($p, ['check_id' => ['required', 'string'], 'table_id' => ['required']]);
        $check = $this->openCheck($device, $p['check_id']);
        $table = $this->table($device, $p['table_id']) ?? throw new PosOperationRejected('table_unknown');

        $check->location_table_id = $table->getKey();
        $this->touch($check);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function checkMerge(DesktopDevice $device, array $p, CarbonImmutable $at): void
    {
        $p = $this->valid($p, ['into_check_id' => ['required', 'string'], 'from_check_id' => ['required', 'string', 'different:into_check_id']]);
        $into = $this->openCheck($device, $p['into_check_id']);
        $from = $this->openCheck($device, $p['from_check_id']);

        foreach ([PosCheckLine::class, PosCheckVoid::class, PosPayment::class, PosKitchenTicket::class] as $model) {
            $model::query()->where('pos_check_id', $from->getKey())->update(['pos_check_id' => $into->getKey()]);
        }

        $into->guests = min(99, $into->guests + $from->guests);
        $from->forceFill(['status' => PosCheckStatus::Cancelled, 'closed_at' => $at, 'cancel_reason' => 'merged']);

        $this->touch($into);
        $this->touch($from);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function checkCancel(DesktopDevice $device, array $p, ?PosStaff $staff, CarbonImmutable $at): void
    {
        $p = $this->valid($p, ['check_id' => ['required', 'string'], 'reason' => ['nullable', 'string', 'max:120']]);
        $check = $this->openCheck($device, $p['check_id']);

        if ($check->payments()->exists()) {
            throw new PosOperationRejected('check_has_payments');
        }

        $check->forceFill([
            'status' => PosCheckStatus::Cancelled,
            'closed_at' => $at,
            'closed_by_pos_staff_id' => $staff?->getKey(),
            'cancel_reason' => $this->text($p['reason'] ?? null) ?? 'cancelled',
        ]);
        $this->touch($check);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function checkClose(DesktopDevice $device, array $p, ?PosStaff $staff, CarbonImmutable $at): void
    {
        $p = $this->valid($p, ['check_id' => ['required', 'string']]);
        $check = $this->openCheck($device, $p['check_id']);

        $check->forceFill(['status' => PosCheckStatus::Paid, 'closed_at' => $at, 'closed_by_pos_staff_id' => $staff?->getKey()]);
        $this->touch($check);
    }

    // ----- lines -----

    /**
     * @param  array<string, mixed>  $p
     */
    private function lineAdd(DesktopDevice $device, array $p, ?PosStaff $staff, CarbonImmutable $at): void
    {
        $p = $this->valid($p, [
            'check_id' => ['required', 'string'],
            'line_id' => ['required', 'string', 'ulid'],
            'item_id' => ['nullable', 'string', 'max:26'],
            'variant_id' => ['nullable', 'string', 'max:26'],
            'name' => ['required', 'string', 'max:200'],
            'option' => ['nullable', 'string', 'max:120'],
            'unit_price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'qty' => ['required', 'integer', 'min:1', 'max:999'],
            'vat_rate' => ['required', 'integer', 'min:0', 'max:100'],
            'note' => ['nullable', 'string', 'max:200'],
            'station' => ['nullable', Rule::enum(KitchenStation::class)],
        ]);
        $check = $this->openCheck($device, $p['check_id']);

        if (PosCheckLine::query()->where('public_id', $p['line_id'])->exists()) {
            throw new PosOperationRejected('line_exists');
        }

        $line = new PosCheckLine;
        $line->forceFill([
            'pos_check_id' => $check->getKey(),
            'public_id' => $p['line_id'],
            'item_public_id' => $p['item_id'] ?? null,
            'variant_public_id' => $p['variant_id'] ?? null,
            'name' => $p['name'],
            'option' => $this->text($p['option'] ?? null),
            'unit_price' => (int) $p['unit_price'],
            'qty' => (int) $p['qty'],
            'sent_qty' => 0,
            'note' => $this->text($p['note'] ?? null),
            'vat_rate' => (int) $p['vat_rate'],
            'station' => $p['station'] ?? KitchenStation::Hot->value,
            'added_by_pos_staff_id' => $staff?->getKey(),
            'added_at' => $at,
        ])->save();

        $this->touch($check);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function lineUpdate(DesktopDevice $device, array $p): void
    {
        $p = $this->valid($p, [
            'check_id' => ['required', 'string'],
            'line_id' => ['required', 'string'],
            'qty' => ['sometimes', 'integer', 'min:1', 'max:999'],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);
        [$check, $line] = $this->line($device, $p['check_id'], $p['line_id']);

        if (array_key_exists('qty', $p)) {
            // Quantities already in the kitchen are removed only with line.void.
            if ((int) $p['qty'] < $line->sent_qty) {
                throw new PosOperationRejected('line_sent');
            }
            $line->qty = (int) $p['qty'];
        }
        if (array_key_exists('note', $p)) {
            if ($line->sent_qty > 0) {
                throw new PosOperationRejected('line_sent');
            }
            $line->note = $this->text($p['note']);
        }

        $line->save();
        $this->touch($check);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function lineRemove(DesktopDevice $device, array $p): void
    {
        $p = $this->valid($p, ['check_id' => ['required', 'string'], 'line_id' => ['required', 'string']]);
        [$check, $line] = $this->line($device, $p['check_id'], $p['line_id']);

        if ($line->sent_qty > 0) {
            throw new PosOperationRejected('line_sent');
        }

        $line->delete();
        $this->touch($check);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function lineVoid(DesktopDevice $device, array $p, ?PosStaff $staff, CarbonImmutable $at): void
    {
        $p = $this->valid($p, [
            'check_id' => ['required', 'string'],
            'line_id' => ['required', 'string'],
            'qty' => ['required', 'integer', 'min:1', 'max:999'],
            'reason' => ['nullable', 'string', 'max:120'],
        ]);
        [$check, $line] = $this->line($device, $p['check_id'], $p['line_id']);
        $qty = min((int) $p['qty'], $line->qty);

        $void = new PosCheckVoid;
        $void->forceFill([
            'pos_check_id' => $check->getKey(),
            'line_public_id' => $line->public_id,
            'name' => $line->name,
            'qty' => $qty,
            'amount' => $qty * $line->unit_price,
            'reason' => $this->text($p['reason'] ?? null) ?? '-',
            'pos_staff_id' => $staff?->getKey(),
            'voided_at' => $at,
        ])->save();

        $line->qty -= $qty;
        $line->sent_qty = min($line->sent_qty, $line->qty);
        $line->qty === 0 ? $line->delete() : $line->save();

        $this->touch($check);
    }

    // ----- payments -----

    /**
     * @param  array<string, mixed>  $p
     */
    private function paymentAdd(DesktopDevice $device, array $p, ?PosStaff $staff, CarbonImmutable $at): void
    {
        $p = $this->valid($p, [
            'check_id' => ['required', 'string'],
            'payment_id' => ['required', 'string', 'ulid'],
            'method' => ['required', Rule::enum(PosPaymentMethod::class)],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'tendered' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
        ]);
        $check = $this->openCheck($device, $p['check_id']);

        if (PosPayment::query()->where('public_id', $p['payment_id'])->exists()) {
            throw new PosOperationRejected('payment_exists');
        }

        $payment = new PosPayment;
        $payment->forceFill([
            'pos_check_id' => $check->getKey(),
            'public_id' => $p['payment_id'],
            'method' => $p['method'],
            'amount' => (int) $p['amount'],
            'tendered' => isset($p['tendered']) ? (int) $p['tendered'] : null,
            'pos_staff_id' => $staff?->getKey(),
            'paid_at' => $at,
        ])->save();

        $this->touch($check);
    }

    /**
     * A payment taken back at the till before the check closed (wrong method
     * or amount).
     *
     * @param  array<string, mixed>  $p
     */
    private function paymentRemove(DesktopDevice $device, array $p): void
    {
        $p = $this->valid($p, ['check_id' => ['required', 'string'], 'payment_id' => ['required', 'string']]);
        $check = $this->openCheck($device, $p['check_id']);

        $deleted = PosPayment::query()->where('pos_check_id', $check->getKey())->where('public_id', $p['payment_id'])->delete();

        if ($deleted === 0) {
            throw new PosOperationRejected('payment_unknown');
        }

        $this->touch($check);
    }

    // ----- kitchen -----

    /**
     * @param  array<string, mixed>  $p
     */
    private function kitchenSend(DesktopDevice $device, array $p, ?PosStaff $staff, CarbonImmutable $at): void
    {
        $p = $this->valid($p, [
            'check_id' => ['required', 'string'],
            'ticket_id' => ['required', 'string', 'ulid'],
            'note' => ['nullable', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.line_id' => ['required', 'string'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:999'],
        ]);
        $check = $this->openCheck($device, $p['check_id']);

        if (PosKitchenTicket::query()->where('public_id', $p['ticket_id'])->exists()) {
            throw new PosOperationRejected('ticket_exists');
        }

        $lines = PosCheckLine::query()
            ->where('pos_check_id', $check->getKey())
            ->whereIn('public_id', array_column($p['items'], 'line_id'))
            ->get()
            ->keyBy('public_id');

        $ticket = new PosKitchenTicket;
        $ticket->forceFill([
            'location_id' => $device->location_id,
            'pos_check_id' => $check->getKey(),
            'public_id' => $p['ticket_id'],
            'status' => KitchenTicketStatus::New,
            'note' => $this->text($p['note'] ?? null),
            'sent_by_pos_staff_id' => $staff?->getKey(),
            'sent_at' => $at,
        ])->save();

        foreach (array_values($p['items']) as $index => $item) {
            /** @var PosCheckLine|null $line */
            $line = $lines->get($item['line_id']) ?? throw new PosOperationRejected('line_unknown');
            $qty = (int) $item['qty'];

            if ($line->sent_qty + $qty > $line->qty) {
                throw new PosOperationRejected('line_qty');
            }

            $line->sent_qty += $qty;
            $line->save();

            $row = new PosKitchenTicketItem;
            $row->forceFill([
                'pos_kitchen_ticket_id' => $ticket->getKey(),
                'line_public_id' => $line->public_id,
                'name' => $line->option === null ? $line->name : "{$line->name} · {$line->option}",
                'note' => $line->note,
                'station' => $line->station,
                'qty' => $qty,
                'sort_order' => $index,
            ])->save();
        }

        $this->touch($check);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function ticketStatus(DesktopDevice $device, array $p, CarbonImmutable $at): void
    {
        $p = $this->valid($p, ['ticket_id' => ['required', 'string'], 'status' => ['required', Rule::enum(KitchenTicketStatus::class)]]);

        $ticket = PosKitchenTicket::query()
            ->where('location_id', $device->location_id)
            ->where('public_id', $p['ticket_id'])
            ->first() ?? throw new PosOperationRejected('ticket_unknown');

        $to = KitchenTicketStatus::from($p['status']);
        $from = $ticket->status;

        if ($to === $from) {
            return;
        }

        $ticket->status = $to;
        $ticket->ready_at = match ($to) {
            KitchenTicketStatus::New, KitchenTicketStatus::Prep => null,
            KitchenTicketStatus::Ready => $from === KitchenTicketStatus::Done ? ($ticket->ready_at ?? $at) : $at,
            KitchenTicketStatus::Done => $ticket->ready_at ?? $at,
        };
        $ticket->done_at = $to === KitchenTicketStatus::Done ? $at : null;

        // "Order ready" is announced when the kitchen finishes, not when a
        // delivered ticket is taken back to ready.
        if ($to === KitchenTicketStatus::Ready && $from !== KitchenTicketStatus::Done) {
            $ticket->reminders_sent = 0;
            $ticket->reminded_at = null;
            $this->readyTickets[] = $ticket;
        }

        $ticket->save();

        $check = PosCheck::query()->findOrFail($ticket->pos_check_id);
        $this->touch($check);
    }

    // ----- helpers -----

    private function lockSync(int $locationId): PosLocationSync
    {
        $sync = PosLocationSync::query()->where('location_id', $locationId)->lockForUpdate()->first();

        if ($sync !== null) {
            return $sync;
        }

        // First upload of the branch: create the row (another upload may race
        // us; the unique key keeps one), then lock it.
        DB::table('pos_location_sync')->insertOrIgnore([
            'tenant_id' => app(TenantContext::class)->id(),
            'location_id' => $locationId,
            'seq' => 0,
            'next_check_number' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PosLocationSync::query()->where('location_id', $locationId)->lockForUpdate()->firstOrFail();
    }

    private function openCheck(DesktopDevice $device, mixed $publicId): PosCheck
    {
        $check = $this->check($device, $publicId);

        if ($check->status !== PosCheckStatus::Open) {
            throw new PosOperationRejected('check_closed');
        }

        return $check;
    }

    private function check(DesktopDevice $device, mixed $publicId): PosCheck
    {
        if (! is_string($publicId)) {
            throw new PosOperationRejected('check_unknown');
        }

        foreach ($this->touched as $check) {
            if ($check->public_id === $publicId) {
                return $check;
            }
        }

        return PosCheck::query()
            ->where('location_id', $device->location_id)
            ->where('public_id', $publicId)
            ->first() ?? throw new PosOperationRejected('check_unknown');
    }

    /**
     * @return array{PosCheck, PosCheckLine}
     */
    private function line(DesktopDevice $device, string $checkId, string $lineId): array
    {
        $check = $this->openCheck($device, $checkId);
        $line = PosCheckLine::query()->where('pos_check_id', $check->getKey())->where('public_id', $lineId)->first()
            ?? throw new PosOperationRejected('line_unknown');

        return [$check, $line];
    }

    private function table(DesktopDevice $device, mixed $id): ?LocationTable
    {
        if ($id === null || $id === '') {
            return null;
        }

        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            throw new PosOperationRejected('table_unknown');
        }

        return LocationTable::query()->where('location_id', $device->location_id)->find((int) $id)
            ?? throw new PosOperationRejected('table_unknown');
    }

    /**
     * Staff are named by their public id. Unknown ids (deleted staff, the
     * sample restaurant's ids) are kept as nobody: a sale is never refused
     * because of who made it.
     */
    private function staffMember(DesktopDevice $device, mixed $publicId): ?PosStaff
    {
        if (! is_string($publicId) || $publicId === '') {
            return null;
        }

        if (! array_key_exists($publicId, $this->staff)) {
            $this->staff[$publicId] = PosStaff::query()
                ->forLocation($device->location)
                ->where('public_id', $publicId)
                ->first();
        }

        return $this->staff[$publicId];
    }

    private function touch(PosCheck $check): void
    {
        $check->save();
        $this->touched[$check->getKey()] = $check;
    }

    /**
     * Total of a check in kuruş, the same rule as the apps: subtotal −
     * discount + service on the discounted amount.
     */
    private function total(PosCheck $check): int
    {
        $sub = (int) PosCheckLine::query()->where('pos_check_id', $check->getKey())->sum(DB::raw('qty * unit_price'));
        $discount = (int) round($sub * $check->discount_percent / 100);
        $service = (int) round(($sub - $discount) * $check->service_percent / 100);

        return $sub - $discount + $service;
    }

    private function time(string $value): CarbonImmutable
    {
        $at = CarbonImmutable::parse($value)->utc();
        $now = CarbonImmutable::now();

        return $at->greaterThan($now->addSeconds(self::CLOCK_SKEW_SECONDS)) ? $now : $at;
    }

    private function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function valid(array $payload, array $rules): array
    {
        $validator = Validator::make($payload, $rules);

        if ($validator->fails()) {
            throw new PosOperationRejected('invalid');
        }

        return $payload;
    }

    /**
     * The payload as kept in the log: the customer's phone is stored only
     * encrypted on the check, never in plain JSON.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function stored(array $payload): array
    {
        if (array_key_exists('phone', $payload)) {
            $payload['phone'] = $payload['phone'] === null || $payload['phone'] === '' ? null : '***';
        }

        return $payload;
    }
}
