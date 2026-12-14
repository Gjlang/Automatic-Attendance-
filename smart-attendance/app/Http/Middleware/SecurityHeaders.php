<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every web response, and HTTPS-only in production.
 * HTML pages: CSP report-only (Alpine needs eval; see below). Everything else: enforced strict CSP.
 * Behind a load balancer, configure trusted proxies so isSecure() sees the original scheme.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('production') && ! $request->isSecure()) {
            return redirect()->secure($request->getRequestUri(), 301);
        }

        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // Camera and location are needed by the attendance page itself (Phases 3-5), nothing else.
            'Permissions-Policy' => 'camera=(self), geolocation=(self), microphone=(), payment=()',
            // Target policy, report-only until inline scripts move to Vite modules and Alpine uses its CSP build.
            'Content-Security-Policy-Report-Only' => self::html("script-src 'self'"),
        ];

        $headers += ['Cross-Origin-Opener-Policy' => 'same-origin', 'X-Permitted-Cross-Domain-Policies' => 'none'];

        // Non-HTML responses (JSON, downloads, photos) get an enforced, locked-down CSP. HTML pages keep the
        // report-only policy: Alpine.js (eval) and small inline scripts would need nonces + the Alpine CSP build first.
        $type = (string) $response->headers->get('Content-Type');
        if (str_starts_with($type, 'application/pdf')) {
            // Chrome will not show a PDF under a sandbox / default-src 'none' policy: only forbid framing (leave proofs).
            $headers['Content-Security-Policy'] = "frame-ancestors 'none'";
        } elseif ($type !== '' && ! str_contains($type, 'text/html')) {
            $headers['Content-Security-Policy'] = "default-src 'none'; frame-ancestors 'none'; sandbox";
        } else {
            // Enforced now: what the pages need today (Alpine eval, small inline scripts). It already blocks scripts,
            // styles and fonts from other sites, plugins, framing, foreign form targets and <base> tricks.
            $headers['Content-Security-Policy'] = self::html("script-src 'self' 'unsafe-inline' 'unsafe-eval' 'wasm-unsafe-eval'");
        }

        if (app()->environment('production')) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value, false);
        }

        return $response;
    }

    private static function html(string $scripts): string
    {
        return "default-src 'self'; img-src 'self' data: blob:; "
            ."style-src 'self' 'unsafe-inline' https://fonts.bunny.net; font-src 'self' https://fonts.bunny.net; "
            ."{$scripts}; connect-src 'self' data: blob:; worker-src 'self' blob:; object-src 'none'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'";
    }
}
