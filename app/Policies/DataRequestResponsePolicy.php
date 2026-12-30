<?php

namespace App\Policies;

use App\Models\DataRequestResponse;
use App\Models\User;
use Illuminate\Support\Str;
use Kirschbaum\Commentions\CommentSubscription;

class DataRequestResponsePolicy
{
    protected string $model = DataRequestResponse::class;

    public function viewAny(User $user): bool
    {
        return $user->can('List '.Str::plural(class_basename($this->model)));
    }

    public function view(User $user, DataRequestResponse $dataRequestResponse): bool
    {
        if ($user->hasRole('Super Admin')) {
            return true;
        }

        if (! $user->can('Read '.Str::plural(class_basename($this->model)))) {
            return false;
        }

        // User is the requestee
        if ($dataRequestResponse->requestee_id === $user->id) {
            return true;
        }

        // User is subscribed (tagged/following) to this response
        if ($this->isSubscribed($user, $dataRequestResponse)) {
            return true;
        }

        // User was mentioned in a comment on this response
        if ($this->wasMentioned($user, $dataRequestResponse)) {
            return true;
        }

        return false;
    }

    protected function isSubscribed(User $user, DataRequestResponse $dataRequestResponse): bool
    {
        return CommentSubscription::where('subscribable_type', DataRequestResponse::class)
            ->where('subscribable_id', $dataRequestResponse->id)
            ->where('subscriber_type', User::class)
            ->where('subscriber_id', $user->id)
            ->exists();
    }

    protected function wasMentioned(User $user, DataRequestResponse $dataRequestResponse): bool
    {
        return $dataRequestResponse->comments()
            ->where('body', 'like', '%data-id="'.$user->id.'"%')
            ->exists();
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
