<?php

namespace App\Http\Controllers;

use App\Http\Responses\StoredFileResponse;
use App\Models\User;
use App\Services\StoredFileAuthorizer;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PrivateFileController extends Controller
{
    /**
     * Serve a file from the private disk. This route is the private disk's
     * `url`, so Filament upload previews and download links point here.
     */
    public function show(Request $request, StoredFileAuthorizer $authorizer, string $filepath): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $authorizer->allows($user, 'private', $filepath), 404);

        return StoredFileResponse::make('private', $filepath);
    }
}
