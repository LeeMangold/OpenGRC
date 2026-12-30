<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class SurveyAttachment extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'survey_answer_id',
        'file_name',
        'file_path',
        'file_size',
        'uploaded_by',
    ];

    /**
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        $save = fn (): bool => parent::save($options);

        return ! $this->exists || $this->isDirty(['file_name', 'file_path'])
            ? Survey::changeContent($this->surveyId(), $save)
            : $save();
    }

    public function delete(): ?bool
    {
        return Survey::changeContent($this->surveyId(), fn (): ?bool => parent::delete());
    }

    private function surveyId(): ?int
    {
        return SurveyAnswer::query()->whereKey($this->survey_answer_id)->value('survey_id');
    }

    public function answer(): BelongsTo
    {
        return $this->belongsTo(SurveyAnswer::class, 'survey_answer_id');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * The rows naming this path, earliest first. Compared in PHP because MySQL collations ignore case.
     *
     * @return Collection<int, self>
     */
    public static function namingPath(string $path): Collection
    {
        return self::query()
            ->where('file_path', $path)
            ->orderBy('id')
            ->get()
            ->filter(fn (self $attachment): bool => $attachment->file_path === $path)
            ->values();
    }

    /**
     * The earliest row naming this path. An upload's own row is always created
     * first, so a later row naming the same file was copied from someone else's
     * answer.
     */
    public static function originalForPath(string $path): ?self
    {
        return self::namingPath($path)->first();
    }

    public function isOriginalForPath(): bool
    {
        return self::originalForPath($this->file_path)?->is($this) ?? false;
    }

    /**
     * Get the storage disk for this attachment.
     */
    public function getStorageDisk(): string
    {
        return setting('storage.driver', 'private');
    }

    /**
     * Check if the file exists in storage.
     */
    public function fileExists(): bool
    {
        return Storage::disk($this->getStorageDisk())->exists($this->file_path);
    }

    /**
     * Get the file contents.
     */
    public function getFileContents(): ?string
    {
        if ($this->fileExists()) {
            return Storage::disk($this->getStorageDisk())->get($this->file_path);
        }

        return null;
    }

    /**
     * Get a formatted file size string.
     */
    public function getFormattedFileSizeAttribute(): string
    {
        $bytes = $this->file_size;
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 2).' '.$units[$i];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['file_name', 'file_size', 'uploaded_by', 'survey_answer_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
