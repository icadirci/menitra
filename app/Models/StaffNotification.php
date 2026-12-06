<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StaffNotificationType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A notification for the staff of a branch, delivered to their devices by
 * polling (and push from phase N3). Written only by StaffNotificationService;
 * never updated.
 */
class StaffNotification extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    /**
     * Everything is set by the service, never from request input.
     *
     * @var list<string>
     */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'type' => StaffNotificationType::class,
            'notify_managers' => 'boolean',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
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

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(PosKitchenTicket::class, 'pos_kitchen_ticket_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(PosStaff::class, 'pos_staff_id');
    }
}
