<?php

declare(strict_types=1);

namespace App\Services\Locations;

use App\Exceptions\CrossTenantWriteException;
use App\Models\Location;
use App\Models\LocationArea;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dining areas of a branch (Menitra Desktop floor plan). The caller
 * authorizes with LocationPolicy::update. Deleting an area keeps its tables
 * (their area becomes null through the FK).
 */
final class LocationAreaService
{
    public const int MAX_NAME_LENGTH = 64;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @throws ValidationException
     */
    public function create(Location $location, mixed $name): LocationArea
    {
        $this->assertCurrentTenant((int) $location->tenant_id);

        if ($location->trashed()) {
            throw ValidationException::withMessages(['location_id' => __('panels.app.qr_codes.errors.location_deleted')]);
        }

        $name = $this->name($name);

        return DB::transaction(function () use ($location, $name): LocationArea {
            $this->assertNameFree($location, $name);

            return LocationArea::query()->create([
                'location_id' => $location->getKey(),
                'name' => $name,
                'sort_order' => (int) LocationArea::query()->where('location_id', $location->getKey())->max('sort_order') + 1,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data  name, sort_order
     *
     * @throws ValidationException
     */
    public function update(LocationArea $area, array $data): LocationArea
    {
        $this->assertCurrentTenant((int) $area->tenant_id);
        $name = $this->name($data['name'] ?? $area->name);

        return DB::transaction(function () use ($area, $name, $data): LocationArea {
            if ($name !== $area->name) {
                $this->assertNameFree($area->location()->withTrashed()->firstOrFail(), $name, $area);
            }

            $area->update([
                'name' => $name,
                'sort_order' => (int) ($data['sort_order'] ?? $area->sort_order),
            ]);

            return $area;
        });
    }

    public function delete(LocationArea $area): void
    {
        $this->assertCurrentTenant((int) $area->tenant_id);

        $area->delete();
    }

    /**
     * @throws ValidationException
     */
    private function assertNameFree(Location $location, string $name, ?LocationArea $except = null): void
    {
        $taken = LocationArea::query()
            ->where('location_id', $location->getKey())
            ->where('name', $name)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => __('desktop.errors.area_name_taken', ['name' => $name])]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function name(mixed $value): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');

        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw ValidationException::withMessages(['name' => __('desktop.errors.name', ['max' => self::MAX_NAME_LENGTH])]);
        }

        return $name;
    }

    private function assertCurrentTenant(int $tenantId): void
    {
        if ($tenantId !== $this->context->id()) {
            throw new CrossTenantWriteException('The area belongs to another tenant.');
        }
    }
}
