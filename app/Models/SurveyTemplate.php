<?php

namespace App\Models;

use App\Casts\SanitizedHtml;
use App\Enums\RecurrenceFrequency;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Support\ColumnRange;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class SurveyTemplate extends Model
{
    use HasFactory, LogsActivity, SoftDeletes;

    /**
     * Relations that are part of a checklist template itself. Anyone who may view the
     * template may see them.
     *
     * @var list<string>
     */
    public const CHECKLIST_OWNED_RELATIONS = ['questions'];

    protected $fillable = [
        'title',
        'description',
        'status',
        'type',
        'created_by_id',
        'default_assignee_id',
        'recurrence_frequency',
        'recurrence_interval',
        'recurrence_day_of_week',
        'recurrence_day_of_month',
        'last_checklist_generated_at',
        'next_checklist_due_at',
    ];

    protected $casts = [
        'status' => SurveyTemplateStatus::class,
        'type' => SurveyType::class,
        'recurrence_frequency' => RecurrenceFrequency::class,
        'recurrence_interval' => 'integer',
        'recurrence_day_of_week' => 'integer',
        'recurrence_day_of_month' => 'integer',
        'last_checklist_generated_at' => 'datetime',
        'next_checklist_due_at' => 'datetime',
        'description' => SanitizedHtml::class,
    ];

    protected static function booted(): void
    {
        // Deleting it would take the questions away from its checklists, also from the signed ones.
        static::deleting(fn (SurveyTemplate $template): ?bool => $template->isLocked() ? false : null);
    }

    /**
     * @return HasMany<SurveyQuestion, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(SurveyQuestion::class)->orderBy('sort_order');
    }

    /**
     * @return HasMany<Survey, $this>
     */
    public function surveys(): HasMany
    {
        return $this->hasMany(Survey::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function defaultAssignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'default_assignee_id');
    }

    /**
     * The validation rules for the values of a checklist template that the API and MCP can
     * write, besides its title.
     *
     * @param  int|null  $currentAssigneeId  the assignee the template already has
     * @return array<string, list<mixed>>
     */
    public static function checklistRules(?int $currentAssigneeId = null): array
    {
        return [
            'description' => ['nullable', 'string'],
            'status' => ['sometimes', 'string', Rule::enum(SurveyTemplateStatus::class)],
            'default_assignee_id' => ['nullable', 'integer', User::assignableRule($currentAssigneeId)],
            'recurrence_frequency' => ['nullable', 'string', Rule::enum(RecurrenceFrequency::class)],
            'recurrence_interval' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'recurrence_day_of_week' => ['nullable', 'integer', 'min:0', 'max:6'],
            'recurrence_day_of_month' => ['nullable', 'integer', 'min:1', 'max:31'],
        ];
    }

    /**
     * Scope a query to only include checklist templates.
     */
    public function scopeChecklists(Builder $query): Builder
    {
        return $query->where('type', SurveyType::INTERNAL_CHECKLIST);
    }

    /**
     * An unsaved checklist template, to ask the policy about checklist templates in general.
     */
    public static function emptyChecklist(): self
    {
        return new self(['type' => SurveyType::INTERNAL_CHECKLIST]);
    }

    /**
     * Scope a query to active templates that can be used for vendor assessments.
     *
     * Checklist templates have no risk weights, so assessments built on them
     * can never produce a meaningful risk score.
     */
    public function scopeForVendorAssessment(Builder $query): Builder
    {
        return $query->where('status', SurveyTemplateStatus::ACTIVE)
            ->where('type', '!=', SurveyType::INTERNAL_CHECKLIST);
    }

    /**
     * Check if this template is a checklist template.
     */
    public function isChecklist(): bool
    {
        return $this->type === SurveyType::INTERNAL_CHECKLIST;
    }

    /**
     * Check if this template has any checklists (surveys of type INTERNAL_CHECKLIST). An approved one
     * in the trash counts too: it can be restored, and is then what the approver signed.
     *
     * @param  bool  $lock  whether a transaction must see what others have committed since it began
     */
    public function hasChecklists(bool $lock = false): bool
    {
        // A lock does not reach into a subquery, and the subquery of latestApproval has another inside.
        $approved = fn (Builder $query) => $query->whereNull('cleared_at')->when($lock, fn (Builder $query) => $query->lockForUpdate());

        return $this->surveys()
            ->withTrashed()
            ->where('type', SurveyType::INTERNAL_CHECKLIST)
            ->where(fn (Builder $query) => $query->whereNull('deleted_at')->orWhereHas('approvals', $approved))
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->exists();
    }

    /**
     * Check if this template is locked (has checklists, preventing edits to questions).
     *
     * @param  bool  $lock  as for hasChecklists()
     */
    public function isLocked(bool $lock = false): bool
    {
        return $this->isChecklist() && $this->hasChecklists($lock);
    }

    /**
     * Create a draft copy of this template with its questions. No checklists have been made from the
     * copy, so its schedule starts anew.
     */
    public function duplicate(?int $createdById): self
    {
        return DB::transaction(function () use ($createdById): self {
            // Read again, because a record of a table also holds columns that were counted for it.
            $template = self::withTrashed()->findOrFail($this->getKey());
            $suffix = ' ('.__('Copy').')';

            $copy = $template->replicate(['deleted_at']);
            $copy->title = mb_substr($template->title, 0, 255 - mb_strlen($suffix)).$suffix;
            $copy->status = SurveyTemplateStatus::DRAFT;
            $copy->created_by_id = $createdById;
            $copy->last_checklist_generated_at = null;
            $copy->next_checklist_due_at = null;
            $copy->save();

            $template->questions->each(fn (Model $question) => $copy->questions()->save($question->replicate()));

            return $copy;
        });
    }

    /**
     * Calculate the next due date based on recurrence settings.
     */
    public function calculateNextDueDate(?Carbon $fromDate = null): ?Carbon
    {
        if (! $this->recurrence_frequency) {
            return null;
        }

        $fromDate = $fromDate ?? now();
        $interval = $this->recurrence_interval ?? 1;

        $nextDate = match ($this->recurrence_frequency) {
            RecurrenceFrequency::DAILY => $fromDate->copy()->addDays($interval),
            RecurrenceFrequency::WEEKLY => $this->calculateWeeklyDate($fromDate, $interval),
            RecurrenceFrequency::MONTHLY => $this->calculateMonthlyDate($fromDate, $interval),
            RecurrenceFrequency::QUARTERLY => $fromDate->copy()->addMonthsNoOverflow($interval * 3),
            RecurrenceFrequency::YEARLY => $fromDate->copy()->addYearsNoOverflow($interval),
            default => null,
        };

        return $nextDate;
    }

    /**
     * When to create the next checklist, after one was created on the given date: the day that one
     * is due. It is the start of that day, so a daily job that starts a little earlier still finds it.
     */
    public function nextGenerationDate(Carbon $generatedAt): ?Carbon
    {
        // This is a timestamp column. The due date of the checklist itself is a date, and can be later.
        return $this->calculateNextDueDate($generatedAt)?->startOfDay()->min(ColumnRange::TIMESTAMP_MAX);
    }

    /**
     * Calculate the next weekly due date.
     */
    protected function calculateWeeklyDate(Carbon $fromDate, int $interval): Carbon
    {
        $nextDate = $fromDate->copy()->addWeeks($interval);

        if ($this->recurrence_day_of_week !== null) {
            $nextDate = $nextDate->startOfWeek(Carbon::SUNDAY)->addDays($this->recurrence_day_of_week);
            if ($nextDate->lte($fromDate)) {
                $nextDate = $nextDate->addWeeks($interval);
            }
        }

        return $nextDate;
    }

    /**
     * Calculate the next monthly due date.
     */
    protected function calculateMonthlyDate(Carbon $fromDate, int $interval): Carbon
    {
        $nextDate = $fromDate->copy()->addMonthsNoOverflow($interval);

        if ($this->recurrence_day_of_month !== null) {
            $dayOfMonth = min($this->recurrence_day_of_month, $nextDate->daysInMonth);
            $nextDate = $nextDate->setDay($dayOfMonth);
            if ($nextDate->lte($fromDate)) {
                $nextDate = $nextDate->addMonthsNoOverflow($interval);
                $dayOfMonth = min($this->recurrence_day_of_month, $nextDate->daysInMonth);
                $nextDate = $nextDate->setDay($dayOfMonth);
            }
        }

        return $nextDate;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['title', 'description', 'status', 'type', 'default_assignee_id', 'recurrence_frequency'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
