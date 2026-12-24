<?php

namespace App\Http\Middleware;

use App\Models\Kiosk;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * R27: /kiosk pages work only on a paired kiosk device: its cookie (path /kiosk, httpOnly) must match an active,
 * not revoked kiosk, and the request IP must be on the kiosk's list when it has one. Anything else gets the plain
 * "This device is not set up" page (403), whatever the reason, so nothing is revealed.
 */
class KioskDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $kiosk = Kiosk::fromToken($request->cookie(Kiosk::COOKIE));
        if (! $kiosk || ! $kiosk->allowsIp($request->ip())) {
            return $request->expectsJson()
                ? response()->json(['result' => 'not_set_up', 'message' => 'This device is not set up as a kiosk. Please ask HR.'], 403)
                : response()->view('kiosk.not-set-up', [], 403);
        }
        if (! $kiosk->last_seen_at || $kiosk->last_seen_at->lt(now()->subMinute())) {
            $kiosk->forceFill(['last_seen_at' => now()])->saveQuietly();
        }
        $request->attributes->set('kiosk', $kiosk);

        return $next($request);
    }
}
