<?php

namespace App\Models;

use App\Casts\SanitizedHtml;
use App\Enums\ChecklistApprovalRefusal;
use App\Enums\SurveyStatus;
use App\Enums\SurveyType;
use App\Exceptions\ChecklistApprovalRefusedException;
use App\Models\Concerns\Approvable;
use App\Services\HtmlSanitizerService;
use App\Services\VendorSurveyAccess;
use Closure;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Survey extends Model
{
    use Approvable, HasFactory, LogsActivity, SoftDeletes;

    /**
     * Relations that are part of a checklist itself: its template, questions, answers and approval.
     * Anyone who may view the checklist may see them.
     *
     * @var list<string>
     */
    public const CHECKLIST_OWNED_RELATIONS = ['template', 'template.questions', 'answers', 'latestApproval'];

    /**
     * What a person decides about a checklist. An approval is for these values and the answers.
     *
     * @var list<string>
     */
    private const APPROVED_ATTRIBUTES = ['type', 'survey_template_id', 'title', 'description', 'status', 'assigned_to_id', 'approver_id', 'due_date'];

    protected $fillable = [
        'survey_template_id',
        'title',
        'description',
        'status',
        'type',
        'respondent_email',
        'respondent_name',
        'assigned_to_id',
        'approver_id',
        'vendor_id',
        'due_date',
        'expiration_date',
        'access_token',
        'completed_at',
        'created_by_id',
        'risk_score',
        'risk_score_calculated_at',
    ];

    /**
     * Kept out of API responses, form state, exports and imports.
     *
     * @var list<string>
     */
    protected $hidden = ['access_token'];

    protected $casts = [
        'status' => SurveyStatus::class,
        'type' => SurveyType::class,
        'due_date' => 'date',
        'expiration_date' => 'date',
        'completed_at' => 'datetime',
        'risk_score' => 'integer',
        'risk_score_calculated_at' => 'datetime',
        'description' => SanitizedHtml::class,
    ];

    protected static function booted(): void
    {
        static::creating(function (Survey $survey) {
            if (empty($survey->access_token)) {
                $survey->access_token = Str::random(64);
            }
        });

        // Every way to complete a survey says when, also one that only changes the status. A new
        // record that comes with an empty time, such as an imported one, keeps it empty.
        static::saving(function (Survey $survey) {
            $timeIsGivenEmpty = ! $survey->exists && array_key_exists('completed_at', $survey->getAttributes());

            if ($survey->isDirty('status') && $survey->status === SurveyStatus::COMPLETED
                && $survey->completed_at === null && ! $timeIsGivenEmpty) {
                $survey->completed_at = now();
            }
        });

        // The token link always leads to the current respondent, so whoever had it before must lose it
        static::updating(function (Survey $survey) {
            $respondentChanged = VendorSurveyAccess::normalizeEmail($survey->getOriginal('respondent_email'))
                !== VendorSurveyAccess::normalizeEmail($survey->respondent_email);

            if ($respondentChanged || $survey->isDirty('vendor_id')) {
                $survey->access_token = Str::random(64);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        if (! $this->exists || ! $this->changesWhatIsApproved()) {
            return parent::save($options);
        }

        $saved = self::changeContent($this->getKey(), fn (): bool => parent::save($options));
        $this->unsetRelation('latestApproval');

        return $saved;
    }

    private function changesWhatIsApproved(): bool
    {
        foreach (array_intersect(self::APPROVED_ATTRIBUTES, array_keys($this->getDirty())) as $attribute) {
            $old = $this->getRawOriginal($attribute);
            $new = $this->getAttributes()[$attribute];
            $isTheSame = (blank($old) && blank($new))
                || ($attribute === 'description' && $new === self::descriptionAsEdited($old));

            if (! $isTheSame) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the edit page saves for this description if nobody touches it. The editor puts plain text
     * in a paragraph, for example. It does so when the page opens and again when it is saved.
     */
    private static function descriptionAsEdited(?string $html): string
    {
        foreach (range(1, 2) as $time) {
            $html = blank($html) ? '<p></p>' : RichContentRenderer::make($html)->getEditor()->getHTML();
        }

        return app(HtmlSanitizerService::class)->sanitize($html);
    }

    /**
     * Make a change to what is approved about a checklist: the checklist itself, an answer or
     * an attachment. The approval it had stays on record, but no longer counts. The checklist is
     * locked first, as in approveChecklist(), so it is approved either before or after the change.
     * Other surveys are changed without that.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $change
     * @return TResult
     */
    public static function changeContent(?int $surveyId, Closure $change): mixed
    {
        return DB::transaction(function () use ($surveyId, $change): mixed {
            $checklist = static::withTrashed()->where('type', SurveyType::INTERNAL_CHECKLIST)->lockForUpdate()->find($surveyId);
            $result = $change();
            $checklist?->approvals()->whereNull('cleared_at')->update(['cleared_at' => now()]);

            return $result;
        });
    }

    /**
     * Tells whether what is approved about this checklist, as saved now, is still the same later.
     */
    public function contentFingerprint(): string
    {
        $answers = $this->answers()->with('attachments')->orderBy('survey_question_id')->orderBy('id')->get();

        return hash('sha256', serialize([
            static::withTrashed()->toBase()->where('id', $this->getKey())->first(self::APPROVED_ATTRIBUTES),
            // A checklist without a title is shown with the one of its template.
            $this->template()->value('title'),
            $answers->map(fn (SurveyAnswer $answer): array => [
                $answer->survey_question_id,
                $answer->getRawOriginal('answer_value'),
                $answer->comment,
                $answer->attachments->sortBy('id')->map->only(['id', 'file_name', 'file_path'])->values()->all(),
            ])->all(),
        ]));
    }

    /**
     * @return BelongsTo<SurveyTemplate, $this>
     */
    public function template(): BelongsTo
    {
        // A survey keeps the questions of a template that was deleted later.
        return $this->belongsTo(SurveyTemplate::class, 'survey_template_id')->withTrashed();
    }

    public function answers(): HasMany
    {
        return $this->hasMany(SurveyAnswer::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * Scope a query to only include checklists made from a checklist template. One made
     * from another template (possible before the template was checked on create) would
     * expose that template's title and questions as its own.
     */
    public function scopeChecklists(Builder $query): Builder
    {
        return $query->where('type', SurveyType::INTERNAL_CHECKLIST)
            ->whereIn('survey_template_id', SurveyTemplate::withTrashed()
                ->where('type', SurveyType::INTERNAL_CHECKLIST)
                ->select('id'));
    }

    /**
     * An unsaved checklist, to ask the policy about checklists in general.
     */
    public static function emptyChecklist(): self
    {
        return new self(['type' => SurveyType::INTERNAL_CHECKLIST]);
    }

    /**
     * Check if this survey is a checklist.
     */
    public function isChecklist(): bool
    {
        return $this->type === SurveyType::INTERNAL_CHECKLIST;
    }

    /**
     * Why this user cannot approve this checklist now, or null if they can. The web page, the
     * API and MCP all decide with it. A Super Admin has every permission, but is only the
     * approver of a checklist that names them.
     */
    public function approvalRefusal(?User $user): ?ChecklistApprovalRefusal
    {
        return match (true) {
            ! $user?->can('Update Checklists') => ChecklistApprovalRefusal::NO_PERMISSION,
            ! $this->canBeApprovedBy($user) => ChecklistApprovalRefusal::NOT_THE_APPROVER,
            $this->status !== SurveyStatus::COMPLETED => ChecklistApprovalRefusal::NOT_COMPLETED,
            $this->isApproved() => ChecklistApprovalRefusal::ALREADY_APPROVED,
            default => null,
        };
    }

    /**
     * Approve this checklist, once. The checklist is locked and checked again, because it may
     * have changed or been approved since it was loaded.
     *
     * @param  string|null  $reviewed  the contentFingerprint() of what the approver was shown, if it is known
     *
     * @throws ChecklistApprovalRefusedException
     */
    public function approveChecklist(User $user, string $signature, ?string $notes = null, ?string $reviewed = null): Approval
    {
        return DB::transaction(function () use ($user, $signature, $notes, $reviewed): Approval {
            $checklist = static::query()->lockForUpdate()->findOrFail($this->getKey());
            $refusal = $checklist->approvalRefusal($user);

            if ($refusal === null && $reviewed !== null && $reviewed !== $checklist->contentFingerprint()) {
                $refusal = ChecklistApprovalRefusal::CHANGED;
            }

            if ($refusal !== null) {
                throw new ChecklistApprovalRefusedException($refusal);
            }

            return $checklist->approve($user, $signature, $notes);
        });
    }

    public function getDisplayTitleAttribute(): string
    {
        return $this->title ?? $this->template?->title ?? 'Untitled Survey';
    }

    public function getRespondentDisplayAttribute(): string
    {
        if ($this->respondent_name && $this->respondent_email) {
            return "{$this->respondent_name} ({$this->respondent_email})";
        }

        return $this->respondent_name ?? $this->respondent_email ?? $this->assignedTo?->name ?? '-';
    }

    public function getProgressAttribute(): int
    {
        // Use eager-loaded counts if available, otherwise fall back to queries
        $totalQuestions = $this->template?->questions_count
            ?? $this->template?->questions()->count()
            ?? 0;

        if ($totalQuestions === 0) {
            return 0;
        }

        $answeredQuestions = $this->answered_questions_count
            ?? $this->answers()->whereNotNull('answer_value')->count();

        return (int) round(($answeredQuestions / $totalQuestions) * 100);
    }

    public function getRequiredProgressAttribute(): int
    {
        $requiredQuestions = $this->template?->questions()->where('is_required', true)->count() ?? 0;

        if ($requiredQuestions === 0) {
            return 100;
        }

        $requiredQuestionIds = $this->template->questions()
            ->where('is_required', true)
            ->pluck('id');

        $answeredRequiredQuestions = $this->answers()
            ->whereIn('survey_question_id', $requiredQuestionIds)
            ->whereNotNull('answer_value')
            ->count();

        return (int) round(($answeredRequiredQuestions / $requiredQuestions) * 100);
    }

    public function isExpired(): bool
    {
        return $this->due_date && $this->due_date->isPast() && $this->status !== SurveyStatus::COMPLETED;
    }

    public function isLinkExpired(): bool
    {
        return $this->expiration_date && $this->expiration_date->endOfDay()->isPast();
    }

    /**
     * Whether only staff fill this in: a checklist, or a survey with an assignee and no respondent.
     */
    public function isInternal(): bool
    {
        return $this->isChecklist() || ($this->assigned_to_id !== null && empty($this->respondent_email));
    }

    /**
     * Scope a query to the surveys that are not isInternal(), which a vendor may answer.
     */
    public function scopeExternal(Builder $query): Builder
    {
        return $query->where('type', '!=', SurveyType::INTERNAL_CHECKLIST)
            ->where(fn (Builder $query) => $query->whereNull('assigned_to_id')->orWhere('respondent_email', '!=', ''));
    }

    /**
     * Get a magic link URL for vendors to respond to this survey.
     * This is a signed URL that auto-logs in the vendor and redirects to the survey.
     *
     * @param  int|null  $expiryHours  Hours until link expires (default from settings)
     */
    public function getPublicUrl(?int $expiryHours = null): string
    {
        $expiryHours = $expiryHours ?? (int) setting('vendor_portal.magic_link_expiry_hours', 48);

        return URL::temporarySignedRoute(
            'vendor.survey.magic-link',
            now()->addHours($expiryHours),
            ['survey' => $this->id, 'respondent' => VendorSurveyAccess::respondentKey($this)]
        );
    }

    /**
     * Get the direct Vendor panel URL (requires vendor authentication).
     */
    public function getVendorPanelUrl(): string
    {
        return route('filament.vendor.resources.surveys.respond', ['record' => $this->id]);
    }

    /**
     * Get the legacy public URL using access token (for backwards compatibility).
     */
    public function getLegacyPublicUrl(): string
    {
        return url('/survey/'.$this->access_token);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['title', 'status', 'type', 'respondent_email', 'respondent_name', 'assigned_to_id', 'approver_id', 'due_date', 'expiration_date', 'completed_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    public function isVendorAssessment(): bool
    {
        return $this->type === SurveyType::VENDOR_ASSESSMENT || $this->type === null;
    }
}
