# Mobile Optimization — EventBite

EventBite serves **one responsive view tree** for every device (see `docs/responsive-design.md`).
There is no User-Agent sniffing and no separate mobile markup; mobile optimization is delivered
through CSS breakpoints, a small progressive-enhancement script, safe-area handling and a
bounded analytics beacon.

## Architecture

| Layer | File | Role |
|---|---|---|
| Styles | `public/css/10-responsive.css` | Breakpoints, touch targets, layout collapse |
| Styles | `public/css/11-mobile-enhancements.css` | Phone-first polish: safe areas, input-zoom fix, sticky CTAs, reveals |
| Script | `public/js/mobile-enhancements.js` | Dynamic viewport height, scroll reveals, haptics, analytics beacons |
| Script | `public/js/responsive-utils.js` | Optional viewport helper for page scripts |
| Beacon | `POST /mobile/engagement` → `MobileAnalyticsController` | Engagement counters in cache (no table) |
| Vitals | `POST /performance/vitals` → `PerformanceVitalsController` | Core Web Vitals sample (includes `connection`) |

Both CSS modules are concatenated into `bundle-app.min.css` / `bundle-admin.min.css` by
`scripts/minify-css.mjs` (`npm run minify:css`). Edit the module, never the bundle.

## What the enhancements layer does

### Dynamic viewport height
`--app-viewport-height` tracks `visualViewport.height` (with `100dvh` support) so layouts and
sticky bars account for the mobile URL bar. `orientationchange` re-syncs after the chrome settles.

### Safe areas
`--app-safe-top/bottom/left/right` expose `env(safe-area-inset-*)`. `.eb-safe-bottom` pads the
bottom nav and `.eb-mobile-cta` clears the home indicator on notched devices.

### iOS input-zoom prevention
Under 640px all text inputs, selects and textareas are `font-size: 16px`, which stops iOS Safari
from zooming the page on focus.

### Touch targets
Under `pointer: coarse`, nav items, glass buttons and tab buttons get a 44px minimum; anything
marked `.eb-touch-target` gets the same floor.

### Sticky mobile checkout CTA
`.eb-mobile-cta` is a sticky bottom action bar (blur backdrop, safe-area padding) shown only
below 769px. Place it inside a checkout form to pin the primary action above the bottom nav.

### Scroll reveals
Elements with `.eb-reveal` fade/slide in via `IntersectionObserver`. The hidden start state only
applies when JS adds `js-reveal` to `<html>` **and** the user has not requested reduced motion;
there is also a 4s safety timeout so content can never stay invisible.

### Haptics
A 10ms `navigator.vibrate` tick fires on taps matching `[data-haptic]`, `.eb-add-btn`,
`.eb-qty-btn`, `[data-qty]` and tier radio inputs. Feature-detected; silent on iOS and when
reduced motion is requested.

### Pull / overscroll
`overscroll-behavior-y: contain` on small screens prevents the page rubber-banding into
pull-to-refresh while scrolling checkout forms.

## Mobile checkout flow

- Steps reuse the same Blade views as desktop (`checkout/_steps`, `tickets`, `food`, `review`).
- Tier selection and quantity controls are large touch targets; quantity steppers get haptics.
- Review/submit forms can wrap their actions in `.eb-mobile-cta` for a pinned mobile CTA.
- Field errors render beside inputs (`form-error`); the layout's flash alerts announce
  success/error via `role="status"`/`role="alert"`.

## Mobile navigation

- `x-customer-bottom-nav` renders the thumb-reach nav (Home, My Tickets, Orders, Profile) on
  small screens only (`eb-customer-bottom-nav-mobile-only`).
- It respects safe-area insets and the 44px touch floor.
- Header account actions collapse into the drawer on narrow screens.

## Mobile event discovery

- `/explore` and `/food-experience` serve the unified `pages/*` views; category cards use the
  photo library with generated-artwork fallback — never hot-linked stock imagery.
- Cards get a subtle `:active` scale press state on touch devices.
- Search type-ahead (`/events/suggest`) is throttled and shared across devices.

## Mobile analytics

`mobile-enhancements.js` posts fire-and-forget beacons to `POST /mobile/engagement`
(CSRF-exempt like the widget beacon, throttled 120/min, payload validated against a whitelist).

Tracked events: `view` (once per path per session), `calendar_add`, `share`, `checkout_step`,
`series_view`, `series_generate`, `reveal`.

Counters accumulate per day in the cache under `mobile_analytics:{Y-m-d}` with bounded
`paths`/`devices` maps — inspect via `Cache::get()` in tinker or a future admin widget.
Opt out per page with `?nomobile=1`.

## Push notifications & SMS

- **Web push:** the offline service worker (`service-worker-registration.js`) is the delivery
  channel; notification payloads are produced server-side by `App\Services\Notifications`.
- **SMS:** Twilio status callbacks are signature-verified at
  `POST /api/webhooks/twilio/status-callback`; credentials come from `TWILIO_*` env config and
  are never used in tests.

## Testing on real devices

1. Serve over HTTPS (service workers and haptics need a secure context; `php artisan serve`
   works on localhost).
2. Chrome DevTools device emulation covers layout, but verify on at least one iOS Safari and
   one Android Chrome device for URL-bar behaviour and safe areas.
3. Check: checkout end-to-end, bottom nav reachability, input focus zoom, calendar links,
   offline shell via the service worker.
4. `?nomobile=1` disables analytics beacons when demoing.

## Performance budgets

See `config/performance.php` and `lighthouserc.json`. Mobile LCP is protected by eager hero
images (`x-responsive-image :eager`), non-blocking font/bundle loading, and the inlined
`critical.css` shell.
