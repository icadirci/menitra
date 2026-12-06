<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quantity removed from a check after it reached the kitchen (with a reason). */
class PosCheckVoid extends Model
{
    use BelongsToTenant;

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return ['qty' => 'integer', 'amount' => 'integer', 'voided_at' => 'immutable_datetime'];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(PosStaff::class, 'pos_staff_id');
    }
}
