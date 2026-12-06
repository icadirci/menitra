<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Enums\PosCheckStatus;
use App\Models\DesktopDevice;
use App\Models\PosCheck;
use App\Models\PosCheckLine;
use App\Models\PosCheckVoid;
use App\Models\PosKitchenTicket;
use App\Models\PosKitchenTicketItem;
use App\Models\PosLocationSync;
use App\Models\PosPayment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * GET /feed (docs/architecture/desktop-api.md § Sales, phase D6): the checks
 * of the device's branch that changed after a sequence number, each in full
 * (lines, payments, voids, kitchen tickets). Devices replace their copy of
 * each check they get, except checks with operations still waiting to be
 * uploaded there.
 *
 * The branch's sequence is read before the checks, and only checks up to it
 * are sent: uploads of a branch commit in sequence order (PosOperationService
 * locks the sync row), so a device that continues from `last_seq` never
 * misses a change.
 */
final class PosSalesFeed
{
    public const int MAX_BATCH = 100;

    /** Without `after`: open checks and the ones closed in the last hours. */
    public const int RECENT_HOURS = 12;

    /**
     * @return array{last_seq: int, more: bool, checks: list<array<string, mixed>>}
     */
    public function forDevice(DesktopDevice $device, ?int $after): array
    {
        $seq = (int) PosLocationSync::query()->where('location_id', $device->location_id)->value('seq');

        $query = PosCheck::query()
            ->where('location_id', $device->location_id)
            ->where('seq', '<=', $seq)
            ->with([
                'table:id',
                'waiter:id,public_id',
                'lines' => fn ($q) => $q->with('addedBy:id,public_id'),
                'payments' => fn ($q) => $q->with('staff:id,public_id'),
                'voids' => fn ($q) => $q->with('staff:id,public_id'),
                'tickets' => fn ($q) => $q->with('items'),
            ]);

        if ($after === null) {
            $checks = $query
                ->where(fn (Builder $q) => $q
                    ->where('status', PosCheckStatus::Open)
                    ->orWhere('closed_at', '>=', now()->subHours(self::RECENT_HOURS)))
                ->orderBy('seq')
                ->get();

            return ['last_seq' => $seq, 'more' => false, 'checks' => $this->present($checks)];
        }

        $checks = $query->where('seq', '>', $after)->orderBy('seq')->limit(self::MAX_BATCH + 1)->get();
        $more = $checks->count() > self::MAX_BATCH;

        if ($more) {
            $checks = $checks->take(self::MAX_BATCH);
        }

        return [
            'last_seq' => $more ? (int) $checks->last()->seq : max($after, $seq),
            'more' => $more,
            'checks' => $this->present($checks),
        ];
    }

    /**
     * @param  Collection<int, PosCheck>  $checks
     * @return list<array<string, mixed>>
     */
    private function present(Collection $checks): array
    {
        return $checks->map(fn (PosCheck $check): array => [
            'id' => $check->public_id,
            'seq' => $check->seq,
            'number' => $check->number,
            'number_day' => $check->number_day->toDateString(),
            'local_number' => $check->local_number,
            'kind' => $check->kind->value,
            'table_id' => $check->location_table_id === null ? null : (int) $check->location_table_id,
            'status' => $check->status->value,
            'guests' => $check->guests,
            'waiter_id' => $check->waiter?->public_id,
            'customer' => $check->customer_name,
            'phone' => $check->customer_phone,
            'note' => $check->note,
            'discount_percent' => $check->discount_percent,
            'service_percent' => $check->service_percent,
            'total' => $check->total,
            'opened_at' => $check->opened_at->toIso8601String(),
            'closed_at' => $check->closed_at?->toIso8601String(),
            'cancel_reason' => $check->cancel_reason,
            'lines' => $check->lines->map(fn (PosCheckLine $line): array => [
                'id' => $line->public_id,
                'item_id' => $line->item_public_id,
                'variant_id' => $line->variant_public_id,
                'name' => $line->name,
                'option' => $line->option,
                'unit_price' => $line->unit_price,
                'qty' => $line->qty,
                'sent_qty' => $line->sent_qty,
                'note' => $line->note,
                'vat_rate' => $line->vat_rate,
                'station' => $line->station,
                'added_at' => $line->added_at->toIso8601String(),
                'added_by' => $line->addedBy?->public_id,
            ])->values()->all(),
            'payments' => $check->payments->map(fn (PosPayment $payment): array => [
                'id' => $payment->public_id,
                'method' => $payment->method->value,
                'amount' => $payment->amount,
                'tendered' => $payment->tendered,
                'at' => $payment->paid_at->toIso8601String(),
                'staff_id' => $payment->staff?->public_id,
            ])->values()->all(),
            'voids' => $check->voids->map(fn (PosCheckVoid $void): array => [
                'name' => $void->name,
                'qty' => $void->qty,
                'amount' => $void->amount,
                'reason' => $void->reason,
                'at' => $void->voided_at->toIso8601String(),
                'staff_id' => $void->staff?->public_id,
            ])->values()->all(),
            'tickets' => $check->tickets->map(fn (PosKitchenTicket $ticket): array => [
                'id' => $ticket->public_id,
                'status' => $ticket->status->value,
                'note' => $ticket->note,
                'sent_at' => $ticket->sent_at->toIso8601String(),
                'ready_at' => $ticket->ready_at?->toIso8601String(),
                'done_at' => $ticket->done_at?->toIso8601String(),
                'items' => $ticket->items->map(fn (PosKitchenTicketItem $item): array => [
                    'line_id' => $item->line_public_id,
                    'qty' => $item->qty,
                    'name' => $item->name,
                    'note' => $item->note,
                    'station' => $item->station,
                ])->values()->all(),
            ])->values()->all(),
        ])->values()->all();
    }
}
