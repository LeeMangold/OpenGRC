<?php

namespace App\Http\Controllers;

use App\Http\Responses\StoredFileResponse;
use App\Models\SurveyAttachment;
use App\Models\User;
use App\Services\StoredFileAuthorizer;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SurveyAttachmentController extends Controller
{
    /**
     * Download a survey attachment for a user who may view its survey.
     */
    public function download(Request $request, StoredFileAuthorizer $authorizer, SurveyAttachment $attachment): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $authorizer->canViewSurveyAttachment($user, $attachment), 404);

        return StoredFileResponse::make($attachment->getStorageDisk(), $attachment->file_path, $attachment->file_name, forceDownload: true);
    }
}
