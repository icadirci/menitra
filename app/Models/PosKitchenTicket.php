<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\KitchenTicketStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What was sent to the kitchen at once; its status drives the KDS and "order ready". */
class PosKitchenTicket extends Model
{
    use BelongsToTenant;

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'status' => KitchenTicketStatus::class,
            'reminders_sent' => 'integer',
            'sent_at' => 'immutable_datetime',
            'ready_at' => 'immutable_datetime',
            'done_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
        ];
    }

    public function check(): BelongsTo
    {
        return $this->belongsTo(PosCheck::class, 'pos_check_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PosKitchenTicketItem::class)->orderBy('sort_order')->orderBy('id');
    }
}
