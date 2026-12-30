<?php

namespace App\Services;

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

        // The template the question leaves counts as well.
        $templates = SurveyTemplate::withTrashed()->findMany(array_filter([
            $question->getRawOriginal('survey_template_id'),
            $question->getAttribute('survey_template_id'),
        ]));

        if ($templates->contains(fn (SurveyTemplate $template): bool => $template->isLocked())) {
            throw new InvalidArgumentException(__('checklist.template.form.items_locked.message'));
        }
    }
}
