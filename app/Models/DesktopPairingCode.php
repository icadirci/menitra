<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DesktopDeviceRole;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A one-time code that pairs a Menitra Desktop device with a branch. Stored
 * only as a hash; written only by DesktopPairingService.
 */
class DesktopPairingCode extends Model
{
    use BelongsToTenant;

    /** @var list<string> */
    protected $fillable = [];

    /** @var list<string> */
    protected $hidden = [
        'code_hash',
    ];

    protected function casts(): array
    {
        return [
            'role' => DesktopDeviceRole::class,
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class)->withTrashed();
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }
}
