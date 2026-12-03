<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Enums\PosStaffRole;
use App\Exceptions\CrossTenantWriteException;
use App\Models\Location;
use App\Models\PosStaff;
use App\Support\PosPin;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Till staff of Menitra Desktop. The caller authorizes: in /app the owner, or
 * a manager for staff of their own branches (PosStaffPolicy); from the
 * desktop a manager staff session (phase D4). Staff are not web users and
 * do not count against max_members.
 */
final class PosStaffService
{
    public const int MAX_NAME_LENGTH = 64;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  array<string, mixed>  $data  name, role, location_id (null = every branch), is_active, sort_order
     *
     * @throws ValidationException
     */
    public function create(array $data, #[SensitiveParameter] mixed $pin): PosStaff
    {
        $attributes = $this->attributes($data, null);
        $pinFields = PosPin::hash(PosPin::validate($pin));

        return DB::transaction(function () use ($attributes, $pinFields): PosStaff {
            $staff = new PosStaff($attributes + [
                'is_active' => true,
                'sort_order' => (int) PosStaff::query()->max('sort_order') + 1,
            ]);
            $staff->forceFill($pinFields)->save();

            return $staff;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function update(PosStaff $staff, array $data): PosStaff
    {
        $this->assertCurrentTenant($staff);
        $staff->update($this->attributes($data, $staff));

        // A deactivated member is signed out of every device at once.
        if (! $staff->is_active) {
            app(PosStaffSessionService::class)->endAllFor($staff);
        }

        return $staff;
    }

    /**
     * @throws ValidationException
     */
    public function changePin(PosStaff $staff, #[SensitiveParameter] mixed $pin): void
    {
        $this->assertCurrentTenant($staff);
        $staff->forceFill(PosPin::hash(PosPin::validate($pin)))->save();
        app(PosStaffSessionService::class)->endAllFor($staff);
    }

    public function delete(PosStaff $staff): void
    {
        $this->assertCurrentTenant($staff);
        $staff->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function attributes(array $data, ?PosStaff $staff): array
    {
        $attributes = [];

        if ($staff === null || array_key_exists('name', $data)) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) ($data['name'] ?? '')) ?? '');

            if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
                throw ValidationException::withMessages(['name' => __('desktop.errors.name', ['max' => self::MAX_NAME_LENGTH])]);
            }

            $attributes['name'] = $name;
        }

        if ($staff === null || array_key_exists('role', $data)) {
            $attributes['role'] = PosStaffRole::tryFrom((string) ($data['role'] ?? ''))
                ?? throw ValidationException::withMessages(['role' => __('validation.in', ['attribute' => 'role'])]);
        }

        if (array_key_exists('location_id', $data)) {
            $locationId = $data['location_id'];

            if ($locationId === null || $locationId === '') {
                $attributes['location_id'] = null;
            } else {
                // Through the tenant scope: another tenant's branch is not found.
                $location = Location::query()->find((int) $locationId)
                    ?? throw ValidationException::withMessages(['location_id' => __('validation.exists', ['attribute' => 'location'])]);
                $attributes['location_id'] = $location->getKey();
            }
        }

        if (array_key_exists('is_active', $data)) {
            $attributes['is_active'] = (bool) $data['is_active'];
        }

        if (array_key_exists('sort_order', $data)) {
            $attributes['sort_order'] = (int) $data['sort_order'];
        }

        return $attributes;
    }

    private function assertCurrentTenant(PosStaff $staff): void
    {
        if ((int) $staff->tenant_id !== $this->context->id()) {
            throw new CrossTenantWriteException('The staff member belongs to another tenant.');
        }
    }
}
