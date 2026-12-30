<?php

namespace App\Services;

use Filament\Forms\Components\BaseFileUpload;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/**
 * Writes files that a record then refers to.
 *
 * The disks do not throw: put() answers a full disk or a refused bucket with false, and an upload field
 * gives the path of its file either way.
 */
class StoredFile
{
    /**
     * Write a private file, or throw the reason why that failed.
     *
     * @throws FilesystemException
     */
    public static function write(string $disk, string $path, string $contents): void
    {
        Storage::disk($disk)->getDriver()->write($path, $contents, ['visibility' => 'private']);
    }

    /**
     * Store the file of an upload field. When it is not on the disk afterwards, the field shows an error
     * and the form is not saved.
     *
     * @throws ValidationException
     */
    public static function saveUpload(BaseFileUpload $component, TemporaryUploadedFile $file): ?string
    {
        $path = $component->saveUploadedFile($file);

        if ($path === null || rescue(fn (): bool => $component->getDisk()->exists($path), false)) {
            return $path;
        }

        report(new RuntimeException("The upload {$path} was not stored on the disk {$component->getDiskName()}."));

        throw ValidationException::withMessages([
            $component->getStatePath() => __('validation.uploaded', ['attribute' => $component->getValidationAttribute()]),
        ]);
    }
}
