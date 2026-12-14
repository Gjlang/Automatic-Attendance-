<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Vite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every web response, and HTTPS-only in production.
 *
 * HTML pages: one Content-Security-Policy. attendance.security.csp_mode (.env CSP_MODE) decides how it is sent:
 *   enforce = the browser blocks anything outside it; report = it only warns in the console (kill switch: edit .env,
 *   then config:cache, no code upload). Scripts: this site's files plus inline <script> blocks carrying this request's
 *   nonce, never a wildcard. 'unsafe-eval' is for Alpine.js (x-data / @click expressions), 'wasm-unsafe-eval' for the
 *   face-api WebAssembly code. There are no inline on...= handlers (resources/js/app.js data attributes instead).
 * Images: blob: is the page's own camera/upload preview (URL.createObjectURL), data: the signature and QR images.
 * Non-HTML responses (JSON, downloads, photos, videos) always get a locked-down CSP, enforced.
 * Behind a load balancer, configure trusted proxies so isSecure() sees the original scheme.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('production') && ! $request->isSecure()) {
            return redirect()->secure($request->getRequestUri(), 301);
        }

        Vite::useCspNonce(); // a fresh random nonce per request; @vite tags and views (Vite::cspNonce()) use it
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // Camera and location are needed by the attendance page itself (Phases 3-5), nothing else.
            'Permissions-Policy' => 'camera=(self), geolocation=(self), microphone=(), payment=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'X-Permitted-Cross-Domain-Policies' => 'none',
        ];

        $type = (string) $response->headers->get('Content-Type');
        if (str_starts_with($type, 'application/pdf')) {
            // Chrome will not show a PDF under a sandbox / default-src 'none' policy: only forbid framing (leave proofs).
            $headers['Content-Security-Policy'] = "frame-ancestors 'none'";
        } elseif ($type !== '' && ! str_contains($type, 'text/html')) {
            $headers['Content-Security-Policy'] = "default-src 'none'; frame-ancestors 'none'; sandbox";
        } else {
            $name = config('attendance.security.csp_mode') === 'report' ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
            $headers[$name] = self::htmlPolicy(Vite::cspNonce());
        }

        if (app()->environment('production')) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value, false);
        }

        return $response;
    }

    public static function htmlPolicy(string $nonce): string
    {
        return "default-src 'self'; script-src 'self' 'nonce-{$nonce}' 'unsafe-eval' 'wasm-unsafe-eval'; "
            ."style-src 'self' 'unsafe-inline' https://fonts.bunny.net; font-src 'self' https://fonts.bunny.net; "
            ."img-src 'self' data: blob:; connect-src 'self'; worker-src 'self'; object-src 'none'; "
            ."frame-ancestors 'none'; form-action 'self'; base-uri 'self'";
    }
}
