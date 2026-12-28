<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Jeffgreco13\FilamentBreezy\Models\BreezySession;
use Jeffgreco13\FilamentBreezy\Models\Scopes\PanelScope;

/**
 * Gives the password reset page the two checks the panels do for their own
 * pages: the session was started with the current password, and a user with
 * two-factor authentication has passed the challenge.
 *
 * Registered as Livewire persistent middleware in AppServiceProvider, so it
 * also runs on every Livewire request from the page.
 */
class ProtectPasswordResetPage extends AuthenticateSession
{
    public function handle($request, Closure $next)
    {
        return parent::handle($request, function (Request $request) use ($next) {
            $user = $request->user();
            $panel = $user instanceof User ? $this->panelAwaitingTwoFactor($user) : null;

            if ($panel !== null) {
                return redirect()->route($panel->generateRouteName('auth.two-factor'), [
                    'next' => route('password-reset-page', absolute: false),
                ]);
            }

            return $next($request);
        });
    }

    protected function redirectTo(Request $request): string
    {
        return route('filament.app.auth.login');
    }

    /**
     * The panel whose challenge the user still has to pass, if any.
     *
     * Two-factor enrollment belongs to one panel. The new password opens all
     * of them, so enrollment in any panel counts, and so does its challenge.
     */
    private function panelAwaitingTwoFactor(User $user): ?Panel
    {
        $panels = collect(Filament::getPanels())
            ->filter(fn (Panel $panel): bool => $panel->hasPlugin('filament-breezy'));

        // Like Breezy, only look at the latest enrollment in each panel.
        $enrollments = $user->breezySessions()
            ->withoutGlobalScope(PanelScope::class)
            ->whereIn('panel_id', $panels->keys())
            ->orderBy('id')
            ->get()
            ->keyBy('panel_id')
            ->filter(fn (BreezySession $enrollment): bool => $enrollment->getAttribute('is_confirmed'));

        if ($enrollments->isEmpty() || $enrollments->contains(fn (BreezySession $enrollment): bool => $enrollment->getAttribute('is_valid'))) {
            return null;
        }

        return $panels->first(fn (Panel $panel): bool => $enrollments->has($panel->getId()));
    }
}
