<?php

namespace App\Policies;

use App\Models\DataRequestResponse;
use App\Models\User;
use Illuminate\Support\Str;

class DataRequestResponsePolicy
{
    protected string $model = DataRequestResponse::class;

    public function viewAny(User $user): bool
    {
        return $user->can('List '.Str::plural(class_basename($this->model)));
    }

    public function view(User $user, DataRequestResponse $dataRequestResponse): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->can('Read '.Str::plural(class_basename($this->model)))) {
            return false;
        }

        return DataRequestResponse::query()->visibleTo($user)->whereKey($dataRequestResponse->getKey())->exists();
    }

    public function create(User $user): bool
    {
        return $user->can('Create '.Str::plural(class_basename($this->model)));
    }

    public function update(User $user, DataRequestResponse $dataRequestResponse): bool
    {
        return $dataRequestResponse->requestee_id === $user->id;
    }

    /**
     * Judging a response, moving its due date or giving it to someone else is for those who may
     * change the request. The answer itself stays with the requestee, see update().
     */
    public function review(User $user, DataRequestResponse $dataRequestResponse): bool
    {
        return $dataRequestResponse->dataRequest !== null && $user->can('update', $dataRequestResponse->dataRequest);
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
}
