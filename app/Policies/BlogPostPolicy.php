<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\BlogPost;
use App\Models\User;

/**
 * Blog content (docs/architecture/blog.md): any platform role, like the
 * other marketing site content. Business users never.
 */
class BlogPostPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPlatformRole();
    }

    public function view(User $user, BlogPost $record): bool
    {
        return $user->hasPlatformRole();
    }

    public function create(User $user): bool
    {
        return $user->hasPlatformRole();
    }

    public function update(User $user, BlogPost $record): bool
    {
        return $user->hasPlatformRole();
    }

    public function reorder(User $user): bool
    {
        return $user->hasPlatformRole();
    }

    public function delete(User $user, BlogPost $record): bool
    {
        return $user->hasPlatformRole();
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasPlatformRole();
    }
}
