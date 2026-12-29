<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a user who must change their password to the reset page.
 *
 * Runs in the "web" group and in the auth middleware of the app and admin
 * panels. The panels register it as Livewire persistent middleware, so every
 * Livewire update is checked again against the route the component was
 * rendered on, taken from its signed snapshot.
 */
class CheckPasswordReset
{
    /**
     * Routes a user who must change their password can still reach.
     *
     * @var list<string>
     */
    private const EXEMPT_ROUTES = [
        // The reset page. Its own Livewire calls are checked against this
        // route too, so they pass.
        'password-reset-page',
        // The two-factor challenge, which the reset page sends an enrolled user to.
        'filament.*.auth.two-factor',
        // Signing out of any panel.
        'filament.*.auth.logout',
        // The Livewire endpoint itself. Each component in the payload is
        // checked against the route it was rendered on (see class docblock).
        '*livewire.update',
    ];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user instanceof User || ! $user->password_reset_required || $request->routeIs(...self::EXEMPT_ROUTES)) {
            return $next($request);
        }

        return redirect()->route('password-reset-page');
    }
}
