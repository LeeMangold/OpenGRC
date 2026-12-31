<?php

namespace App\Services;

use App\Enums\SurveyType;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * Keeps an import from changing the questions of a template that checklists have been made
 * from, as the pages of the template do. The checklists are answers to those questions.
 */
class LockedTemplateImportGuard
{
    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $data  the values to write, by column
     * @param  Model|null  $record  the record they are written to, null for a new one
     *
     * @throws InvalidArgumentException when the row would change a locked template
     */
    public function check(string $modelClass, array $data, ?Model $record): void
    {
        if (! is_a($modelClass, SurveyQuestion::class, true)) {
            return;
        }

        $question = ($record === null ? new $modelClass : clone $record)->fill(Arr::except($data, 'id'));

        // An export of all questions can be imported again.
        if (! $question->isDirty()) {
            return;
        }

        // The whole file is one transaction, so a plain read could miss what others changed since it
        // began. The locks show that, and a new checklist, which refers to the template, waits until
        // the import is done. The template the question leaves counts as well.
        $current = $record === null ? null : $record->newQuery()->lockForUpdate()->find($record->getKey());
        $ids = array_unique(array_filter([$current?->getAttribute('survey_template_id'), $question->getAttribute('survey_template_id')]));

        // No checklist is made from the template of another survey, so other imports need not wait for it.
        $others = SurveyTemplate::withTrashed()->whereKey($ids)->where('type', '!=', SurveyType::INTERNAL_CHECKLIST)->pluck('id')->all();
        $templates = SurveyTemplate::withTrashed()->lockForUpdate()->orderBy('id')->findMany(array_diff($ids, $others));

        if ($templates->contains(fn (SurveyTemplate $template): bool => $template->isLocked(lock: true))) {
            throw new InvalidArgumentException(__('checklist.template.form.items_locked.message'));
        }
    }
}
