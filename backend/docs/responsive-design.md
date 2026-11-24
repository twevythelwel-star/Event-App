# EventBite Unified Responsive Design System

EventBite serves **one markup tree for every device**. There is no separate
"mobile" view tree and no User-Agent sniffing: controllers always render the
same Blade views, and CSS media queries adapt the layout to the viewport.

## What changed (and why)

| Before | After |
| --- | --- |
| `HomeController::isMobile()` / `EventController::isMobile()` sniffed the UA string (`iPhone`, `iPad`, `Android`, …) | Methods removed; `GET /` always renders `welcome`, `GET /events/{id}` always renders `events.show` |
| `resources/views/mobile/*.blade.php` duplicate view tree (home, event-details, explore, food-experience) | Deleted. `mobile.home` → `welcome`; `mobile.event-details` → `events.show`; explore/food moved to `resources/views/pages/` |
| iPad got the "mobile" experience via UA string; narrow desktop windows got the desktop layout | Breakpoints are viewport-width based — an iPad in landscape and a narrow desktop window both get the tablet/desktop layout appropriately |
| Mobile views bypassed the token system (hard-coded hex colours) | All views use `var(--color-*)`, `var(--space-*)`, `var(--radius-*)` tokens |
| `/mobile/explore`, `/mobile/food-experience` | Canonical `/explore` (`explore.index`) and `/food-experience` (`food.experience`); legacy paths 301-redirect |

`MobileController` is kept only to serve the two discovery pages and is marked
`@deprecated`.

## Breakpoint system

Canonical breakpoints (see `public/css/10-responsive.css`):

| Name | Range | Behaviour |
| --- | --- | --- |
| compact | ≤ 390px | Token/spacing tweaks only (page padding, table cell padding) |
| mobile | < 640px | Single-column layouts, customer bottom nav visible, sticky purchase bar on event pages |
| tablet | 640–1023px | Two/three-column grids, sidebar becomes a modal drawer (`mobile-menu-toggle`) |
| desktop | ≥ 1024px | Full multi-column layouts, sidebar navigation |
| wide | ≥ 1440px | `--layout-max-width` widens to 1400px |

Rules of thumb:

- **Mobile-first**: base styles target the smallest viewport; `min-width`
  media queries enhance upward. `max-width` queries are only for genuinely
  phone-only adjustments.
- Media queries cannot read CSS custom properties, so breakpoints are literal
  pixel values. The JS mirror lives in `public/js/responsive-utils.js`
  (`window.EventBiteResponsive`) — use it only when a script genuinely needs
  the viewport class; prefer CSS first.
- The script sets `data-eb-viewport="compact|mobile|tablet|desktop|wide"` on
  `<html>` and fires an `eb:breakpoint` `CustomEvent` on change.

## Responsive utilities (`public/css/10-responsive.css`, module 10)

Loaded via `bundle-app.min.css` / `bundle-admin.min.css`
(`scripts/minify-css.mjs` — run `npm run minify:css` after editing any
`public/css/*.css`).

- Visibility: `.eb-only-mobile` (<640px), `.eb-hide-mobile-up` (≥640px),
  `.eb-only-tablet` (640–1023px); plus existing `.desktop-only`,
  `.eb-hide-mobile`, `.eb-hide-desktop`.
- Touch: `.eb-touch-target` guarantees a 44×44px tap target; coarse-pointer
  media queries enlarge `.eb-btn-sm` / `.eb-customer-nav-item`.
- Layout: `.eb-rail` (horizontal snap-scrolling card rail that becomes a
  fluid grid ≥1024px), `.eb-grid-auto` (auto-fill fluid grid),
  `.eb-stack` + `.eb-stack-row-md` / `.eb-stack-row-lg`.
- Device chrome: `.eb-safe-top` / `.eb-safe-bottom` (`env(safe-area-inset-*)`),
  `.eb-content-bottom-pad`.

## Components

- `x-event-card`, `x-responsive-image`, `x-customer-bottom-nav` etc. are
  inherently responsive — card grids use `repeat(auto-fill, minmax(min(100%, …), 1fr))`
  or the breakpoint rules in `02-typography-layout.css`.
- The event detail page (`events/show`) has dedicated responsive rules in
  `07-page-specific.css` (hero aspect ratios, sticky tab bar, sticky purchase
  bar `.eb-buy-bar` below 1024px).
- Checkout (`checkout/*`) inherits the same shell, grids and touch targets.

## Testing

- `tests/Feature/ResponsiveDesignTest.php` — asserts identical views across
  iPhone/iPad/Android/desktop user agents, the absence of `isMobile`, the
  legacy redirects, and the presence of the CSS/JS responsive modules.
- `tests/Feature/MobileExperienceAndPerformanceTest.php` — image-system and
  performance checks now run against the unified pages.
- `tests/Feature/AccessibilityTest.php`, `RobotsTxtTest.php` continue to pass;
  `robots.txt` still disallows the legacy `/mobile` redirect stubs.

Manual checklist: 360px, 390px, 768px, 1024px, 1440px, 1920px widths; rotate a
tablet; verify the drawer nav, bottom nav, purchase bar and checkout remain
usable with touch (`pointer: coarse`).
