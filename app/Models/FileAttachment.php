<?php

namespace App\Models;

use App\Models\Concerns\IsResponseEvidence;
use App\Services\StoredFileAuthorizer;
use App\Services\StoredPath;
use Eloquent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Throwable;

/**
 * Class FileAttachment
 *
 * @property int $id
 * @property string $file_name
 * @property string $file_path
 * @property int $file_size
 * @property Carbon $uploaded_at
 * @property int $uploaded_by
 * @property int $data_request_id
 * @property int $audit_id
 * @property int $data_request_response_id
 * @property-read DataRequest $dataRequest
 *
 * @method static Builder|FileAttachment newModelQuery()
 * @method static Builder|FileAttachment newQuery()
 * @method static Builder|FileAttachment query()
 * @method static Builder|FileAttachment whereFileName($value)
 * @method static Builder|FileAttachment whereFilePath($value)
 * @method static Builder|FileAttachment whereFileSize($value)
 * @method static Builder|FileAttachment whereUploadedAt($value)
 * @method static Builder|FileAttachment whereUploadedBy($value)
 * @method static Builder|FileAttachment whereDataRequestId($value)
 * @method static Builder|FileAttachment whereAuditId($value)
 * @method static Builder|FileAttachment whereDataRequestResponseId($value)
 *
 * @mixin Eloquent
 */
class FileAttachment extends Model
{
    use IsResponseEvidence, LogsActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'file_name',
        'file_path',
        'file_size',
        'description',
        'uploaded_at',
        'uploaded_by',
        'data_request_id',
        'audit_id',
        'data_request_response_id',
    ];

    protected static function booted(): void
    {
        static::deleted(function (self $attachment): void {
            // Not before the commit: a rollback brings the record back, and it needs its file.
            DB::afterCommit(fn () => $attachment->deleteStoredFile());
        });
    }

    /**
     * Delete the file of this deleted record. Older records can name any file, so only one in the
     * folders of attachments is deleted, and only when no other record names it.
     */
    private function deleteStoredFile(): void
    {
        $path = $this->getRawOriginal('file_path');
        $folders = $this->getRawOriginal('data_request_response_id') === null
            ? [...StoredPath::RESPONSE_ATTACHMENTS, "exports/audit_{$this->getRawOriginal('audit_id')}/"]
            : StoredPath::RESPONSE_ATTACHMENTS;

        // The record is already gone, so a storage failure is only reported.
        try {
            if (! StoredPath::isInside($path, $folders) || app(StoredFileAuthorizer::class)->isNamedByAnotherRecord($path, null)) {
                return;
            }

            if (! Storage::disk(StoredPath::privateDisk())->delete($path)) {
                throw new RuntimeException("The file {$path} of deleted attachment {$this->id} could not be deleted.");
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function evidenceColumns(): array
    {
        return ['file_path', 'description'];
    }

    /**
     * Get the data request that owns the file attachment.
     */
    public function dataRequest(): BelongsTo
    {
        return $this->belongsTo(DataRequest::class);
    }

    public function dataRequestResponse(): BelongsTo
    {
        return $this->belongsTo(DataRequestResponse::class);
    }

    public function auditItem(): BelongsTo
    {
        return $this->belongsTo(AuditItem::class);
    }

    /**
     * @return BelongsTo<Audit, $this>
     */
    public function audit(): BelongsTo
    {
        return $this->belongsTo(Audit::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['file_name', 'file_size', 'uploaded_by', 'data_request_id', 'audit_id', 'data_request_response_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
