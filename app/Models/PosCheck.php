<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PosCheckKind;
use App\Enums\PosCheckStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A check (adisyon) of a branch, the state derived from the uploaded sales
 * operations (docs/architecture/desktop-api.md § Sales). public_id is the
 * client's ULID. Written only by PosOperationService.
 */
class PosCheck extends Model
{
    use BelongsToTenant;

    /** @var list<string> */
    protected $fillable = [];

    /** @var list<string> */
    protected $hidden = ['customer_phone'];

    protected function casts(): array
    {
        return [
            'kind' => PosCheckKind::class,
            'status' => PosCheckStatus::class,
            'customer_phone' => 'encrypted',
            'number' => 'integer',
            'number_day' => 'immutable_date',
            'local_number' => 'integer',
            'guests' => 'integer',
            'discount_percent' => 'integer',
            'service_percent' => 'integer',
            'total' => 'integer',
            'seq' => 'integer',
            'opened_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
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

    public function waiter(): BelongsTo
    {
        return $this->belongsTo(PosStaff::class, 'waiter_pos_staff_id');
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(PosStaff::class, 'opened_by_pos_staff_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PosCheckLine::class)->orderBy('id');
    }

    public function voids(): HasMany
    {
        return $this->hasMany(PosCheckVoid::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PosPayment::class)->orderBy('id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(PosKitchenTicket::class)->orderBy('id');
    }
}
