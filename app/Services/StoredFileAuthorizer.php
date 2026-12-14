<?php

namespace App\Services;

use App\Filament\Admin\Pages\Settings\ReportSettings;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\Program;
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
     * relative path (empty, absolute, traversal, backslash, null byte).
     */
    public static function normalizePath(string $path): ?string
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return null;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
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

        if (preg_match('#^filament_exports/(\d+)/[^/]+$#', $path, $matches) === 1) {
            $export = Export::find((int) $matches[1]);

            return $export !== null
                && $export->file_disk === $disk
                && $export->user()->is($user);
        }

        if (str_starts_with($path, 'vendor-documents/')) {
            return $this->anyViewable($user, $this->exactMatches(VendorDocument::withTrashed(), 'file_path', $path));
        }

        if (str_starts_with($path, 'trust-center-documents/')) {
            return $this->anyViewable($user, $this->exactMatches(TrustCenterDocument::withTrashed(), 'file_path', $path));
        }

        if (Str::startsWith($path, self::SURVEY_ATTACHMENT_DIRECTORIES)) {
            return $this->exactMatches(SurveyAttachment::query(), 'file_path', $path)
                ->contains(fn (SurveyAttachment $attachment): bool => $this->canViewSurveyAttachment($user, $attachment));
        }

        if (str_starts_with($path, 'ssp-uploads/')) {
            // Program description images. They are reachable before the program
            // is saved, and a description is client-written, so it cannot prove
            // ownership; ProgramPolicy is permission-only, so use the class rule.
            return Gate::forUser($user)->any(['viewAny', 'view', 'create', 'update'], Program::class);
        }

        if (str_starts_with($path, 'application-logos/')) {
            return $this->anyViewable($user, $this->logoOwners(Application::withTrashed(), $path));
        }

        if (str_starts_with($path, 'vendor-logos/')) {
            return $this->anyViewable($user, $this->logoOwners(Vendor::withTrashed(), $path));
        }

        if (str_starts_with($path, 'policies/')) {
            return $this->anyViewable($user, $this->exactMatches(Policy::query(), 'document_path', $path));
        }

        if (str_starts_with($path, 'report-assets/')) {
            // Same rule as the page that uploads the report logo. Its
            // canAccess() reads the authenticated user, so only answer for them.
            return Auth::user() instanceof User
                && Auth::user()->is($user)
                && ReportSettings::canAccess();
        }

        // Audit attachments (relation manager) are stored at the disk root under
        // the client's file name; data request and file attachment uploads and the
        // audit evidence export ZIPs are stored under their own folders. All of
        // them are recorded in file_attachments.file_path.
        $attachments = $this->exactMatches(FileAttachment::query(), 'file_path', $path);

        if ($attachments->isNotEmpty()) {
            return $attachments->contains(fn (FileAttachment $attachment): bool => $this->canViewFileAttachment($user, $attachment));
        }

        // Asset images use Filament's default directory (the disk root).
        return $this->anyViewable($user, $this->exactMatches(Asset::query(), 'image_url', $path));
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
        if (! $this->isFirstRowForPath($attachment)) {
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

    private function isFirstRowForPath(SurveyAttachment $attachment): bool
    {
        $firstId = $this->exactMatches(SurveyAttachment::query(), 'file_path', $attachment->file_path)->min('id');

        return $firstId === $attachment->id;
    }

    public function canViewFileAttachment(User $user, FileAttachment $attachment): bool
    {
        $hasAudit = filled($attachment->audit_id);
        $hasResponse = filled($attachment->data_request_response_id);

        if (! $hasAudit && ! $hasResponse) {
            return $this->canView($user, $attachment);
        }

        if ($hasAudit && $this->canView($user, Audit::find($attachment->audit_id))) {
            return true;
        }

        if (! $hasResponse) {
            return false;
        }

        $response = DataRequestResponse::find($attachment->data_request_response_id);

        // The data request's view page lists its responses' attachments.
        return $response !== null
            && ($this->canView($user, $response) || $this->canView($user, DataRequest::find($response->data_request_id)));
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
     * The logo column is cast to an array and may hold the path as a string or
     * as a key or value of a map, so narrow by file name and confirm exactly.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    private function logoOwners(Builder $query, string $path): Collection
    {
        return $query->whereRaw("logo LIKE ? ESCAPE '!'", ['%'.$this->escapeLike(basename($path)).'%'])
            ->get()
            ->filter(function (Model $record) use ($path): bool {
                $logo = Arr::wrap($record->getAttribute('logo'));

                return in_array($path, $logo, true) || array_key_exists($path, $logo);
            })
            ->values();
    }

    private function escapeLike(string $value): string
    {
        return Str::replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
