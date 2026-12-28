<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Asset;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Filament\Forms\Components\BaseFileUpload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The upload folder of each record type, and the check that a path stored on a
 * record is inside it.
 *
 * Rows saved before upload paths were checked can name any private file, so
 * code that streams, embeds, links or deletes the file a record names must ask
 * isInside() first.
 */
class StoredPath
{
    public const TRUST_CENTER_DOCUMENTS = ['trust-center-documents/'];

    public const VENDOR_DOCUMENTS = ['vendor-documents/'];

    /** Data request evidence. Uploads made before April 2025 are in attachments/. */
    public const RESPONSE_ATTACHMENTS = ['data-request-attachments/', 'attachments/'];

    public const POLICY_DOCUMENTS = ['policies/'];

    public const VENDOR_LOGOS = ['vendor-logos/'];

    public const APPLICATION_LOGOS = ['application-logos/'];

    public const REPORT_ASSETS = ['report-assets/'];

    public const PROGRAM_IMAGES = ['ssp-uploads/'];

    public const POLICY_IMAGES = ['policy-images/'];

    public const CONTROL_IMAGES = ['control-images/'];

    /**
     * @param  list<string>  $directories  folders with a trailing slash
     */
    public static function isInside(mixed $path, array $directories): bool
    {
        return is_string($path)
            && StoredFileAuthorizer::normalizePath($path) === $path
            && Str::startsWith($path, $directories);
    }

    /**
     * The columns, of those given, that hold the storage path of an uploaded
     * file. Whoever may read the record may read the file it names.
     *
     * @param  array<string>  $columns
     * @return list<string>
     */
    public static function columns(array $columns): array
    {
        return array_values(array_filter(
            $columns,
            fn (string $column): bool => Str::endsWith($column, '_path') || in_array($column, ['logo', 'image_url'], true),
        ));
    }

    /**
     * Whether the path is where uploads for this type of record are stored.
     *
     * @param  class-string<Model>  $modelClass
     */
    public static function isUploadFor(string $modelClass, string $path): bool
    {
        return match ($modelClass) {
            Asset::class => self::isAtDiskRoot($path),
            // Audit attachments are at the disk root, data request evidence is not.
            FileAttachment::class => self::isAtDiskRoot($path) || self::isInside($path, self::RESPONSE_ATTACHMENTS),
            VendorDocument::class => self::isInside($path, self::VENDOR_DOCUMENTS),
            Policy::class => self::isInside($path, self::POLICY_DOCUMENTS),
            Vendor::class => self::isInside($path, self::VENDOR_LOGOS),
            Application::class => self::isInside($path, self::APPLICATION_LOGOS),
            default => false,
        };
    }

    private static function isAtDiskRoot(string $path): bool
    {
        return StoredFileAuthorizer::normalizePath($path) === $path && ! str_contains($path, '/');
    }

    /**
     * Whether a stored path is in the folder an upload field stores to, or for
     * a field without a folder, directly at the disk root. Evidence and survey
     * answers have two folders each: older rows and the page that stored the
     * file decide which one.
     */
    public static function isUploadOf(BaseFileUpload $field, string $path): bool
    {
        $directory = $field->getDirectory();

        if (blank($directory)) {
            return self::isAtDiskRoot($path);
        }

        $directory = rtrim($directory, '/').'/';

        foreach ([self::RESPONSE_ATTACHMENTS, StoredFileAuthorizer::SURVEY_ATTACHMENT_DIRECTORIES] as $directories) {
            if (Str::startsWith($directory, $directories)) {
                return self::isInside($path, $directories);
            }
        }

        return self::isInside($path, [$directory]);
    }

    /**
     * A link to a private file, or null when it does not exist: presigned where
     * the disk supports that, otherwise the disk's own URL, which goes through
     * StoredFileAuthorizer. Only call this for a path isInside() accepted.
     */
    public static function temporaryUrl(string $disk, string $path): ?string
    {
        $storage = Storage::disk($disk);

        if (! $storage->exists($path)) {
            return null;
        }

        return $storage->providesTemporaryUrls()
            ? $storage->temporaryUrl($path, now()->addMinutes(30)->endOfHour())
            : $storage->url($path);
    }

    /**
     * The custom report logo's path, or null when none is set or the setting
     * names a file outside the logo upload folder.
     */
    public static function reportLogo(): ?string
    {
        $logo = setting('report.logo');

        return self::isInside($logo, self::REPORT_ASSETS) ? $logo : null;
    }
}
