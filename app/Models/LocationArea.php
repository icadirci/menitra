<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A dining area of a branch (Salon, Bahçe, Teras) grouping its tables on the
 * Menitra Desktop floor plan. Written only through LocationAreaService.
 */
class LocationArea extends Model
{
    use BelongsToTenant;

    /** @var list<string> */
    protected $fillable = [
        'location_id',
        'name',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function tables(): HasMany
    {
        return $this->hasMany(LocationTable::class);
    }
}
