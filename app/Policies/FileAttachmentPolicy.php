<?php

namespace App\Policies;

use App\Models\Audit;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Reading depends on the permission alone. Changing or deleting also takes a place on the audit
 * team of the record itself, so both are refused when there is no record to judge.
 */
class FileAttachmentPolicy
{
    protected string $model = FileAttachment::class;

    public function viewAny(User $user): bool
    {
        return $user->can('List '.Str::plural(class_basename($this->model)));
    }

    public function view(User $user, ?FileAttachment $attachment = null): bool
    {
        return $user->can('Read '.Str::plural(class_basename($this->model)));
    }

    /**
     * Without a parent this only says whether the user may create attachments at all. A file for a
     * response comes from someone who answers or reviews it, a file for an audit from its team.
     */
    public function create(User $user, Audit|DataRequestResponse|null $parent = null): bool
    {
        return $user->can('Create '.Str::plural(class_basename($this->model))) && match (true) {
            $parent instanceof Audit => $parent->hasTeamMember($user),
            $parent instanceof DataRequestResponse => $user->canAny(['update', 'review'], $parent),
            default => true,
        };
    }

    public function update(User $user, ?FileAttachment $attachment = null): bool
    {
        return $user->can('Update '.Str::plural(class_basename($this->model))) && $this->isOnAuditTeam($user, $attachment);
    }

    public function delete(User $user, ?FileAttachment $attachment = null): bool
    {
        return $user->can('Delete '.Str::plural(class_basename($this->model))) && $this->isOnAuditTeam($user, $attachment);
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

    public function forceDelete(User $user, ?FileAttachment $attachment = null): bool
    {
        return $this->delete($user, $attachment);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->deleteAny($user);
    }

    private function isOnAuditTeam(User $user, ?FileAttachment $attachment): bool
    {
        return (bool) $attachment?->audit?->hasTeamMember($user);
    }
}
