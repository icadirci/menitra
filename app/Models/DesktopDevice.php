<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DesktopDeviceRole;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A paired Menitra Desktop device of one branch
 * (docs/architecture/desktop-api.md). Created only by DesktopPairingService,
 * revoked only by DesktopDeviceService. The token is stored only as a hash.
 */
class DesktopDevice extends Model
{
    use BelongsToTenant, HasUlids;

    /**
     * location_id, role, token_hash and membership are set by the service,
     * never from request input.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
    ];

    /** @var list<string> */
    protected $hidden = [
        'token_hash',
        'push_token',
    ];

    protected function casts(): array
    {
        return [
            'role' => DesktopDeviceRole::class,
            'last_seen_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'push_token_updated_at' => 'immutable_datetime',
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

    public function pairedBy(): BelongsTo
    {
        return $this->belongsTo(TenantMembership::class, 'paired_by_membership_id');
    }

    public function staffSessions(): HasMany
    {
        return $this->hasMany(PosStaffSession::class);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }
}
