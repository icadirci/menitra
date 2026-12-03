<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a category's items are prepared (menu_categories.kitchen_station).
 * Menitra Desktop groups kitchen tickets by station.
 */
enum KitchenStation: string
{
    case Hot = 'hot';
    case Cold = 'cold';
    case Grill = 'grill';
    case Bar = 'bar';

    public function label(): string
    {
        return __("desktop.stations.{$this->value}");
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $station): array => [$station->value => $station->label()])->all();
    }
}
