<?php

namespace App\Policies;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Models\User;

class TaxonomyPolicy
{
    protected string $model = Taxonomy::class;

    public function viewAny(User $user): bool
    {
        return $user->can('List Taxonomy');
    }

    public function view(User $user): bool
    {
        return $user->can('Read Taxonomy');
    }

    public function create(User $user): bool
    {
        return $user->can('Create Taxonomy');
    }

    public function update(User $user): bool
    {
        return $user->can('Update Taxonomy');
    }

    public function delete(User $user): bool
    {
        return $user->can('Delete Taxonomy');
    }

    public function deleteAny(User $user): bool
    {
        return $this->delete($user);
    }

    public function restore(User $user): bool
    {
        return $this->update($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->update($user);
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
