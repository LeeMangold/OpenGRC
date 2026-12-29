<?php

namespace App\Services;

use App\Filament\Vendor\Pages\Auth\SetPassword;
use App\Models\VendorUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Signs vendor users in through an emailed link. The session is shared with the staff
 * panels, so it may also hold a staff login and the page a staff member asked for.
 */
class VendorPortalSession
{
    public function signIn(VendorUser $user): void
    {
        $guard = Auth::guard('vendor');

        if ($guard->check() && ! $user->is($guard->user())) {
            // Also ends "remember me", but only on this device
            $guard->logoutCurrentDevice();

            session()->forget([SetPassword::CONFIRMED_EMAIL, VendorSurveyAccess::SESSION_KEY, 'url.intended']);
        }

        // Replaces the session id and destroys the old session
        $guard->login($user);
    }

    /**
     * Where to go after signing in: the page the visitor asked for if it is part of the
     * portal, otherwise the portal's start page.
     */
    public function pullIntendedUrl(): string
    {
        $portal = Filament::getPanel('vendor');
        $intended = (string) session()->pull('url.intended');
        $base = request()->getSchemeAndHttpHost().request()->getBaseUrl().'/'.$portal->getPath();
        $rest = Str::after($intended, $base);

        $isInPortal = str_starts_with($intended, $base)
            && ($rest === '' || in_array($rest[0], ['/', '?'], true))
            && ! str_contains(rawurldecode(Str::before($rest, '?')), '..');

        return $isInPortal ? $intended : $portal->getUrl();
    }
}
