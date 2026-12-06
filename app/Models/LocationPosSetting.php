<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Till settings of one branch: receipt details, default service charge and
 * the menu that categories created on Menitra Desktop go to (chosen on the
 * web). No row = defaults. Written only through LocationPosSettingsService.
 */
class LocationPosSetting extends Model
{
    use BelongsToTenant;

    /** @var list<string> */
    protected $fillable = [
        'location_id',
        'pos_menu_id',
        'tax_office',
        'tax_number',
        'receipt_footer',
        'service_charge_percent',
        'check_number_reset_hour',
    ];

    /** @var list<string> */
    protected $hidden = [
        'tax_number',
    ];

    protected function casts(): array
    {
        return [
            // A personal TC kimlik no for sole traders: encrypted at rest.
            'tax_number' => 'encrypted',
            'service_charge_percent' => 'integer',
            'check_number_reset_hour' => 'integer',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function posMenu(): BelongsTo
    {
        return $this->belongsTo(Menu::class, 'pos_menu_id');
    }
}
