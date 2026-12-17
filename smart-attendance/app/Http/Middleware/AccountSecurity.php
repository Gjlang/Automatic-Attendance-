<?php

namespace App\Http\Middleware;

use App\Models\SecurityLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * For signed-in users, in this order:
 *  0. sign-ins without "Remember me" (shared phones; HR Admin / Super Admin always): signed out attendance.security.session_max_hours after signing in;
 *  1. admin roles without "Remember me": session ends after attendance.security.admin_idle_minutes without activity
 *     (employees keep their long session so the evening scan needs no login);
 *  2. accounts flagged must_change_password (seeded / demo accounts) must pick a new password first.
 */
class AccountSecurity
{
    /** Routes that stay reachable while a step above is pending. */
    private const OPEN = ['logout', 'profile.edit', 'password.update', 'login', 'manifest'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }
        $session = $request->session();
        if (Auth::guard('web')->viaRemember()) {
            $session->put('remembered', true); // signed back in by the remember-me cookie
        }
        // "Remember me" devices of employees stay signed in: no sign-in limit and no idle logout (until the 30-day
        // cookie expires, Logout or a password change). HR Admin / Super Admin always keep the limits.
        $remembered = $session->get('remembered') && $user->canStaySignedIn();
        $since = (int) $session->get('signed_in_at', 0);
        if (! $remembered && $since === 0) {
            $session->put('signed_in_at', now()->getTimestamp());
        } elseif (! $remembered && now()->getTimestamp() - $since > config('attendance.security.session_max_hours') * 3600) {
            SecurityLog::record('session_timeout', $user);
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => 'Please sign in again (sign-ins last '.config('attendance.security.session_max_hours').' hours).']);
        }

        if ($user->hasAdminRole() && ! $remembered) {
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

        if ($user->must_change_password) {
            return redirect()->route('profile.edit')->with('status', 'must-change-password');
        }

        return $next($request);
    }
}
