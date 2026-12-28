<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Survey;
use App\Models\VendorUser;
use App\Services\VendorSurveyAccess;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class VendorAuthController extends Controller
{
    public function magicLogin(Request $request, VendorUser $vendorUser)
    {
        // Validate signed URL
        if (! $request->hasValidSignature()) {
            abort(401, 'This link has expired or is invalid.');
        }

        // Check if vendor user is not deleted
        if ($vendorUser->trashed()) {
            abort(403, 'This account has been deactivated.');
        }

        // The account got another address, vendor or password since the link was sent. Links
        // sent before this parameter existed don't carry it and run out on their own.
        if ($request->query->has('account')
            && ! hash_equals($vendorUser->magicLoginKey(), (string) $request->query('account'))) {
            abort(403, 'This link is no longer valid.');
        }

        // Log the user in
        Auth::guard('vendor')->login($vendorUser);

        // Update last login
        $vendorUser->update(['last_login_at' => now()]);

        // Regenerate session
        session()->regenerate();

        // If user has no password, redirect to set password page
        if (! $vendorUser->hasPassword()) {
            return redirect()->route('filament.vendor.auth.set-password');
        }

        // Otherwise, redirect to dashboard
        return redirect()->intended(Filament::getPanel('vendor')->getUrl());
    }

    /**
     * Magic link to access a specific survey.
     * Redirects to the survey access page where users can login, register, or set password.
     */
    public function surveyMagicLink(Request $request, Survey $survey, VendorSurveyAccess $access)
    {
        // Validate signed URL
        if (! $request->hasValidSignature()) {
            abort(401, 'This link has expired or is invalid.');
        }

        // Check survey exists and has a vendor
        if (! $survey->vendor_id) {
            abort(404, 'Survey not found.');
        }

        // Already logged in with access to this survey (vendor member or respondent), go directly to it
        if (Auth::guard('vendor')->user()?->can('view', $survey)) {
            return redirect()->route('filament.vendor.resources.surveys.respond', ['record' => $survey->id]);
        }

        if (! $access->isAvailable($survey)) {
            abort(403, 'This survey is no longer available.');
        }

        // The survey got another respondent or vendor since the link was sent. Links sent
        // before this parameter existed don't carry it and run out on their own.
        if ($request->query->has('respondent')
            && ! hash_equals(VendorSurveyAccess::respondentKey($survey), (string) $request->query('respondent'))) {
            abort(403, 'This survey link is no longer valid.');
        }

        // Logged in without access - log them out and continue to auth page
        if (Auth::guard('vendor')->check()) {
            Auth::guard('vendor')->logout();
        }

        // The signature covers this request only, so remember that it was verified. It covers
        // the query string, so the expiry must come from there and not from a request body.
        $access->grant($survey, $request->query->has('expires') ? (int) $request->query('expires') : null);

        return redirect()->route('filament.vendor.pages.survey-access', ['survey' => $survey->id]);
    }
}
