<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Asset;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Closure;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\FileUpload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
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

    /** Editors that no longer take uploads. Older versions did, and opengrc:secure-files moves those images here. */
    public const IMPLEMENTATION_IMAGES = ['implementation-images/'];

    public const DATA_REQUEST_IMAGES = ['data-request-images/'];

    public const RESPONSE_IMAGES = ['data-request-response-images/'];

    public const STANDARD_IMAGES = ['standard-images/'];

    public const FILE_ATTACHMENT_IMAGES = ['file-attachment-images/'];

    public const AUDIT_ITEM_IMAGES = ['audit-item-images/'];

    /** Asset images uploaded by older versions are at the disk root. */
    public const ASSET_IMAGES = ['asset-images/'];

    /** Name of a copy opengrc:secure-files has not finished. No route or record may use it. */
    public const STAGING_PREFIX = '.secure-files-';

    /**
     * The disk uploads are stored on: private, or the cloud disk chosen in the
     * storage settings.
     */
    public static function privateDisk(): string
    {
        return (string) setting('storage.driver', 'private');
    }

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
            Asset::class => self::isAtDiskRoot($path) || self::isInside($path, self::ASSET_IMAGES),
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
     * A link to the file a record names, which must be in the given folders.
     *
     * Older versions stored policy documents and asset images on the public
     * disk. One that opengrc:secure-files has not moved yet is still linked
     * there, so it stays available until it is.
     *
     * @param  list<string>  $directories
     */
    public static function link(mixed $path, array $directories): ?string
    {
        if (! self::isInside($path, $directories)) {
            return null;
        }

        return self::linkTo($path);
    }

    /**
     * A link to an asset's image. At the disk root are audit attachments too,
     * so a file one of those names is not linked.
     */
    public static function assetImageLink(mixed $path): ?string
    {
        if (! is_string($path) || ! self::isUploadFor(Asset::class, $path)) {
            return null;
        }

        // Compared in PHP because MySQL collations ignore case.
        if (self::isAtDiskRoot($path) && in_array($path, FileAttachment::where('file_path', $path)->pluck('file_path')->all(), true)) {
            return null;
        }

        return self::linkTo($path);
    }

    /**
     * Make an upload field store privately and still show, and not drop, a file
     * that is only on the public disk (see link()).
     *
     * @param  Closure(string): ?string  $link
     */
    public static function privateUpload(FileUpload $field, string $directory, Closure $link): FileUpload
    {
        return $field
            ->disk(self::privateDisk())
            ->visibility('private')
            ->directory($directory)
            // Filament empties a field whose file is not on its disk, and saving would then clear the column.
            ->afterStateHydrated(fn (FileUpload $component) => $component->rawState(array_filter(
                Arr::wrap($component->getRawState()),
                fn (mixed $file): bool => is_string($file) && filled($file) && self::diskHolding($file) !== null,
            )))
            ->getUploadedFileUsing(function (string $file) use ($link): ?array {
                $url = $link($file);

                if ($url === null) {
                    return null;
                }

                $storage = Storage::disk((string) self::diskHolding($file));

                return ['name' => basename($file), 'size' => $storage->size($file), 'type' => $storage->mimeType($file) ?: null, 'url' => $url];
            });
    }

    private static function linkTo(string $path): ?string
    {
        return match ($disk = self::diskHolding($path)) {
            null => null,
            'public' => Storage::disk('public')->url($path),
            default => self::temporaryUrl($disk, $path),
        };
    }

    private static function diskHolding(string $path): ?string
    {
        foreach ([self::privateDisk(), 'public'] as $disk) {
            if (StoredFileAuthorizer::normalizePath($path) === $path && Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    /**
     * Whether older versions stored files of internal records at this path of
     * the public disk: at its root or in one of their folders.
     */
    public static function wasPublic(string $path): bool
    {
        $folders = array_merge(self::POLICY_DOCUMENTS, self::ASSET_IMAGES, ...array_column(RichTextImages::FIELDS, 0));

        return StoredFileAuthorizer::normalizePath($path) !== null
            && ! str_contains('/'.$path, '/.')
            && (! str_contains($path, '/') || Str::startsWith($path, $folders));
    }

    /**
     * The paths an address may mean on the public disk. The host may be any
     * this installation once had, so only the path counts.
     *
     * @return list<string>
     */
    public static function publicPathsIn(string $url): array
    {
        if (preg_match('~^\s*(?:(?:https?:)?//[^/?#]*)?((?:/|(?![a-z][a-z0-9+.-]*:))[^?#]*)~i', $url, $matches) !== 1) {
            return [];
        }

        $path = Str::start(rtrim($matches[1]), '/');
        $paths = [];

        for ($at = strpos($path, '/storage/'); $at !== false; $at = strpos($path, '/storage/', $at + 1)) {
            $file = substr($path, $at + strlen('/storage/'));
            array_push($paths, rawurldecode($file), $file);
        }

        return $paths;
    }

    /**
     * The names opengrc:secure-files gives a public file in a private folder,
     * best first. They depend only on the file, so a later run finds the same
     * ones.
     *
     * @return non-empty-list<string>
     */
    public static function privateNames(string $path, string $folder, string $hash): array
    {
        $name = Str::startsWith($path, $folder) ? substr($path, strlen($folder)) : basename($path);
        $extension = preg_replace('/[^A-Za-z0-9]+/', '', pathinfo($name, PATHINFO_EXTENSION));
        $stem = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo($name, PATHINFO_FILENAME)), '-');
        $unique = $folder.($stem === '' ? '' : Str::limit($stem, 60, '').'-').substr($hash, 0, 16).($extension === '' ? '' : '.'.$extension);

        // Other names would need encoding in an address, and /media refuses "..".
        return preg_match('~^[A-Za-z0-9](?!.*\.\.)[A-Za-z0-9._/-]*$~', $name) === 1 ? [$folder.$name, $unique] : [$unique];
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
