<?php

namespace App\Models;

use App\Enums\Applicability;
use App\Enums\Effectiveness;
use App\Enums\WorkflowStatus;
use App\Mcp\Traits\HasMcpSupport;
use App\Models\Concerns\DeletesInTransaction;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class AuditItem extends Model
{
    use DeletesInTransaction, HasFactory, HasMcpSupport, LogsActivity;

    /**
     * The models an audit item can be about ($auditable).
     *
     * @var list<class-string<Model>>
     */
    public const AUDITABLE_TYPES = [Control::class, Implementation::class];

    protected $fillable = ['audit_id', 'user_id', 'auditable_id', 'auditable_type', 'auditor_notes', 'status', 'effectiveness', 'applicability'];

    /**
     * The defaults of the columns are not all values of the enums below.
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'status' => WorkflowStatus::NOTSTARTED->value,
        'effectiveness' => Effectiveness::UNKNOWN->value,
        'applicability' => Applicability::UNKNOWN->value,
    ];

    protected static function booted(): void
    {
        // The database would delete them without the model events that remove their evidence.
        static::deleting(function (self $item): void {
            $item->dataRequests()->get()->each->delete();
        });
    }

    /**
     * MCP configuration overrides. A polymorphic relation is only loaded when the models
     * it can point at are declared, because each one is authorized for the caller.
     *
     * @return array<string, mixed>
     */
    public static function mcpConfig(): array
    {
        return ['morph_targets' => ['auditable' => self::AUDITABLE_TYPES]];
    }

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'id' => 'integer',
        'applicability' => Applicability::class,
        'status' => WorkflowStatus::class,
        'effectiveness' => Effectiveness::class,
    ];

    /**
     * @return BelongsTo<Audit, $this>
     */
    public function audit(): BelongsTo
    {
        return $this->belongsTo(Audit::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function control(): BelongsTo
    {
        return $this->belongsTo(Control::class, 'control_id');
    }

    public function implementation(): BelongsTo
    {
        return $this->belongsTo(Implementation::class, 'implementation_id');
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The control or implementation of this item, also when it is in the trash: a report still has
     * to say what was audited.
     */
    public function subject(): ?Model
    {
        if ($this->auditable_type === null || $this->auditable_id === null) {
            return null;
        }

        return $this->auditable ?? $this->auditable()->withTrashed()->first();
    }

    /**
     * Whether a data request asks for evidence of this item, in either of the two places that link them.
     */
    public function hasDataRequests(): bool
    {
        return $this->dataRequests()->exists()
            || $this->belongsToMany(DataRequest::class, 'audit_item_data_request')->exists();
    }

    public function dataRequests(): HasMany
    {
        return $this->hasMany(DataRequest::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['audit_id', 'user_id', 'auditable_id', 'auditable_type', 'status', 'effectiveness', 'applicability'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
