<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;

/**
 * Signs out a session that was started with an older password.
 *
 * The panels do this for their own pages. This runs in the "web" group, so
 * routes outside the panels, such as file downloads, do it too.
 */
class EndStaleSessions extends AuthenticateSession
{
    public function handle($request, Closure $next)
    {
        $user = $request->user();

        // Laravel trusts a session without a recorded password. That is not safe
        // while the password must change: it may date from the old password.
        if ($user instanceof User
            && $user->password_reset_required
            && ! $this->guard()->viaRemember()
            && ! $request->session()->has('password_hash_'.$this->auth->getDefaultDriver())) {
            $this->logout($request);
        }

        return parent::handle($request, $next);
    }

    protected function redirectTo(Request $request): string
    {
        return route('filament.app.auth.login');
    }
}
