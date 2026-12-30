<?php

namespace App\Services;

use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyAttachment;
use App\Models\SurveyQuestion;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;
use Throwable;

/**
 * Keeps a file question's attachment rows in step with the form, for the
 * internal survey, checklist and vendor survey response pages.
 *
 * The form state is client-controlled, so a submitted path is only attached
 * when this request stored it from a new upload into the field's own
 * directory, or when it is already attached to this answer. A stored file is
 * only deleted when it sits in that directory and no other row names it.
 */
class SurveyAttachmentSync
{
    /**
     * Paths in the dehydrated state that were not plain strings in the raw
     * state before getState() stored the uploads: the files this request saved.
     *
     * @return list<string>
     */
    public static function freshPaths(mixed $rawStateBefore, mixed $stateAfter): array
    {
        return array_values(array_diff(self::paths($stateAfter), self::paths($rawStateBefore)));
    }

    /**
     * Files that are no longer used are deleted after the commit: a rollback brings their rows back.
     *
     * @param  list<string>  $freshPaths  paths this request stored from new uploads
     */
    public static function sync(SurveyAnswer $answer, mixed $state, array $freshPaths, string $directory, ?int $uploadedBy): void
    {
        $disk = (string) config('filesystems.default');
        $submitted = self::paths($state);

        /** @var Collection<int, SurveyAttachment> $attachments */
        $attachments = SurveyAttachment::where('survey_answer_id', $answer->id)->get();
        $attachedPaths = $attachments->pluck('file_path')->all();
        $unusedFiles = [];

        foreach ($attachments as $attachment) {
            if (in_array($attachment->file_path, $submitted, true)) {
                continue;
            }

            // Rows copied before paths were checked can name another answer's
            // file. The earliest row for a path is its upload: removing it
            // removes the file and every later copy, so no copy inherits access.
            // Removing a copy removes only the copy.
            if ($attachment->isOriginalForPath()) {
                SurveyAttachment::query()
                    ->where('file_path', $attachment->file_path)
                    ->whereKeyNot($attachment->id)
                    ->get()
                    ->each->delete();

                if (self::isInDirectory($attachment->file_path, $directory)) {
                    $unusedFiles[] = $attachment->file_path;
                }
            }

            $attachment->delete();
        }

        DB::afterCommit(fn () => self::deleteUnusedFiles($unusedFiles));

        foreach ($submitted as $path) {
            if (in_array($path, $attachedPaths, true)
                || ! in_array($path, $freshPaths, true)
                || ! self::isInDirectory($path, $directory)
                || ! Storage::disk($disk)->exists($path)) {
                continue;
            }

            SurveyAttachment::create([
                'survey_answer_id' => $answer->id,
                'file_name' => basename($path),
                'file_path' => $path,
                'file_size' => Storage::disk($disk)->size($path),
                'uploaded_by' => $uploadedBy,
            ]);
        }
    }

    /**
     * Whether the path was uploaded for this survey's answer to this question.
     * Used as the FileUpload tamper guard's allow-list. A row copied from
     * another answer does not count, as in StoredFileAuthorizer.
     */
    public static function isAttached(Survey $survey, SurveyQuestion $question, string $path): bool
    {
        $original = SurveyAttachment::originalForPath($path);

        return $original !== null
            && SurveyAnswer::query()
                ->whereKey($original->survey_answer_id)
                ->where('survey_id', $survey->id)
                ->where('survey_question_id', $question->id)
                ->exists();
    }

    /**
     * The paths to load into the answer's file field. Copied rows are left out:
     * the tamper guard refuses them, so the field could never be submitted.
     *
     * @return list<string>
     */
    public static function formPaths(SurveyAnswer $answer): array
    {
        return SurveyAttachment::where('survey_answer_id', $answer->id)
            ->orderBy('id')
            ->get()
            ->filter(fn (SurveyAttachment $attachment): bool => $attachment->isOriginalForPath())
            ->pluck('file_path')
            ->values()
            ->all();
    }

    /**
     * Validate the comments and the file fields that hold a new upload, with the
     * rules they have on submit. A draft save skips the form's own validation, so
     * call this before it changes anything.
     *
     * @throws ValidationException
     */
    public static function validateDraft(Schema $form): void
    {
        $rules = [];
        $messages = [];
        $attributes = [];

        foreach ($form->getFlatFields() as $field) {
            $isNewUpload = $field instanceof FileUpload && self::countPendingUploads($field->getRawState()) > 0;
            $isComment = $field instanceof Textarea && str_starts_with($field->getName(), 'comment_');

            if (! $isNewUpload && ! $isComment) {
                continue;
            }

            $field->dehydrateValidationRules($rules);
            $field->dehydrateValidationMessages($messages);
            $field->dehydrateValidationAttributes($attributes);
        }

        if ($rules !== []) {
            $form->getLivewire()->validate($rules, $messages, $attributes);
        }
    }

