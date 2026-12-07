<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasRestaurantAppConfiguration;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a payment bought of the restaurant app add-on: quantities, rates and
 * the add-on's part of the amount, all computed on the server when the
 * checkout started (CheckoutService) and applied as stored when the payment
 * succeeds (PaymentProcessor), card or bank transfer alike.
 */
class PaymentRestaurantApp extends Model
{
    use BelongsToTenant, HasRestaurantAppConfiguration;

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            ...$this->configurationCasts(),
            'amount' => 'integer',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function money(): Money
    {
        return Money::fromMinor($this->amount, $this->currency);
    }
}
