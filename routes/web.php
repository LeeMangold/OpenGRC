<?php

use App\Filament\Vendor\Pages\Auth\SurveyAccess;
use App\Http\Controllers\MediaProxyController;
use App\Http\Controllers\PrivateFileController;
use App\Http\Controllers\SurveyAttachmentController;
use App\Http\Controllers\TrustCenterController;
use App\Http\Controllers\Vendor\VendorAuthController;
use App\Http\Controllers\Vendor\VendorDocumentController;
use App\Http\Middleware\ProtectPasswordResetPage;
use App\Http\Middleware\RequireVendorPassword;
use App\Livewire\PasswordResetPage;
use App\Models\Survey;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;

// Health check endpoint for load balancers and Docker health checks
Route::get('/health', function () {
    return response()->json(['status' => 'ok'], 200);
});

Route::get('/', function () {
    return redirect()->route('filament.app.auth.login');
});

// override default login route to point to Filament login
Route::get('login', function () {
    return redirect()->route('filament.app.auth.login');
})->name('login');

Route::middleware(['auth'])->group(function () {

    Route::get('/app/reset-password', PasswordResetPage::class)
        ->middleware(ProtectPasswordResetPage::class)
        ->name('password-reset-page');

    // The private disk's `url`: Filament upload previews and download links point here.
    Route::get('/app/priv-storage/{filepath}', [PrivateFileController::class, 'show'])
        ->where('filepath', '.*')
        ->name('priv-storage');

    // Media proxy route for serving private S3/cloud storage files
    Route::get('/media/{path}', [MediaProxyController::class, 'show'])
        ->where('path', '.*')
        ->name('media.show');

    // Survey attachment download route
    Route::get('/survey-attachment/{attachment}/download', [SurveyAttachmentController::class, 'download'])
        ->name('survey-attachment.download');

});

// Add Socialite routes
Route::get('auth/{provider}/redirect', '\App\Http\Controllers\Auth\AuthController@redirectToProvider')->name('socialite.redirect');
Route::get('auth/{provider}/callback', '\App\Http\Controllers\Auth\AuthController@handleProviderCallback')->name('socialite.callback');

// Legacy public survey routes - redirect to new magic link URL
// (Surveys are now handled through the authenticated Vendor Panel with magic links)
Route::get('survey/{token}', function ($token) {
    // Find the survey by access token
    $survey = Survey::where('access_token', $token)->first();

    if (! $survey) {
        abort(404, 'Survey not found');
    }

    // Redirect to the new magic link URL
    return redirect($survey->getPublicUrl());
})->name('survey.show');

// Vendor Portal Magic Link Routes
// The controller checks the signature, to answer a bad link with its own page
Route::get('/portal/auth/magic-login/{vendorUser}', [VendorAuthController::class, 'confirmMagicLogin'])
    ->name('vendor.magic-login');
Route::post('/portal/auth/magic-login/{vendorUser}', [VendorAuthController::class, 'magicLogin'])
    ->name('vendor.magic-login.use')
    ->middleware('throttle:5,1,vendor-magic-login');

// Survey-specific magic link - logs in vendor and redirects to survey
Route::get('/portal/survey/{survey}/respond', [VendorAuthController::class, 'surveyMagicLink'])
    ->name('vendor.survey.magic-link')
    ->middleware('signed');

// Vendor Survey Access Page (login/register flow - no auth required)
Route::get('/portal/survey-access', SurveyAccess::class)
    ->name('filament.vendor.pages.survey-access');

// Vendor Document Download Route (requires vendor auth)
Route::middleware(['auth:vendor', RequireVendorPassword::class])->group(function () {
    Route::get('/portal/document/{vendorDocument}/download', [VendorDocumentController::class, 'download'])
        ->name('vendor.document.download');
});

// Trust Center Routes (public)
Route::prefix('trust')->group(function () {
    // Public Trust Center home page
    Route::get('/', [TrustCenterController::class, 'index'])
        ->name('trust-center.index');

    // Public document download
    Route::get('/document/{document}/download', [TrustCenterController::class, 'downloadPublic'])
        ->name('trust-center.document.download');

    // Access request submission (rate limited to prevent spam)
    Route::post('/request-access', [TrustCenterController::class, 'requestAccess'])
        ->name('trust-center.request-access')
        ->middleware('throttle:5,1');

    // Protected access via magic link (signed URL)
    Route::get('/access/{accessRequest}', [TrustCenterController::class, 'protectedAccess'])
        ->name('trust-center.protected-access')
        ->middleware('signed');

    // Protected document download via magic link
    Route::get('/access/{accessRequest}/document/{document}/download', [TrustCenterController::class, 'downloadProtected'])
        ->name('trust-center.protected-download')
        ->middleware('signed');
});
