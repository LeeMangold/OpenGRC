<?php

namespace App\Policies;

use App\Models\Audit;
use App\Models\User;
use Illuminate\Support\Str;

class AuditPolicy
{
    protected string $model = Audit::class;

    public function viewAny(User $user): bool
    {
        return $user->can('List '.Str::plural(class_basename($this->model)));
    }

    public function view(User $user): bool
    {
        return $user->can('Read '.Str::plural(class_basename($this->model)));
    }

    public function create(User $user): bool
    {
        return $user->can('Create '.Str::plural(class_basename($this->model)));
    }

    public function update(User $user): bool
    {
        return $user->can('Update '.Str::plural(class_basename($this->model)));
    }

    public function delete(User $user): bool
    {
        return $user->can('Delete '.Str::plural(class_basename($this->model)));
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

    /**
     * Starting and completing an audit is the manager's call.
     */
    public function transition(User $user, Audit $audit): bool
    {
        return $audit->isManagedBy($user);
    }

    /**
     * Who manages the audit and who are its members is up to the manager. An audit without one
     * gets a manager from whoever may update it.
     */
    public function manageTeam(User $user, Audit $audit): bool
    {
        return $this->update($user) && ($audit->manager_id === null || $audit->isManagedBy($user));
    }

    /**
     * Importing a request list writes data requests in the manager's name.
     */
    public function importRequests(User $user, Audit $audit): bool
    {
        return $audit->isManagedBy($user);
    }

    /**
     * Reports and evidence packages hold what the whole team collected.
     */
    public function export(User $user, Audit $audit): bool
    {
        return $this->update($user) || $audit->hasTeamMember($user);
    }
}
