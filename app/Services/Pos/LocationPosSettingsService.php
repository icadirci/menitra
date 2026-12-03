<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Exceptions\CrossTenantWriteException;
use App\Models\Location;
use App\Models\LocationPosSetting;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * Till settings of a branch (Menitra Desktop). The caller authorizes with
 * LocationPolicy::update. The desktop menu must be attached to the branch.
 */
final class LocationPosSettingsService
{
    public const int MAX_SERVICE_CHARGE = 25;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * The branch's settings, or unsaved defaults.
     */
    public function for(Location $location): LocationPosSetting
    {
        return $location->posSetting()->first()
            ?? new LocationPosSetting(['location_id' => $location->getKey(), 'service_charge_percent' => 0]);
    }

    /**
     * @param  array<string, mixed>  $data  pos_menu_id, tax_office, tax_number, receipt_footer, service_charge_percent
     *
     * @throws ValidationException
     */
    public function save(Location $location, array $data): LocationPosSetting
    {
        if ((int) $location->tenant_id !== $this->context->id()) {
            throw new CrossTenantWriteException('The location belongs to another tenant.');
        }

        $setting = $this->for($location);

        if (array_key_exists('pos_menu_id', $data)) {
            $menuId = $data['pos_menu_id'];
            $setting->pos_menu_id = $menuId === null || $menuId === '' ? null : $this->attachedMenuId($location, (int) $menuId);
        }

        foreach (['tax_office' => 64, 'tax_number' => 32, 'receipt_footer' => 200] as $field => $max) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $value = trim((string) $data[$field]);

            if (mb_strlen($value) > $max) {
                throw ValidationException::withMessages([$field => __('validation.max.string', ['attribute' => $field, 'max' => $max])]);
            }

            $setting->{$field} = $value === '' ? null : $value;
        }

        if (array_key_exists('service_charge_percent', $data)) {
            $percent = filter_var($data['service_charge_percent'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_SERVICE_CHARGE]]);

            if ($percent === false) {
                throw ValidationException::withMessages(['service_charge_percent' => __('validation.between.numeric', ['attribute' => 'service_charge_percent', 'min' => 0, 'max' => self::MAX_SERVICE_CHARGE])]);
            }

            $setting->service_charge_percent = $percent;
        }

        $setting->location_id = $location->getKey();
        $setting->save();

        return $setting;
    }

    /**
     * @throws ValidationException
     */
    private function attachedMenuId(Location $location, int $menuId): int
    {
        $attached = $location->menus()->whereKey($menuId)->whereNull('menus.deleted_at')->exists();

        if (! $attached) {
            throw ValidationException::withMessages(['pos_menu_id' => __('desktop.errors.menu_not_attached')]);
        }

        return $menuId;
    }
}
