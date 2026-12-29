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
            ->dehydrateStateUsing(fn (mixed $state): mixed => is_string($state) ? self::withStableLinks($state) : $state);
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
     */
    private static function withStableLinks(string $html): string
    {
        return HtmlAttributes::rewrite($html, function (string $tag, array $attributes): array {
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
}
