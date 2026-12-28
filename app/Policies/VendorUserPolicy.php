<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VendorUser;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Portal accounts belong to a vendor, so the vendor permissions govern them. A portal account
 * itself has no say over any account.
 */
class VendorUserPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return $this->allows($user, 'List Vendors');
    }

    public function view(Authenticatable $user, VendorUser $vendorUser): bool
    {
        return $this->allows($user, 'Read Vendors');
    }

    public function create(Authenticatable $user): bool
    {
        return $this->allows($user, 'Update Vendors');
    }

    public function update(Authenticatable $user, VendorUser $vendorUser): bool
    {
        return $this->allows($user, 'Update Vendors');
    }

    public function delete(Authenticatable $user, VendorUser $vendorUser): bool
    {
        return $this->allows($user, 'Update Vendors');
    }

    public function deleteAny(Authenticatable $user): bool
    {
        return $this->allows($user, 'Update Vendors');
    }

    public function restore(Authenticatable $user, VendorUser $vendorUser): bool
    {
        return $this->allows($user, 'Update Vendors');
    }

    public function restoreAny(Authenticatable $user): bool
    {
        return $this->allows($user, 'Update Vendors');
    }

    public function forceDelete(Authenticatable $user, VendorUser $vendorUser): bool
    {
        return $this->allows($user, 'Delete Vendors');
    }

    public function forceDeleteAny(Authenticatable $user): bool
    {
        return $this->allows($user, 'Delete Vendors');
    }

    private function allows(Authenticatable $user, string $permission): bool
    {
        return $user instanceof User && $user->can($permission);
    }
}
