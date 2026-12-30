<?php

namespace App\Models;

use App\Models\Concerns\DeletesInTransaction;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class DataRequest extends Model
{
    use DeletesInTransaction, HasFactory, LogsActivity;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'files' => 'array',
    ];

    protected $fillable = [
        'created_by_id',
        'assigned_to_id',
        'audit_item_id',
        'audit_id',
        'status',
        'details',
        'response',
        'files',
        'code', // Optional code for the data request, can be null, defaults to Request-{id}
    ];

    protected static function booted(): void
    {
        // The audit of a file decides who may change it, so the files of the responses move along.
        static::updated(function (self $request): void {
            if ($request->wasChanged('audit_id')) {
                FileAttachment::whereIn('data_request_response_id', $request->responses()->select('id'))
                    ->update(['audit_id' => $request->audit_id]);
            }
        });

        // The database would delete them without the model events that remove their evidence.
        static::deleting(function (self $request): void {
            $request->responses()->get()->each->delete();
        });
    }

    /**
     * Give a saved request without a code the default one, Request-{id}.
     */
    public function setDefaultCode(): void
    {
        if (blank($this->code)) {
            $this->code = 'Request-'.$this->id;
            $this->save();
        }
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<AuditItem, $this>
     */
    public function auditItem(): BelongsTo
    {
        return $this->belongsTo(AuditItem::class);
    }

    public function auditItems(): BelongsToMany
    {
        return $this->belongsToMany(AuditItem::class, 'audit_item_data_request');
    }

    /**
     * @return BelongsTo<Audit, $this>
     */
    public function audit(): BelongsTo
    {
        return $this->belongsTo(Audit::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(DataRequestResponse::class);
    }

    public function attachments(): HasManyThrough
    {
        return $this->hasManyThrough(FileAttachment::class, DataRequestResponse::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['code', 'status', 'created_by_id', 'assigned_to_id', 'audit_item_id', 'audit_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
