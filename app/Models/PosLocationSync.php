<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per branch: the sales feed sequence and the check number counter.
 * Locked (FOR UPDATE) by PosOperationService for every upload.
 */
class PosLocationSync extends Model
{
    use BelongsToTenant;

    protected $table = 'pos_location_sync';

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return ['seq' => 'integer', 'next_check_number' => 'integer', 'number_day' => 'immutable_date'];
    }
}
