<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * First-touch campaign attribution: when a visitor lands with utm_* params or
 * from an external referrer, remember it in the session so checkout can stamp
 * it on the order. First touch wins — later campaigns don't overwrite it.
 */
class CaptureAttribution
{
    private const SESSION_KEY = 'checkout.attribution';

    private const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && ! $request->session()->has(self::SESSION_KEY)) {
            $attribution = [];
            foreach (self::UTM_KEYS as $key) {
                $value = $request->query($key);
                if (is_string($value) && trim($value) !== '') {
                    $attribution[$key] = mb_substr(trim($value), 0, 160);
                }
            }

            $referrerHost = $this->externalReferrerHost($request);
            if ($referrerHost !== null) {
                $attribution['referrer_host'] = $referrerHost;
            }

            if ($attribution !== []) {
                $request->session()->put(self::SESSION_KEY, $attribution);
            }
        }

        return $next($request);
    }

    private function externalReferrerHost(Request $request): ?string
    {
        $referer = (string) $request->headers->get('referer', '');
        if ($referer === '') {
            return null;
        }
        $host = parse_url($referer, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }
        // Only external referrers count; same-site navigation is not a campaign.
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        if ($appHost !== null && strcasecmp($host, (string) $appHost) === 0) {
            return null;
        }

        // Paid/organic referrers from the big platforms are useful signal; keep any host.
        return mb_substr(strtolower($host), 0, 190);
    }
}
