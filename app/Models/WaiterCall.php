<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WaiterCallReason;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A guest's call from a table QR menu. Written only by
 * App\Services\WaiterCalls\GuestWaiterCallService; never updated.
 */
class WaiterCall extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'location_id',
        'location_table_id',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'reason' => WaiterCallReason::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(LocationTable::class, 'location_table_id');
    }
}
