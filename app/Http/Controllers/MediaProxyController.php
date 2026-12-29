<?php

namespace App\Http\Controllers;

use App\Http\Responses\StoredFileResponse;
use App\Models\User;
use App\Services\StoredFileAuthorizer;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MediaProxyController extends Controller
{
    /**
     * Serve private media files through Laravel proxy
     * This allows browser-based editors to display private S3 images
     */
    public function show(Request $request, StoredFileAuthorizer $authorizer, string $path): StreamedResponse
    {
        $disk = (string) config('filesystems.default');

        // Decode the path (in case it was URL encoded)
        $filePath = urldecode($path);

        // Security: Prevent directory traversal attacks
        if (str_contains($filePath, '..') || str_starts_with($filePath, '/')) {
            abort(403, 'Invalid file path');
        }

        $user = $request->user();

        abort_unless($user instanceof User && $authorizer->allows($user, $disk, $filePath), 404);

        return StoredFileResponse::make($disk, $filePath);
    }
}
