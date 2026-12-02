<?php

namespace App\Http\Middleware;

use App\Models\SecurityLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * For signed-in users, in this order:
 *  1. admin roles: session ends after attendance.security.admin_idle_minutes without activity
 *     (employees keep their long session so the evening scan needs no login);
 *  2. admin roles: TOTP 2FA must be set up, then passed once per session;
 *  3. accounts flagged must_change_password (seeded / demo accounts) must pick a new password first.
 */
class AccountSecurity
{
    /** Routes that stay reachable while a step above is pending. */
    private const OPEN = ['logout', 'two-factor.*', 'profile.edit', 'password.update', 'login', 'manifest'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }
        $session = $request->session();

        if ($user->hasAdminRole()) {
            $last = (int) $session->get('last_activity_at', now()->getTimestamp());
            if (now()->getTimestamp() - $last > config('attendance.security.admin_idle_minutes') * 60) {
                SecurityLog::record('session_timeout', $user);
                Auth::guard('web')->logout();
                $session->invalidate();
                $session->regenerateToken();

                return redirect()->route('login')->withErrors(['email' => 'You were signed out after a period of inactivity.']);
            }
            $session->put('last_activity_at', now()->getTimestamp());
        }

        if ($request->routeIs(...self::OPEN)) {
            return $next($request);
        }

        if ($user->needsTwoFactor()) {
            if (! $user->two_factor_confirmed_at) {
                return redirect()->route('two-factor.setup');
            }
            if (! $session->get('two_factor_passed')) {
                return redirect()->guest(route('two-factor.challenge'));
            }
        }

        if ($user->must_change_password) {
            return redirect()->route('profile.edit')->with('status', 'must-change-password');
        }

        return $next($request);
    }
}
