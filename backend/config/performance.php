<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Performance budgets, caching and monitoring
|--------------------------------------------------------------------------
|
| Single source of truth for the front-end performance work:
|  - budgets:   Core Web Vitals targets enforced client-side by
|               public/js/performance-monitor.js (console warnings + beacon).
|  - endpoint:  where sampled vitals reports are POSTed.
|  - cache:     TTLs for server-side query/result caching that keeps the
|               public pages fast without going stale for long.
|
| See docs/performance.md for the full optimization inventory.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Core Web Vitals budgets (milliseconds / unitless)
    |--------------------------------------------------------------------------
    | These mirror the "premium platform" targets: FCP < 1500ms, LCP < 2500ms,
    | CLS < 0.1, INP/TBT proxy < 200ms, TTI < 3500ms. The monitor reports
    | `budget_exceeded` per metric; keep them aligned with the Lighthouse CI
    | assertions in docs/performance.md.
    */
    'budgets' => [
        'fcp' => 1500,        // First Contentful Paint, ms
        'lcp' => 2500,        // Largest Contentful Paint, ms
        'cls' => 0.1,         // Cumulative Layout Shift, unitless
        'fid' => 100,         // First Input Delay proxy, ms
        'tbt' => 200,         // Total Blocking Time proxy (long tasks), ms
        'tti' => 3500,        // Time to Interactive proxy, ms
        'ttfb' => 800,        // Time to First Byte, ms
    ],

    /*
    |--------------------------------------------------------------------------
    | Vitals reporting
    |--------------------------------------------------------------------------
    */
    'monitoring' => [
        // Master switch; set false to disable the beacon entirely.
        'enabled' => env('PERF_MONITORING_ENABLED', true),

        // Fraction of page views that report (0..1). Keep low in production;
        // Lighthouse/local runs can force 1.0 via ?perf_debug=1.
        'sample_rate' => (float) env('PERF_SAMPLE_RATE', 0.1),

        // Always report when these query params are present (manual audits).
        'debug_params' => ['perf_debug', 'lighthouse'],

        // POST endpoint (web route, CSRF-protected, throttled).
        'endpoint' => '/performance/vitals',

        // Keep at most this many recent samples per metric bucket for the
        // lightweight in-cache dashboard data (docs/performance.md).
        'max_samples' => 200,
    ],

    /*
    |--------------------------------------------------------------------------
    | Server-side caching TTLs (seconds)
    |--------------------------------------------------------------------------
    | Homepage sections are derived from published events; a short TTL keeps
    | discovery fresh while collapsing repeated identical queries. Event writes
    | flush the homepage keys via Event::saved/deleted observers in
    | App\Providers\AppServiceProvider (see docs/performance.md).
    */
    'cache' => [
        // Whole HomeSections::build() payload, per market.
        'homepage_ttl' => (int) env('PERF_CACHE_HOMEPAGE_TTL', 120),

        // The underlying upcoming-events query shared by build() and the JSON feed.
        'upcoming_events_ttl' => (int) env('PERF_CACHE_UPCOMING_TTL', 60),

        // TargetMarket lists (enabled / featured) used by the homepage and selector.
        'markets_ttl' => (int) env('PERF_CACHE_MARKETS_TTL', 300),

        // Query-string independent "hot" cache keys prefix.
        'prefix' => 'perf:',
    ],

    /*
    |--------------------------------------------------------------------------
    | Static asset hints (consumed by docs + .htaccess comments)
    |--------------------------------------------------------------------------
    | Versioned assets (?v=<filemtime>) are served immutable for 1 year by
    | public/.htaccess; unversioned statics get 24h. Do not lower the
    | immutable TTL — cache-busting is handled by AssetVersion.
    */
    'static_assets' => [
        'versioned_ttl_seconds' => 31536000,
        'unversioned_ttl_seconds' => 86400,
    ],
];
