<?php

namespace App\Http\Controllers\Vendor;

use App\Filament\Vendor\Pages\Auth\SetPassword;
use App\Http\Controllers\Controller;
use App\Models\Survey;
use App\Models\VendorUser;
use App\Services\VendorSurveyAccess;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class VendorAuthController extends Controller
{
    /**
     * The page an emailed sign-in link opens. Mail scanners open links too, so this
     * request changes nothing: only the form on the page uses the link.
     */
    public function confirmMagicLogin(Request $request, string $vendorUser): Response
    {
        return $this->magicLoginPage($this->magicLoginUser($request, $vendorUser) === null);
    }

    public function magicLogin(Request $request, string $vendorUser): Response|RedirectResponse
    {
        $user = $this->magicLoginUser($request, $vendorUser);

        if (! $user?->useMagicLogin()) {
            return $this->magicLoginPage(expired: true);
        }

        Auth::guard('vendor')->login($user);

        session()->regenerate();

        if (! $user->hasPassword()) {
            // The link was mailed to this address, which confirms it once a password is set
            session()->put(SetPassword::CONFIRMED_EMAIL, $user->email);

            return redirect()->route('filament.vendor.auth.set-password');
        }

        return redirect()->intended(Filament::getPanel('vendor')->getUrl());
    }

    /**
     * The account a sign-in link is for, while that link still works. It ends when it
     * expires, is used, or the account gets another address, vendor or password.
     */
    private function magicLoginUser(Request $request, string $id): ?VendorUser
    {
        if (! $request->hasValidSignature()) {
            return null;
        }

        $user = VendorUser::find($id);
        $account = $request->query('account');

        return $user && is_string($account) && hash_equals($user->magicLoginKey(), $account) ? $user : null;
    }

    /**
     * Says the same about every link that does not work, so it does not tell whether
     * the account exists.
     */
    private function magicLoginPage(bool $expired): Response
    {
        return response()
            ->view('filament.vendor.pages.auth.magic-login', ['expired' => $expired], $expired ? 403 : 200)
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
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
