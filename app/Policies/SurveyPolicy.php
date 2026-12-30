<?php

namespace App\Policies;

use App\Models\Survey;
use App\Models\User;
use App\Models\VendorUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;

class SurveyPolicy
{
    protected string $model = Survey::class;

    /**
     * A checklist is a survey with permissions of its own, so its policy decides about it. An empty
     * checklist asks about checklists in general, such as whether the user may list or create them.
     */
    public function before(Authenticatable $user, string $ability, mixed $survey = null): ?bool
    {
        return $user instanceof User && $survey instanceof Survey && $survey->isChecklist()
            ? app(ChecklistPolicy::class)->{$ability}($user, $survey)
            : null;
    }

    public function viewAny(Authenticatable $user): bool
    {
        // VendorUsers can view their own surveys (handled by resource query scope)
        if ($user instanceof VendorUser) {
            return true;
        }

        return $user->can('List '.Str::plural(class_basename($this->model)));
    }

    public function view(Authenticatable $user, Survey $survey): bool
    {
        // VendorUsers can view surveys assigned to their vendor OR where they are the confirmed respondent
        if ($user instanceof VendorUser) {
            return $user->canAccessSurvey($survey);
        }

        return $user->can('Read '.Str::plural(class_basename($this->model)));
    }

    public function create(Authenticatable $user): bool
    {
        // VendorUsers cannot create surveys
        if ($user instanceof VendorUser) {
            return false;
        }

        return $user->can('Create '.Str::plural(class_basename($this->model)));
    }

    public function update(Authenticatable $user, Survey $survey): bool
    {
        // VendorUsers can update (respond to) surveys assigned to their vendor OR where they are the confirmed respondent
        if ($user instanceof VendorUser) {
            return $user->canAccessSurvey($survey);
        }

        return $user->can('Update '.Str::plural(class_basename($this->model)));
    }

    public function delete(Authenticatable $user): bool
    {
        // VendorUsers cannot delete surveys
        if ($user instanceof VendorUser) {
            return false;
        }

        return $user->can('Delete '.Str::plural(class_basename($this->model)));
    }

    public function restore(Authenticatable $user): bool
    {
        // VendorUsers cannot restore surveys
        if ($user instanceof VendorUser) {
            return false;
        }

        return $user->can('Delete '.Str::plural(class_basename($this->model)));
    }

    public function forceDelete(Authenticatable $user): bool
    {
        // VendorUsers cannot force delete surveys
        if ($user instanceof VendorUser) {
            return false;
        }

        return $user->can('Delete '.Str::plural(class_basename($this->model)));
    }

    public function deleteAny(Authenticatable $user): bool
    {
        return $this->delete($user);
    }

    public function restoreAny(Authenticatable $user): bool
    {
        return $this->restore($user);
    }

    public function forceDeleteAny(Authenticatable $user): bool
    {
        return $this->forceDelete($user);
    }
}
