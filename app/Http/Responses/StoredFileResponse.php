<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a stored file with headers that keep it out of shared caches and
 * stop the browser from running it: only raster images are shown inline (and
 * then sandboxed), everything else is a download.
 */
class StoredFileResponse
{
    /**
     * MIME types safe to render inline, and the only ones a logo or an asset
     * image may have. SVG is excluded because it can carry script.
     */
    public const INLINE_MIME_TYPES = [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
    ];

    public static function make(string $disk, string $path, ?string $downloadName = null, bool $forceDownload = false): StreamedResponse
    {
        $storage = Storage::disk($disk);

        abort_unless($storage->exists($path), 404);

        $mimeType = $storage->mimeType($path) ?: 'application/octet-stream';
        $inline = ! $forceDownload && in_array(strtolower($mimeType), self::INLINE_MIME_TYPES, true);

        $headers = [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($inline) {
            $headers['Content-Security-Policy'] = 'sandbox';
        }

        return $storage->response(
            $path,
            $downloadName ?? basename($path),
            $headers,
            $inline ? 'inline' : 'attachment',
        );
    }
}
