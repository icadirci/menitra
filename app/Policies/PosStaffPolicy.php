<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\TenantRole;
use App\Models\Location;
use App\Models\PosStaff;
use App\Models\TenantMembership;
use App\Models\User;
use App\Tenancy\TenantContext;

/**
 * Till staff (Menitra Desktop) in /app. Owners manage every staff member;
 * managers only staff assigned to one of their branches (never "every
 * branch" staff, which reach branches they don't manage). Branch staff can't.
 */
class PosStaffPolicy
{
    public function __construct(private readonly TenantContext $context) {}

    public function viewAny(User $user): bool
    {
        return $this->isOwnerOrManager($this->membership($user));
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    /**
     * May the user give a staff member this branch (null = every branch)?
     */
    public function assignLocation(User $user, ?Location $location): bool
    {
        $membership = $this->membership($user);

        if ($membership === null || ! $this->isOwnerOrManager($membership)) {
            return false;
        }

        if ($membership->isOwner()) {
            return $location === null || $membership->canAccessLocation($location);
        }

        return $location !== null && $membership->canAccessLocation($location);
    }

    public function update(User $user, PosStaff $staff): bool
    {
        if ((int) $staff->tenant_id !== ($this->context->check() ? $this->context->id() : 0)) {
            return false;
        }

        return $this->assignLocation($user, $staff->location_id === null ? null : $staff->location);
    }

    public function delete(User $user, PosStaff $staff): bool
    {
        return $this->update($user, $staff);
    }

    private function isOwnerOrManager(?TenantMembership $membership): bool
    {
        return $membership !== null && in_array($membership->role, [TenantRole::Owner, TenantRole::Manager], true);
    }

    private function membership(User $user): ?TenantMembership
    {
        return $this->context->check() ? $user->membershipFor($this->context->tenant()) : null;
    }
}
