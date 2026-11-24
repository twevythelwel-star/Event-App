# EventBite Performance

Targets (enforced by `config/performance.php` and measured by
`public/js/performance-monitor.js`):

| Metric | Budget |
| --- | --- |
| First Contentful Paint | < 1.5 s |
| Largest Contentful Paint | < 2.5 s |
| Cumulative Layout Shift | < 0.1 |
| INP / FID proxy | < 100–200 ms |
| TTI proxy | < 3.5 s |
| TTFB | < 800 ms |

## Critical CSS

- `public/css/critical.css` holds the above-the-fold styles: theme tokens
  (dark + light + `prefers-color-scheme` fallback), base typography, the app
  shell (sidebar/header/canvas), the skip link, buttons, alerts, and the
  homepage hero. It is **inlined** into `<head>` by
  `resources/views/layouts/app.blade.php`, so first paint is styled before
  any external stylesheet arrives.
- The full design system (`css/bundle-app.min.css`, ~190 KB minified) is
  **non-render-blocking**: it is preloaded (`rel="preload" as="style"`),
  applied via the `media="print" → onload` swap, with a `<noscript>`
  fallback. The critical CSS covers the shell until the bundle lands, so
  there is no flash of unstyled content.
- The Google Fonts stylesheet uses the same deferred pattern; `display=swap`
  keeps text visible in the fallback face. `preconnect` hints to
  `fonts.googleapis.com` / `fonts.gstatic.com` are already in the layout.
- When you change shell/hero styles in the bundle modules, mirror the
  change in `critical.css` (the header comment lists the source modules).

## JavaScript

- All first-party scripts are loaded with `defer`; the theme bootstrap is a
  tiny inline script that must run pre-paint (no-flash theme).
- `js/performance-optimizer.js` marks below-the-fold `<img>` elements lazy
  and exposes `window.__eventBiteVitals`.
- `js/performance-monitor.js` measures FCP/LCP/CLS/INP/TBT/TTI/TTFB, warns in
  the console on budget breaches, and beacons a sampled report to
  `POST /performance/vitals` (`PerformanceVitalsController`, throttled,
  validated, stored as a bounded ring buffer under `perf:vitals:samples`).
  Sampling: `performance.monitoring.sample_rate` (default 10%); force a
  report with `?perf_debug=1` or `?lighthouse=1`.
- `vite.config.js` sets `chunkSizeWarningLimit: 150` and splits
  `node_modules` into `vendor` / `vendor-framework` chunks so vendor weight
  is cacheable independently of app code.

## Images

- All imagery goes through `App\Support\ResponsiveImage` / the
  `<x-responsive-image>` component: `srcset`/`sizes`, intrinsic
  width/height (no CLS), WebP/AVIF sources where generated, `loading="lazy"`
  + `decoding="async"` below the fold, `fetchpriority="high"`/preload for
  the LCP hero image (`<x-preload-image>`).
- Optimized sample copies live in `public/images/optimized/` (see
  `ImagePerformanceTest`); media routes serve cached, variant-sized files.

## Caching

- `public/.htaccess`: versioned assets (`?v=<filemtime>` via
  `App\Support\AssetVersion`) get `Cache-Control: public, max-age=31536000,
  immutable`; unversioned statics get 24 h. `mod_deflate` compresses
  HTML/CSS/JS/JSON/SVG; `mod_expires` provides an Expires fallback;
  `nosniff`, `Referrer-Policy`, and `Permissions-Policy` headers are set.
- `public/offline-sw.js` (registered by `js/service-worker-registration.js`)
  is network-first for navigations and stale-while-revalidate for same-origin
  GET statics; `/api/*` and all writes always go to the network. Scan data is
  never cached — it lives encrypted in IndexedDB.
- If a CDN is placed in front (Cloudflare etc.), the `immutable` versioned
  URLs and public media cache headers are already CDN-friendly; no app change
  is needed. Cache invalidation is by asset version, not by purge.

## Database / query caching

- `App\Services\Discovery\HomeSections` caches `upcoming()` (60 s),
  `build()` per market (120 s), and the target-market lists (300 s) using
  the TTLs in `config/performance.php → cache`. TTLs are env-overridable.
- `App\Providers\AppServiceProvider` registers `saved`/`deleted` listeners
  on `Event` and `TargetMarket` that call `HomeSections::flush()`, so
  publishes, edits and cancellations invalidate the homepage caches
  immediately — the TTL is only a safety net.
- `HomeController` caches the enabled-markets list (`perf:markets:all`).
- Migration `2026_11_17_000078_add_public_listing_index_to_events` adds the
  composite index `events_public_listing_idx (status, visibility,
  event_date_iso)` used by every public discovery query.
- `AppServiceProvider` already logs `database.slow_query` warnings for
  queries over `app.slow_query_threshold_ms` — use the log drain as the
  query-performance alert.

## Monitoring & budgets

- `config/performance.php` is the single source of truth for budgets,
  sampling, endpoint, and cache TTLs.
- Reports land in the cache key `perf:vitals:samples` (bounded ring buffer,
  newest 200). Budget breaches also emit a `performance.budget_exceeded`
  warning log — point your log-based alerting at that channel.
- **Lighthouse CI**: run `npx lighthouse <url> --preset=desktop` (and
  `--form-factor=mobile --throttling-method=simulate` for the slow-3G
  profile) against `/` and an event detail page; assert the budgets above.
  Add the runs to CI once a deploy target exists — the app itself exposes
  everything Lighthouse needs (preloads, srcset, deferred CSS/JS, SW).

## Tests

`tests/Feature/PerformanceOptimizationsTest.php` covers the critical-CSS
inline, deferred stylesheet pattern, monitor script + endpoint, config
file, `.htaccess` caching/compression rules, homepage cache keys, and the
listing index migration.
