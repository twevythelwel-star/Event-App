<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers on every web response, so they hold wherever the app runs (Laravel Cloud has no
 * NGINX config of ours to set them). A header a response already sets (e.g. the QR artwork's own
 * Content-Security-Policy) is kept as it is.
 *
 *   Strict-Transport-Security  HTTPS requests only, outside local and testing (config security.hsts_max_age)
 *   X-Content-Type-Options     nosniff
 *   X-Frame-Options            SAMEORIGIN (no framing by other sites)
 *   Referrer-Policy            strict-origin-when-cross-origin
 *   Permissions-Policy         no camera, microphone, payment or USB access; geolocation allowed
 *                              for the same origin only (discovery "Near me" needs it)
 *
 * Content-Security-Policy is emitted per config('security.csp_mode'):
 *   off       — no CSP header
 *   report    — Content-Security-Policy-Report-Only (default; violations logged, nothing blocked)
 *   enforce   — Content-Security-Policy (blocks violations)
 * Every web response gets a per-request nonce shared with Blade as $cspNonce; inline <script>
 * blocks carry nonce="{{ $cspNonce }}". Inline on*="..." handlers are prohibited by policy and
 * have been replaced by data-csp-* attributes handled in public/js/csp-actions.js.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = $this->cspNonce($request);
        View::share('cspNonce', $nonce);

        $response = $next($request);
        $headers = $response->headers;

        $defaults = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(self), payment=(), usb=()',
        ];
        // X-Frame-Options SAMEORIGIN is the default, but a response that sets its own
        // CSP frame-ancestors (e.g. the embeddable event widget) controls framing itself.
        $csp = (string) ($headers->get('Content-Security-Policy') ?? $headers->get('Content-Security-Policy-Report-Only') ?? '');
        if (! str_contains($csp, 'frame-ancestors')) {
            $defaults['X-Frame-Options'] = 'SAMEORIGIN';
        }
        $maxAge = (int) config('security.hsts_max_age', 31536000);
        if ($request->isSecure() && $maxAge > 0 && ! app()->environment('local', 'testing')) {
            $defaults['Strict-Transport-Security'] = "max-age={$maxAge}; includeSubDomains";
        }

        foreach ($defaults as $name => $value) {
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }

        $this->applyCsp($request, $response, $nonce);

        return $response;
    }

    private function cspNonce(Request $request): string
    {
        // One nonce per request; stored on the request attributes so error views rendered
        // later in the same lifecycle reuse it.
        if (! $request->attributes->has('csp_nonce')) {
            $request->attributes->set('csp_nonce', base64_encode(random_bytes(16)));
        }

        return (string) $request->attributes->get('csp_nonce');
    }

    private function applyCsp(Request $request, Response $response, string $nonce): void
    {
        $mode = (string) config('security.csp_mode', 'report');
        $contentType = (string) $response->headers->get('Content-Type', '');
        if ($mode === 'off' || ! str_contains($contentType, 'text/html')
            || $response->headers->has('Content-Security-Policy') || $response->headers->has('Content-Security-Policy-Report-Only')) {
            return;
        }

        $policy = implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' 'strict-dynamic' https://js.stripe.com https://cdn.jsdelivr.net",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net",
            "img-src 'self' data: blob: https:",
            "font-src 'self' data: https://fonts.gstatic.com",
            "connect-src 'self' https://api.stripe.com https://*.stripe.com wss://*.stripe.com",
            // Stripe Elements; the Express Checkout Element (Apple Pay / Google Pay) frames come from *.js.stripe.com.
            'frame-src https://js.stripe.com https://*.js.stripe.com https://hooks.stripe.com',
            "worker-src 'self'",
            "manifest-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);

        if ($mode === 'enforce') {
            $response->headers->set('Content-Security-Policy', $policy);
        } else {
            $response->headers->set('Content-Security-Policy-Report-Only', $policy.'; report-uri '.route('csp.report', absolute: false));
        }
    }
}
