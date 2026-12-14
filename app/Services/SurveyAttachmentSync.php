<?php

namespace App\Services;

use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyAttachment;
use App\Models\SurveyQuestion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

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
     * @param  list<string>  $freshPaths  paths this request stored from new uploads
     */
    public static function sync(SurveyAnswer $answer, mixed $state, array $freshPaths, string $directory, ?int $uploadedBy): void
    {
        $disk = (string) config('filesystems.default');
        $submitted = self::paths($state);

        /** @var Collection<int, SurveyAttachment> $attachments */
        $attachments = SurveyAttachment::where('survey_answer_id', $answer->id)->get();
        $attachedPaths = $attachments->pluck('file_path')->all();

        foreach ($attachments as $attachment) {
            if (in_array($attachment->file_path, $submitted, true)) {
                continue;
            }

            // Rows copied before paths were checked can name another answer's
            // file. The earliest row for a path is its upload: removing it
            // removes the file and every later copy, so no copy inherits access.
            // Removing a copy removes only the copy.
            $isOriginal = ! SurveyAttachment::query()
                ->where('file_path', $attachment->file_path)
                ->where('id', '<', $attachment->id)
                ->exists();

            if ($isOriginal) {
                SurveyAttachment::query()
                    ->where('file_path', $attachment->file_path)
                    ->whereKeyNot($attachment->id)
                    ->delete();

                if (self::isInDirectory($attachment->file_path, $directory)) {
                    Storage::disk($disk)->delete($attachment->file_path);
                }
            }

            $attachment->delete();
        }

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
     * Whether the path is already attached to this survey's answer to this
     * question. Used as the FileUpload tamper guard's allow-list.
     */
    public static function isAttached(Survey $survey, SurveyQuestion $question, string $path): bool
    {
        return SurveyAttachment::query()
            ->where('file_path', $path)
            ->whereIn('survey_answer_id', SurveyAnswer::query()
                ->select('id')
                ->where('survey_id', $survey->id)
                ->where('survey_question_id', $question->id))
            ->exists();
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
