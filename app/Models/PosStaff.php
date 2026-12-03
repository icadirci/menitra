<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PosStaffRole;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A till staff member of Menitra Desktop (docs/desktop-plan.md § Faz D2):
 * name, role and a 4-digit PIN. Not a web user: never reaches /app and does
 * not count against max_members. location_id null = every branch. Written
 * only through PosStaffService; the PIN fields are never mass-assignable.
 */
class PosStaff extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'pos_staff';

    /** @var list<string> */
    protected $fillable = [
        'location_id',
        'name',
        'role',
        'is_active',
        'sort_order',
    ];

    /** @var list<string> */
    protected $hidden = [
        'pin_hash',
        'pin_salt',
        'pin_iterations',
    ];

    protected function casts(): array
    {
        return [
            'role' => PosStaffRole::class,
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'pin_iterations' => 'integer',
        ];
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class)->withTrashed();
    }

    /**
     * Staff who work at $location: assigned to it or to every branch.
     */
    public function scopeForLocation(Builder $query, Location $location): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('location_id')->orWhere('location_id', $location->getKey()));
    }
}
