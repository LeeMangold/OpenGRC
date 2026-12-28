<?php

namespace App\Policies;

use App\Models\User;
use Spatie\Permission\Models\Role;

class RolePolicy
{
    protected string $model = Role::class;

    public function viewAny(User $user): bool
    {
        return $user->can('Manage Users');
    }

    public function view(User $user): bool
    {
        return $user->can('Manage Users');
    }

    public function create(User $user): bool
    {
        return $user->can('Manage Users');
    }

    public function update(User $user): bool
    {
        return $user->can('Manage Users');
    }

    public function delete(User $user): bool
    {
        return $user->can('Manage Users');
    }

    public function deleteAny(User $user): bool
    {
        return $this->delete($user);
    }

    /**
     * Nothing to restore: these records are deleted for good.
     */
    public function restore(User $user): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user): bool
    {
        return $this->delete($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->delete($user);
    }
}
