<?php

namespace App\Models;

use Aliziodev\LaravelTaxonomy\Traits\HasTaxonomy;
use App\Enums\WorkflowStatus;
use App\Mcp\Traits\HasMcpSupport;
use App\Models\Concerns\DeletesInTransaction;
use Eloquent;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Class Audit
 *
 * @property int $id
 * @property string $title
 * @property string $description
 * @property WorkflowStatus $status
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection|AuditItem[] $auditItems
 * @property-read int|null $auditItems_count
 * @property-read User $manager
 * @property-read Collection|DataRequest[] $dataRequest
 * @property-read int|null $dataRequest_count
 * @property-read Collection|FileAttachment[] $attachments
 * @property-read int|null $attachments_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder|Audit newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|Audit newQuery()
 * @method static Builder|Audit onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder|Audit query()
 * @method static \Illuminate\Database\Eloquent\Builder|Audit whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Audit whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Audit whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Audit whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Audit whereUpdatedAt($value)
 * @method static Builder|Audit withTrashed()
 * @method static Builder|Audit withoutTrashed()
 *
 * @mixin Eloquent
 */
class Audit extends Model
{
    use DeletesInTransaction, HasFactory, HasMcpSupport, HasTaxonomy, LogsActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'title',
        'description',
        'status',
        'audit_type',
        'start_date',
        'end_date',
        'program_id',
        'manager_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'controls' => 'array',
        'status' => WorkflowStatus::class,
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    protected static function booted(): void
    {
        // The database would delete them, and the requests of the items, without the model events
        // that remove their files.
        static::deleting(function (self $audit): void {
            DataRequest::where('audit_id', $audit->id)
                ->orWhereIn('audit_item_id', $audit->auditItems()->select('id'))
                ->get()->each->delete();
            $audit->attachments()->get()->each->delete();
        });
    }

    /**
     * @return Attribute<Carbon|null, mixed>
     */
    protected function startDate(): Attribute
    {
        return $this->storedAsDate();
    }

    /**
     * @return Attribute<Carbon|null, mixed>
     */
    protected function endDate(): Attribute
    {
        return $this->storedAsDate();
    }

    /**
     * A cast with a format of its own only applies when the value is read. MySQL refuses a date
     * that is stored as it was written, such as "January 15, 2031".
     */
    private function storedAsDate(): Attribute
    {
        return Attribute::set(fn (mixed $value): mixed => blank($value) ? $value : $this->asDateTime($value)->format('Y-m-d'));
    }

    /**
     * Get the audit items for the audit.
     *
     * @return HasMany<AuditItem, $this>
     */
    public function auditItems(): HasMany
    {
        return $this->hasMany(AuditItem::class);
    }

    /**
     * Get the manager that owns the audit.
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /**
     * Get the members that are part of the audit
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function isManagedBy(User $user): bool
    {
        return $this->manager_id !== null && $this->manager_id === $user->id;
    }

    /**
     * The audit team is the manager and the members.
     */
    public function hasTeamMember(User $user): bool
    {
        return $this->isManagedBy($user) || $this->members->contains($user->id);
    }

    /**
     * Get the data requests for the audit.
     */
    public function dataRequest(): HasMany
    {
        return $this->hasMany(DataRequest::class);
    }

    /**
     * Get the file attachments for the audit through data requests and responses.
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(FileAttachment::class);
    }

    /**
     * Get the standard that owns the audit.
     */
    public function standard(): BelongsTo
    {
        return $this->belongsTo(Standard::class, 'sid');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['title', 'status', 'start_date', 'end_date', 'manager_id', 'program_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
