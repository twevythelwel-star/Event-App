# EventBite Theme System (Light / Dark / System)

EventBite ships a dark-first design system with a full light theme that matches
competitor capabilities (Hi.Events, Ticket Tailor, TicketSpice, Luma). Both
themes are WCAG 2.1 AA compliant.

## How it works

| Layer | Mechanism |
| --- | --- |
| Tokens | `public/css/01-tokens.css` (dark, `:root`) and `public/css/01-tokens-light.css` (light overrides) |
| Activation | `html[data-theme="light"]` / `html[data-theme="dark"]` — the **resolved** theme |
| Preference | `html[data-theme-pref]` + `localStorage["eventbite-theme"]` = `system` \| `light` \| `dark` |
| OS fallback | `@media (prefers-color-scheme: light)` in `01-tokens-light.css` covers the no-JS case |
| No-FOUC | Inline bootstrap script in `<head>` of `layouts/app.blade.php` and `layouts/admin.blade.php`, before the stylesheet |
| Runtime | `public/js/theme-toggle.js` resolves `system` via `matchMedia`, listens for OS changes, updates `data-theme`, `color-scheme` and `<meta name="theme-color">` |
| UI | `<x-theme-toggle />` Blade component (`variant="segmented"` default, `variant="icon"` for headers) |

## Files

- `public/css/01-tokens-light.css` — light palette, gradients, shadows, plus
  structural overrides for components that carry literal dark-mode colours
  (header, sidebar, bottom nav, glass buttons, discovery chrome, modals).
- `public/css/theme-toggle.css` — segmented control + icon button styles.
- `public/js/theme-toggle.js` — preference storage, resolution, live switching,
  `window.EventBiteTheme` API (`get()`, `set(pref)`).
- `resources/views/components/theme-toggle.blade.php` — the toggle component.
- `resources/views/dashboards/settings.blade.php` — Appearance section.
- `scripts/minify-css.mjs` — bundles include `01-tokens-light.css` (right after
  `01-tokens.css`) and `theme-toggle.css`. Rebuild with `npm run minify:css`.

## Light palette (contrast-verified)

- Canvas `#F4F6FA`, surfaces `#FFFFFF` / `#F8FAFD`, recessed `#E6EBF2`
- Text `#0F172A` (17.9:1), secondary `#475569` (7.6:1), muted `#5B6B7F` (5.5:1)
- Accent `#3F6212` on white ≈ 7.1:1; white text on accent ≈ 7.1:1.
  The electric lime `#C7FF45` used in dark mode fails as text on white, so the
  light theme uses a deep lime-olive step that is AA-safe as **both** fill and
  text — the same dual role `--color-accent` plays in dark mode.
- Semantic text colours: success `#15803D`, warning `#B45309`, error `#B91C1C`,
  info `#0369A1`, purple `#6D28D9` — all ≥ ~4.9:1 on white.

## Behaviour notes

- Switching themes is instant (no reload); a `theme-transitioning` class
  animates colour properties only and is skipped under
  `prefers-reduced-motion`.
- `system` follows OS changes live; explicit `light`/`dark` ignores them.
- The ticket collectible/keepsake (`ticket-collection.css`) intentionally keeps
  its fixed brand artwork colours in both themes.
- Some deeply page-specific decorative scrims over photography intentionally
  remain dark in both themes (they sit on top of images, not the canvas).

## Testing

`tests/Feature/ThemeSupportTest.php` covers token completeness, asset presence,
the storage key, component markup, the layout bootstrap and the settings UI.
Manual checks: toggle in header + Settings → Appearance, OS light/dark flipping
with `system` selected, and contrast spot-checks on cards, forms and badges.
