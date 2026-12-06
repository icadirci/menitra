<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * Restaurant app add-on prices are public on the marketing site: super admins only.
 */
class RestaurantAppSettingPolicy
{
    public function update(User $user): bool
    {
        return $user->isSuperAdmin();
    }
}