    /**
     * Store a file question's upload without the check that other upload fields have. That one stops the
     * whole save; storeDraftUploads() and uploadsAreStored() look for the file and keep the other answers.
     */
    public static function storeUpload(FileUpload $component, TemporaryUploadedFile $file): ?string
    {
        return $component->saveUploadedFile($file);
    }

    /**
     * Delete stored files, except one that a record names. Their rows are already gone or were never
     * saved, so a storage failure is only reported.
     *
     * @param  list<string>  $paths
     */
    public static function deleteUnusedFiles(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if (app(StoredFileAuthorizer::class)->isNamedByAnotherRecord($path, null)) {
                    continue;
                }

                if (! self::disk()->delete($path)) {
                    throw new RuntimeException("The survey file {$path} could not be deleted.");
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Store the new uploads of all file questions for a draft save. When an upload cannot be stored, the
     * answer keeps its current files and the field shows an error.
     *
     * @return array<string, list<string>> the stored paths by field name, without the fields that failed
     */
    public static function storeDraftUploads(Survey $survey, Schema $form): array
    {
        $stored = [];

        foreach (self::fileFields($form) as $name => $field) {
            $before = $field->getRawState();

            if (self::countPendingUploads($before) > 0) {
                $field->saveUploadedFiles();
            }

            if (self::uploadsWereStored($before, $field->getRawState())) {
                $stored[$name] = self::freshPaths($before, $field->getRawState());
            } else {
                self::refuseUpload($form, $field, self::answerOf($survey, $name));
            }
        }

        return $stored;
    }

    /**
     * Check, after getState() and before a submit writes anything, that every
     * new upload is on the disk. When one is not, all file questions keep their
     * current files and each new upload has to be chosen again: its temporary
     * file is gone, and a stored one that no answer holds would be refused as a
     * forged path on the next submit.
     *
     * @param  array<string, mixed>  $rawStateBefore  the form state before getState() stored the uploads
     */
    public static function uploadsAreStored(Survey $survey, Schema $form, array $rawStateBefore): bool
    {
        $uploads = array_filter(
            self::fileFields($form),
            static fn (FileUpload $field): bool => self::countPendingUploads($rawStateBefore[$field->getName()] ?? null) > 0,
        );

        $allStored = collect($uploads)->every(
            static fn (FileUpload $field): bool => self::uploadsWereStored($rawStateBefore[$field->getName()], $field->getRawState()),
        );

        if ($allStored) {
            return true;
        }

        foreach ($uploads as $name => $field) {
            self::disk()->delete(self::freshPaths($rawStateBefore[$name], $field->getRawState()));
            self::refuseUpload($form, $field, self::answerOf($survey, $name));
        }

        return false;
    }

    /**
     * The disks do not throw and an upload returns its path either way, so look
     * for the files themselves before an old one is deleted.
     */
    private static function uploadsWereStored(mixed $before, mixed $after): bool
    {
        $stored = array_filter(self::freshPaths($before, $after), static fn (string $path): bool => self::disk()->exists($path));

        return count($stored) >= self::countPendingUploads($before);
    }

    /**
     * Put the answer's current files back in the field and show the error.
     */
    private static function refuseUpload(Schema $form, FileUpload $field, ?SurveyAnswer $answer): void
    {
        $field->rawState($answer === null ? [] : self::formPaths($answer));
        $form->getLivewire()->addError($field->getStatePath(), __('validation.uploaded', ['attribute' => $field->getValidationAttribute()]));
    }

    private static function answerOf(Survey $survey, string $fieldName): ?SurveyAnswer
    {
        return SurveyAnswer::query()
            ->where('survey_id', $survey->id)
            ->where('survey_question_id', (int) Str::after($fieldName, 'question_'))
            ->first();
    }

    private static function disk(): Filesystem
    {
        return Storage::disk((string) config('filesystems.default'));
    }

    /**
     * @return array<string, FileUpload> keyed by field name
     */
    private static function fileFields(Schema $form): array
    {
        $fields = [];

        foreach ($form->getFlatFields() as $field) {
            if ($field instanceof FileUpload) {
                $fields[$field->getName()] = $field;
            }
        }

        return $fields;
    }

    private static function countPendingUploads(mixed $state): int
    {
        return count(array_filter(Arr::wrap($state), static fn (mixed $file): bool => $file instanceof TemporaryUploadedFile));
    }

    public static function isInDirectory(string $path, string $directory): bool
    {
        return StoredFileAuthorizer::normalizePath($path) === $path
            && str_starts_with($path, $directory.'/');
    }

    /**
     * @return list<string>
     */
    private static function paths(mixed $state): array
    {
        return array_values(array_filter(
            Arr::wrap($state),
            static fn (mixed $path): bool => is_string($path) && $path !== '',
        ));
    }
}
