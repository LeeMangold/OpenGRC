<?php

namespace App\Policies;

use App\Models\SurveyTemplate;
use App\Models\User;
use Illuminate\Support\Str;

class SurveyTemplatePolicy
{
    protected string $model = SurveyTemplate::class;

    /**
     * The same hand-over as in SurveyPolicy, for the templates of checklists.
     */
    public function before(User $user, string $ability, mixed $template = null): ?bool
    {
        return $template instanceof SurveyTemplate && $template->isChecklist()
            ? app(ChecklistTemplatePolicy::class)->{$ability}($user, $template)
            : null;
    }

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

    public function restore(User $user): bool
    {
        return $user->can('Delete '.Str::plural(class_basename($this->model)));
    }

    public function forceDelete(User $user): bool
    {
        return $user->can('Delete '.Str::plural(class_basename($this->model)));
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
