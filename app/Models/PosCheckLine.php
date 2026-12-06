<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A line of a check; the name and price are copied when it is added. */
class PosCheckLine extends Model
{
    use BelongsToTenant;

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'unit_price' => 'integer',
            'qty' => 'integer',
            'sent_qty' => 'integer',
            'vat_rate' => 'integer',
            'added_at' => 'immutable_datetime',
        ];
    }

    public function check(): BelongsTo
    {
        return $this->belongsTo(PosCheck::class, 'pos_check_id');
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(PosStaff::class, 'added_by_pos_staff_id');
    }
}
