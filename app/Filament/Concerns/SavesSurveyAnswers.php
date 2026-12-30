<?php

namespace App\Filament\Concerns;

use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Services\SurveyAttachmentSync;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * For the pages that answer a survey or checklist.
 *
 * A page can be open for hours while someone else finishes the record, so each save looks at the record as
 * it is now. The record is locked while the answers, attachments and status are saved together. The lock on
 * the survey comes first, as in Survey::changeContent() and Survey::approveChecklist().
 */
trait SavesSurveyAnswers
{
    /**
     * Whether the user may answer this survey, whatever its status is.
     */
    abstract protected function mayRespond(Survey $survey): bool;

    /**
     * @return list<SurveyStatus>
     */
    abstract protected function openStatuses(): array;

    abstract protected function cannotModifyNotice(): Notification;

    abstract protected function requiredMissingNotice(): Notification;

    abstract protected function attachmentDirectory(): string;

    abstract protected function attachmentUploader(): ?int;

    /**
     * The surveys this page is for.
     *
     * @return Builder<Survey>
     */
    protected function surveys(): Builder
    {
        return Survey::query();
    }

    /**
     * Open text questions with a weight are scored by a person.
     */
    protected function statusAfterSubmit(Survey $survey): SurveyStatus
    {
        $requiresManualScoring = $survey->template->questions()
            ->whereIn('question_type', [QuestionType::TEXT, QuestionType::LONG_TEXT])
            ->where('risk_weight', '>', 0)
            ->exists();

        return $requiresManualScoring ? SurveyStatus::PENDING_SCORING : SurveyStatus::COMPLETED;
    }

    /**
     * The survey of this page, for a user who may answer it.
     */
    protected function authorizedRecord(): Survey
    {
        $survey = $this->record;

        abort_unless($survey instanceof Survey && $this->mayRespond($survey), 403);

        return $survey;
    }

    /**
     * Check that the user may answer the survey and that it is still open. If it is not, the page
     * says so and goes to the survey.
     */
    protected function ensureCanRespond(): bool
    {
        $survey = $this->authorizedRecord();

        if (in_array($survey->status, $this->openStatuses(), true)) {
            return true;
        }

        $this->cannotModifyNotice()->send();
        $this->redirect(static::getResource()::getUrl('view', ['record' => $survey]));

        return false;
    }

    /**
     * Save the answers as they are in the form. An upload that cannot be stored shows an error, and
     * the other answers are saved.
     */
    protected function saveDraft(): bool
    {
        if (! $this->ensureCanRespond()) {
            return false;
        }

        // Refuse a bad new upload or a comment that is too long before anything is saved or deleted.
        SurveyAttachmentSync::validateDraft($this->form);

        $uploads = SurveyAttachmentSync::storeDraftUploads($this->authorizedRecord(), $this->form);

        return $this->saveAnswers((array) $this->form->getRawState(), $uploads, fn (): array => ['status' => SurveyStatus::IN_PROGRESS]);
    }

    /**
     * Save the answers and complete the survey, if the form is valid.
     */
    protected function saveSubmission(): bool
    {
        if (! $this->ensureCanRespond()) {
            return false;
        }

        // Raw form state (statePath 'data') before getState() stores new uploads,
        // to tell the stored uploads apart from paths the client submitted.
        $rawState = $this->data ?? [];
        $data = $this->form->getState();
        $survey = $this->authorizedRecord();

        if (! SurveyAttachmentSync::uploadsAreStored($survey, $this->form, $rawState)) {
            return false;
        }

        $uploads = [];

        foreach ($survey->template->questions as $question) {
            $value = $data["question_{$question->id}"] ?? null;

            if ($question->is_required && ($value === null || $value === '' || $value === [])) {
                $this->requiredMissingNotice()->send();

                return false;
            }

            if ($question->question_type === QuestionType::FILE) {
                $uploads["question_{$question->id}"] = SurveyAttachmentSync::freshPaths($rawState["question_{$question->id}"] ?? null, $value);
            }
        }

        return $this->saveAnswers($data, $uploads, fn (Survey $survey): array => [
            'status' => $this->statusAfterSubmit($survey),
            'completed_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, list<string>>  $uploads  the files this request stored, for each file question whose attachments follow the form
     * @param  callable(Survey): array<string, mixed>  $surveyValues
     */
    private function saveAnswers(array $data, array $uploads, callable $surveyValues): bool
    {
        $id = $this->authorizedRecord()->getKey();
        $isSaved = false;

        try {
            $isSaved = DB::transaction(function () use ($id, $data, $uploads, $surveyValues): bool {
                // This has to be the first query of the transaction. MySQL shows the later ones the data as
                // it was at the first read that takes no lock.
                $survey = $this->surveys()->lockForUpdate()->findOrFail($id);
                $this->record = $survey;

                if (! $this->ensureCanRespond()) {
                    return false;
                }

                foreach ($survey->template->questions as $question) {
                    $fieldName = "question_{$question->id}";
                    $isFile = $question->question_type === QuestionType::FILE;

                    $answer = SurveyAnswer::updateOrCreate(
                        ['survey_id' => $survey->id, 'survey_question_id' => $question->id],
                        [
                            // Files are in the attachments table.
                            'answer_value' => $isFile ? null : ($data[$fieldName] ?? null),
                            // Without a comment field, the one that the answer already has stays.
                            ...($question->allow_comments ? ['comment' => $data["comment_{$question->id}"] ?? null] : []),
                        ],
                    );

                    if ($isFile && isset($uploads[$fieldName])) {
                        SurveyAttachmentSync::sync($answer, $data[$fieldName] ?? null, $uploads[$fieldName], $this->attachmentDirectory(), $this->attachmentUploader());
                    }
                }

                return $survey->update($surveyValues($survey));
            });
        } finally {
            if (! $isSaved) {
                SurveyAttachmentSync::deleteUnusedFiles(array_merge(...array_values($uploads)));
            }
        }

        return $isSaved;
    }
}
