<?php

namespace App\Policies;

use App\Models\AuditItem;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Reading depends on the permission alone. Changing or deleting also takes a place on the audit
 * team of the record itself, so both are refused when there is no record to judge.
 */
class AuditItemPolicy
{
    protected string $model = AuditItem::class;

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

    public function update(User $user, ?AuditItem $auditItem = null): bool
    {
        return $user->can('Update '.Str::plural(class_basename($this->model))) && $this->isOnAuditTeam($user, $auditItem);
    }

    public function delete(User $user, ?AuditItem $auditItem = null): bool
    {
        return $user->can('Delete '.Str::plural(class_basename($this->model))) && $this->isOnAuditTeam($user, $auditItem);
    }

    /**
     * Whether bulk deletion is offered at all. Each selected record is still judged by delete().
     */
    public function deleteAny(User $user): bool
    {
        return $user->can('Delete '.Str::plural(class_basename($this->model)));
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

    public function forceDelete(User $user, ?AuditItem $auditItem = null): bool
    {
        return $this->delete($user, $auditItem);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->deleteAny($user);
    }

    private function isOnAuditTeam(User $user, ?AuditItem $auditItem): bool
    {
        return (bool) $auditItem?->audit?->hasTeamMember($user);
    }
}
