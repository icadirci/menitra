<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One line's quantity on a kitchen ticket. */
class PosKitchenTicketItem extends Model
{
    use BelongsToTenant;

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return ['qty' => 'integer', 'sort_order' => 'integer'];
    }
}
