<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A POS staff member signed in on a Menitra Desktop device with their PIN
 * (docs/architecture/desktop-api.md § Staff sessions). Created and ended only
 * by PosStaffSessionService; the token is stored only as a hash.
 */
class PosStaffSession extends Model
{
    use BelongsToTenant;

    /**
     * Everything is set by the service, never from request input.
     *
     * @var list<string>
     */
    protected $fillable = [];

    /** @var list<string> */
    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(DesktopDevice::class, 'desktop_device_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(PosStaff::class, 'pos_staff_id');
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
