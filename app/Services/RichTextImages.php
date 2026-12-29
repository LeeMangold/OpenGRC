<?php

namespace App\Services;

use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Program;
use App\Models\Standard;
use Filament\Forms\Components\RichEditor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Images in the rich text of internal records: which folder of the private disk
 * holds those of each record type, and how the text refers to them.
 *
 * The text names an image as /media/<path>. That route reads whichever disk is
 * configured and asks StoredFileAuthorizer on every request. A presigned link
 * would stop working after an hour.
 */
class RichTextImages
{
    /**
     * Only for text that is never shown to signed-out visitors, vendors or
     * survey respondents, and never sent by email.
     *
     * @var array<class-string<Model>, array{list<string>, list<string>}> the folder and the rich text columns
     */
    public const FIELDS = [
        Program::class => [StoredPath::PROGRAM_IMAGES, ['description']],
        Policy::class => [StoredPath::POLICY_IMAGES, ['policy_scope', 'purpose', 'body']],
        Control::class => [StoredPath::CONTROL_IMAGES, ['description', 'discussion', 'test']],
        Implementation::class => [StoredPath::IMPLEMENTATION_IMAGES, ['details', 'test_procedure', 'notes']],
        DataRequest::class => [StoredPath::DATA_REQUEST_IMAGES, ['details']],
        DataRequestResponse::class => [StoredPath::RESPONSE_IMAGES, ['response']],
        Standard::class => [StoredPath::STANDARD_IMAGES, ['description']],
        FileAttachment::class => [StoredPath::FILE_ATTACHMENT_IMAGES, ['description']],
        AuditItem::class => [StoredPath::AUDIT_ITEM_IMAGES, ['auditor_notes']],
    ];

    /**
     * Store an editor's uploads privately, in the folder of its record type.
     *
     * @param  class-string<Model>  $model
     */
    public static function editor(RichEditor $editor, string $model): RichEditor
    {
        [$folder] = self::FIELDS[$model];

        return $editor
            ->fileAttachmentsDisk(StoredPath::privateDisk())
            ->fileAttachmentsVisibility('private')
            ->fileAttachmentsDirectory(rtrim($folder[0], '/'))
            // The text is client-written and this link is presigned on S3,
            // so only make one for a file in the folder above.
            ->getFileAttachmentUrlUsing(fn (mixed $file): ?string => StoredPath::isInside($file, $folder)
                ? StoredPath::temporaryUrl(StoredPath::privateDisk(), $file)
                : null)
            ->dehydrateStateUsing(fn (mixed $state): mixed => is_string($state) ? self::withStableLinks($state, $folder[0]) : $state);
    }

    /**
     * The record type whose images are in the path's folder.
     *
     * @return class-string<Model>|null
     */
    public static function ownerOf(string $path): ?string
    {
        foreach (self::FIELDS as $model => [$folder]) {
            if (StoredPath::isInside($path, $folder)) {
                return $model;
            }
        }

        return null;
    }

    public static function url(string $path): string
    {
        return '/media/'.$path;
    }

    /**
     * Filament saves an uploaded image without its address, as
     * <img data-id="path">, which only its own editor can show. Add the address.
     *
     * A form that was open while opengrc:secure-files ran still has the public
     * address of a file that is private now. Correct it.
     */
    private static function withStableLinks(string $html, string $folder): string
    {
        return HtmlAttributes::rewrite($html, function (string $tag, array $attributes) use ($folder): array {
            $moved = self::movedLinks($attributes, $folder);

            if ($moved !== []) {
                return $moved;
            }

            $path = $attributes['data-id'] ?? '';

            if ($tag !== 'img' || filled($attributes['src'] ?? null) || StoredFileAuthorizer::normalizePath($path) === null) {
                return [];
            }

            $isOurs = self::ownerOf($path) !== null;

            // An older image that opengrc:secure-files has not moved yet.
            if (Storage::disk('public')->exists($path) && ! ($isOurs && Storage::disk(StoredPath::privateDisk())->exists($path))) {
                return ['src' => Storage::disk('public')->url($path)];
            }

            return $isOurs ? ['src' => self::url($path)] : [];
        });
    }

    /**
     * @param  array<string, string>  $attributes
     * @return array<string, string>
     */
    private static function movedLinks(array $attributes, string $folder): array
    {
        $links = [];

        foreach (['src', 'href'] as $name) {
            $copy = self::movedCopy(StoredPath::publicPathsIn($attributes[$name] ?? ''), $folder);

            if ($copy !== null) {
                $links[$name] = self::url($copy);
            }
        }

        // The editor's name for the image, which may be all that is left of it.
        $id = $attributes['data-id'] ?? '';

        if ($id !== '' && isset($links['src'])) {
            $links['data-id'] = Str::after($links['src'], '/media/');
        } elseif (StoredFileAuthorizer::normalizePath($id) !== null && blank($attributes['src'] ?? null) && ! Storage::disk(StoredPath::privateDisk())->exists($id)) {
            $copy = self::movedCopy([$id, rawurldecode($id)], $folder);

            if ($copy !== null) {
                $links += ['src' => self::url($copy), 'data-id' => $copy];
            }
        }

        return $links;
    }

    /**
     * The private copy, in the folder, of a file that is no longer on the
     * public disk. Null if it is not clear which one it is.
     *
     * @param  list<string>  $paths  the public path, as different readings of an address
     */
    private static function movedCopy(array $paths, string $folder): ?string
    {
        $public = Storage::disk('public');
        $private = Storage::disk(StoredPath::privateDisk());
        $paths = array_unique(array_filter($paths, StoredPath::wasPublic(...)));

        foreach ($paths as $path) {
            if ($public->exists($path)) {
                return null;
            }
        }

        foreach ($paths as $path) {
            // The hash is not known any more, so any will do.
            $placeholder = str_repeat('0', 16);
            $names = StoredPath::privateNames($path, $folder, $placeholder);
            $hashed = '~^'.str_replace($placeholder, '[0-9a-f]{16}', preg_quote((string) end($names), '~')).'$~';
            $copies = array_values(array_filter($private->allFiles($folder), fn (string $file): bool => $file === $names[0] || preg_match($hashed, $file) === 1));

            if ($copies !== []) {
                return count($copies) === 1 ? $copies[0] : null;
            }
        }

        return null;
    }
}
