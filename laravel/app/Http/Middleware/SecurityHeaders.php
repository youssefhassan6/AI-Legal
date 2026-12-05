<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protective response headers, including a nonce-based Content-Security-Policy.
 *
 * The nonce is generated here and handed to Vite, which stamps it onto the tags
 * `@vite` emits. The Blade layout passes the same nonce to `@routes`, because
 * Ziggy writes the route manifest as an inline <script> and a `script-src 'self'`
 * policy would otherwise block it on every page — taking all navigation with it.
 * Those two changes belong together; neither is safe to ship alone.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Str::random(32);

        // Vite reads this when rendering its script and style tags.
        Vite::useCspNonce($nonce);

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // Emitted unconditionally. Browsers ignore it over plaintext, so it is
        // inert until a certificate is installed and correct the moment one is —
        // rather than needing another code change then.
        $response->headers->set(
            'Strict-Transport-Security',
            'max-age=31536000; includeSubDomains'
        );

        if (config('security.csp_enabled', true)) {
            $response->headers->set(
                'Content-Security-Policy',
                $this->policy($nonce)
            );
        }

        return $response;
    }

    private function policy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            // 'unsafe-inline' is required for style, not laziness: the dashboard
            // has a Vue :style binding, which becomes an inline style attribute,
            // and style attributes cannot carry a nonce. It permits no script.
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'none'",
            "form-action 'self'",
        ]);
    }
}
