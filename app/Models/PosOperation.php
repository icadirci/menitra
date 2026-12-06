<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * An uploaded sales operation (client ULID), applied or rejected. The log
 * makes uploads idempotent and keeps the history; never updated.
 */
class PosOperation extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'seq' => 'integer',
            'occurred_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
