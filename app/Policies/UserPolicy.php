<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    protected string $model = User::class;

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

    public function restore(User $user): bool
    {
        return $user->can('Manage Users');
    }

    public function forceDelete(User $user): bool
    {
        return $user->can('Manage Users');
    }

    public function deleteAny(User $user): bool
    {
        return $this->delete($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->restore($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->forceDelete($user);
    }
}
