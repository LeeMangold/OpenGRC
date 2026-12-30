<?php

namespace App\Services;

use App\Models\Survey;
use App\Models\SurveyTemplate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * Keeps an import from giving a checklist the template of another survey, or another survey the
 * template of a checklist, as the pages of both do. Each has permissions of its own.
 */
class SurveyTemplateImportGuard
{
    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $data  the values to write, by column
     * @param  Model|null  $record  the record they are written to, null for a new one
     *
     * @throws InvalidArgumentException when the survey would get a template of the other kind
     */
    public function check(string $modelClass, array $data, ?Model $record): void
    {
        if (! is_a($modelClass, Survey::class, true)) {
            return;
        }

        $survey = ($record instanceof Survey ? clone $record : new Survey)->fill(Arr::except($data, 'id'));

        // An export of all surveys can be imported again, whatever template they have.
        if (! $survey->isDirty('survey_template_id')) {
            return;
        }

        // The lock also shows a template that was made since the import began.
        $template = SurveyTemplate::withTrashed()->sharedLock()->find($survey->survey_template_id);

        // One answer for both, or it would say which ids exist.
        if ($template === null || $template->isChecklist() !== $survey->isChecklist()) {
            throw new InvalidArgumentException('The survey template was not found, or it is not for this type of survey.');
        }
    }
}
