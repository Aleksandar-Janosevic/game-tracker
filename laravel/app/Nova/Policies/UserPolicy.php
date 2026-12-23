<?php

namespace App\Nova\Policies;

use App\Models\User;
use App\Nova\User as UserResource;

/**
 * What the admin can do in Nova: list users, reset a password, delete an account.
 * Only applies to the Nova resource, not to the User model elsewhere in the app.
 */
class UserPolicy
{
    public function viewAny(User $admin): bool
    {
        return true;
    }

    /** The list already shows everything, so there is no detail page. */
    public function view(User $admin, UserResource $user): bool
    {
        return false;
    }

    public function create(User $admin): bool
    {
        return false;
    }

    public function update(User $admin, UserResource $user): bool
    {
        return false;
    }

    public function replicate(User $admin, UserResource $user): bool
    {
        return false;
    }

    /** Deleting your own account would lock you out of the admin panel. */
    public function delete(User $admin, UserResource $user): bool
    {
        return ! $admin->is($user->model());
    }

    public function restore(User $admin, UserResource $user): bool
    {
        return false;
    }

    public function forceDelete(User $admin, UserResource $user): bool
    {
        return false;
    }

    public function runAction(User $admin, UserResource $user): bool
    {
        return true;
    }
}
