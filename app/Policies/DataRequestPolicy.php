<?php

namespace App\Policies;

use App\Models\Audit;
use App\Models\DataRequest;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Reading depends on the permission alone. Changing or deleting also takes a place on the audit
 * team of the record itself, so both are refused when there is no record to judge.
 */
class DataRequestPolicy
{
    protected string $model = DataRequest::class;

    public function viewAny(User $user): bool
    {
        return $user->can('List '.Str::plural(class_basename($this->model)));
    }

    public function view(User $user): bool
    {
        return $user->can('Read '.Str::plural(class_basename($this->model)));
    }

    /**
     * Without an audit this only says whether the user may create requests at all.
     */
    public function create(User $user, ?Audit $audit = null): bool
    {
        return $user->can('Create '.Str::plural(class_basename($this->model))) && ($audit === null || $audit->hasTeamMember($user));
    }

    public function update(User $user, ?DataRequest $dataRequest = null): bool
    {
        return $user->can('Update '.Str::plural(class_basename($this->model))) && $this->isOnAuditTeam($user, $dataRequest);
    }

    public function delete(User $user, ?DataRequest $dataRequest = null): bool
    {
        return $user->can('Delete '.Str::plural(class_basename($this->model))) && $this->isOnAuditTeam($user, $dataRequest);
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

    public function forceDelete(User $user, ?DataRequest $dataRequest = null): bool
    {
        return $this->delete($user, $dataRequest);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->deleteAny($user);
    }

    private function isOnAuditTeam(User $user, ?DataRequest $dataRequest): bool
    {
        // A request can name its audit, an audit item, or both. Every audit it touches counts.
        $audits = array_filter([$dataRequest?->audit, $dataRequest?->auditItem?->audit]);

        foreach ($audits as $audit) {
            if (! $audit->hasTeamMember($user)) {
                return false;
            }
        }

        return $audits !== [];
    }
}
