<?php

namespace App\Services;

use App\Filament\Admin\Pages\Settings\ReportSettings;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyAttachment;
use App\Models\TrustCenterDocument;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Policies\ChecklistPolicy;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Kirschbaum\Commentions\CommentSubscription;

/**
 * Decides whether a user may read a stored file, by mapping its path to the
 * record that owns it and asking that record's policy.
 *
 * Every route that serves files from a disk by path (/app/priv-storage,
 * /media) goes through allows(). A path that maps to no owning record is
 * refused for everyone, Super Admin included.
 */
class StoredFileAuthorizer
{
    /**
     * The only folders survey and checklist answer uploads are stored in.
     */
    public const SURVEY_ATTACHMENT_DIRECTORIES = ['survey-attachments/', 'checklist-attachments/'];

    /**
     * Return the path in canonical form, or null when it is not a safe
     * relative path (empty, absolute, traversal, backslash, null byte) or an
     * unfinished copy.
     */
    public static function normalizePath(string $path): ?string
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return null;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, StoredPath::STAGING_PREFIX)) {
                return null;
            }
        }

        return $path;
    }

    public function allows(User $user, string $disk, string $path): bool
    {
        $path = self::normalizePath($path);

        if ($path === null) {
            return false;
        }

        if (preg_match('#^audit_reports/AuditReport-(\d+)\.pdf$#', $path, $matches) === 1) {
            return $this->canView($user, Audit::find((int) $matches[1]));
        }

        if (str_starts_with($path, 'exports/')) {
            // Audit evidence ZIPs. The audit in the path decides, never a row
            // that merely names the ZIP; the export job records every ZIP it
            // writes for that audit, without a response, so an unrecorded one
            // is refused.
            if (preg_match('#^exports/audit_(\d+)/[^/]+$#', $path, $matches) !== 1) {
                return false;
            }

            return $this->canView($user, Audit::find((int) $matches[1]))
                && $this->exactMatches(FileAttachment::where('audit_id', (int) $matches[1])->whereNull('data_request_response_id'), 'file_path', $path)->isNotEmpty();
        }

        if (preg_match('#^filament_exports/(\d+)/[^/]+$#', $path, $matches) === 1) {
            $export = Export::find((int) $matches[1]);

            return $export !== null
                && $export->file_disk === $disk
                && $export->user()->is($user);
        }

        if (StoredPath::isInside($path, StoredPath::VENDOR_DOCUMENTS)) {
            return $this->anyViewable($user, $this->exactMatches(VendorDocument::withTrashed(), 'file_path', $path));
        }

        if (StoredPath::isInside($path, StoredPath::TRUST_CENTER_DOCUMENTS)) {
            return $this->anyViewable($user, $this->exactMatches(TrustCenterDocument::withTrashed(), 'file_path', $path));
        }

        if (Str::startsWith($path, self::SURVEY_ATTACHMENT_DIRECTORIES)) {
            return $this->exactMatches(SurveyAttachment::query(), 'file_path', $path)
                ->contains(fn (SurveyAttachment $attachment): bool => $this->canViewSurveyAttachment($user, $attachment));
        }

        if (StoredPath::isInside($path, StoredPath::RESPONSE_IMAGES)) {
            return $this->canViewResponseImage($user, $path);
        }

        $imageOwner = RichTextImages::ownerOf($path);

        if ($imageOwner !== null) {
            // Rich text images. They are reachable before the record is saved,
            // and the text is client-written, so it cannot prove ownership; the
            // owners' policies are permission-only, so use the class rule.
            return Gate::forUser($user)->any(['viewAny', 'view', 'create', 'update'], $imageOwner)
                || $this->isShownWithResponse($user, $path);
        }

        if (StoredPath::isInside($path, StoredPath::APPLICATION_LOGOS)) {
            return $this->anyViewable($user, $this->arrayMatches(Application::withTrashed(), 'logo', $path));
        }

        if (StoredPath::isInside($path, StoredPath::VENDOR_LOGOS)) {
            return $this->anyViewable($user, $this->arrayMatches(Vendor::withTrashed(), 'logo', $path));
        }

        if (StoredPath::isInside($path, StoredPath::POLICY_DOCUMENTS)) {
            return $this->anyViewable($user, $this->exactMatches(Policy::withTrashed(), 'document_path', $path));
        }

        if (StoredPath::isInside($path, StoredPath::REPORT_ASSETS)) {
            // Same rule as the page that uploads the report logo. Its
            // canAccess() reads the authenticated user, so only answer for them.
            return Auth::user() instanceof User
                && Auth::user()->is($user)
                && ReportSettings::canAccess();
        }

        // Audit attachments (relation manager) are stored at the disk root under
        // the client's file name; data request and file attachment uploads are
        // stored under their own folders. All of them are recorded in
        // file_attachments.file_path.
        $attachments = $this->exactMatches(FileAttachment::query(), 'file_path', $path);

        if ($attachments->isNotEmpty()) {
            return $attachments->contains(fn (FileAttachment $attachment): bool => $this->canViewFileAttachment($user, $attachment));
        }

        // Asset images. Older ones are at the disk root too.
        return $this->anyViewable($user, $this->exactMatches(Asset::withTrashed(), 'image_url', $path));
    }

    /**
     * Whether any record but the given one names the file, deleted records
     * included. Covers every table allows() reads, and the files that a data
     * request lists.
     */
    public function isNamedByAnotherRecord(string $path, ?Model $except): bool
    {
        $owners = [
            $this->exactMatches(FileAttachment::query(), 'file_path', $path),
            $this->exactMatches(SurveyAttachment::query(), 'file_path', $path),
            $this->exactMatches(VendorDocument::withTrashed(), 'file_path', $path),
            $this->exactMatches(TrustCenterDocument::withTrashed(), 'file_path', $path),
            $this->exactMatches(Policy::withTrashed(), 'document_path', $path),
            $this->exactMatches(Asset::withTrashed(), 'image_url', $path),
            $this->arrayMatches(Application::withTrashed(), 'logo', $path),
            $this->arrayMatches(Vendor::withTrashed(), 'logo', $path),
            $this->arrayMatches(DataRequest::query(), 'files', $path),
        ];

        foreach ($owners as $records) {
            if ($records->contains(fn (Model $record): bool => ! $record->is($except))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Who may read a response depends on the response, and its text is
     * client-written, so naming an image proves nothing: the user must be
     * allowed to read every response that names it.
     */
    private function canViewResponseImage(User $user, string $path): bool
    {
        $responses = DataRequestResponse::whereRaw("response LIKE ? ESCAPE '!'", ['%'.$this->escapeLike($path).'%'])
            ->get()
            ->filter(fn (DataRequestResponse $response): bool => str_contains((string) $response->response, $path));

        return $responses->isNotEmpty()
            && $responses->every(fn (DataRequestResponse $response): bool => $this->canViewResponse($user, $response));
    }

    /**
     * The requestee may update the response without any read permission, and the
     * data request's pages show its responses.
     */
    private function canViewResponse(User $user, DataRequestResponse $response): bool
    {
        return Gate::forUser($user)->any(['view', 'update'], $response)
            || $this->canView($user, DataRequest::find($response->data_request_id));
    }

    /**
     * The response page shows a requestee, and users who follow the response or
     * were mentioned on it, the texts below without any other read permission.
     * The response is the requestee's to write, so it can't give access to the
     * images of another record type.
     */
    private function isShownWithResponse(User $user, string $path): bool
    {
        // Who could pass the policy, which decides below.
        $responses = DataRequestResponse::where(fn (Builder $query) => $query
            ->where('requestee_id', $user->id)
            ->orWhereIn('id', CommentSubscription::where('subscribable_type', DataRequestResponse::class)
                ->where('subscriber_type', User::class)
                ->where('subscriber_id', $user->id)
                ->select('subscribable_id'))
            ->orWhereHas('comments', fn (Builder $comments) => $comments->where('body', 'like', '%data-id="'.$user->id.'"%')));

        return $responses->lazyById()->contains(function (DataRequestResponse $response) use ($user, $path): bool {
            if (! Gate::forUser($user)->any(['view', 'update'], $response)) {
                return false;
            }

            $request = DataRequest::find($response->data_request_id);
            $items = $request === null ? collect() : $request->auditItems->concat([$request->auditItem]);
            $texts = [$request?->details];

            foreach ($items->pluck('auditable')->filter() as $auditable) {
                $texts[] = $auditable->getAttribute('details') ?? $auditable->getAttribute('description');

                if ($auditable instanceof Control) {
                    $texts = [...$texts, ...$auditable->implementations->pluck('details')];
                }
            }

            return collect($texts)->contains(fn (?string $text): bool => str_contains((string) $text, RichTextImages::url($path)));
        });
    }

    public function canViewSurveyAttachment(User $user, SurveyAttachment $attachment): bool
    {
        // A row that names a file outside the answer upload folders was not
        // made by an upload; never serve it.
        if (self::normalizePath($attachment->file_path) !== $attachment->file_path
            || ! Str::startsWith($attachment->file_path, self::SURVEY_ATTACHMENT_DIRECTORIES)) {
            return false;
        }

        // The real upload's row is always created first. A later row naming the
        // same file was copied from someone else's answer (forged before answer
        // paths were checked) and grants nothing.
        if (! $attachment->isOriginalForPath()) {
            return false;
        }

        $answer = SurveyAnswer::find($attachment->survey_answer_id);
        $survey = $answer === null ? null : Survey::withTrashed()->find($answer->survey_id);

        if ($survey === null) {
            return false;
        }

        if ($this->canView($user, $survey)) {
            return true;
        }

        // Checklists are Survey rows. Filament 4 ignores ChecklistResource's
        // $policy, so the Gate resolves SurveyPolicy; ask ChecklistPolicy too.
        return $survey->isChecklist() && app(ChecklistPolicy::class)->view($user, $survey);
    }

    public function canViewFileAttachment(User $user, FileAttachment $attachment): bool
    {
        $hasAudit = filled($attachment->audit_id);
        $hasResponse = filled($attachment->data_request_response_id);

        if (! $hasAudit && ! $hasResponse) {
            return $this->canView($user, $attachment);
        }

        $response = $hasResponse ? DataRequestResponse::find($attachment->data_request_response_id) : null;

        // Older versions kept the evidence of a deleted response. The audit no longer shows it.
        if ($hasResponse && $response === null) {
            return false;
        }

        if ($hasAudit && $this->canView($user, Audit::find($attachment->audit_id))) {
            return true;
        }

        return $response !== null && $this->canViewResponse($user, $response);
    }

    private function canView(User $user, ?Model $record): bool
    {
        return $record !== null && Gate::forUser($user)->allows('view', $record);
    }

    /**
     * @param  iterable<Model>  $records
     */
    private function anyViewable(User $user, iterable $records): bool
    {
        foreach ($records as $record) {
            if ($this->canView($user, $record)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rows whose column equals the path byte for byte. The database match is
     * re-checked in PHP because MySQL collations compare case-insensitively.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    private function exactMatches(Builder $query, string $column, string $path): Collection
    {
        return $query->where($column, $path)
            ->get()
            ->filter(fn (Model $record): bool => $record->getAttribute($column) === $path)
            ->values();
    }

    /**
     * Rows whose column, which is cast to an array, holds the path: as a string
     * or as a key or value of the array. So narrow by file name, written as
     * JSON writes it, and confirm exactly.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    private function arrayMatches(Builder $query, string $column, string $path): Collection
    {
        return $query->whereRaw("{$column} LIKE ? ESCAPE '!'", ['%'.$this->escapeLike(trim((string) json_encode(basename($path)), '"')).'%'])
            ->get()
            ->filter(function (Model $record) use ($column, $path): bool {
                $paths = Arr::wrap($record->getAttribute($column));

                return in_array($path, $paths, true) || array_key_exists($path, $paths);
            })
            ->values();
    }

    private function escapeLike(string $value): string
    {
        return Str::replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
