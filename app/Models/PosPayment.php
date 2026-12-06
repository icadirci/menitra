<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PosPaymentMethod;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A payment taken at the till or on a phone (kuruş). */
class PosPayment extends Model
{
    use BelongsToTenant;

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'method' => PosPaymentMethod::class,
            'amount' => 'integer',
            'tendered' => 'integer',
            'paid_at' => 'immutable_datetime',
        ];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(PosStaff::class, 'pos_staff_id');
    }
}
