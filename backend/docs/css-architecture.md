# EventBite CSS architecture

## Delivery model

`resources/css/app.css` imports the design-system modules. `scripts/minify-css.mjs` minifies every module and concatenates the app and admin bundles so each layout makes one versioned stylesheet request. After editing any module, run:

```bash
npm run minify:css        # one-off rebuild
npm run minify:css:watch  # rebuild on every save while editing CSS
```

The `*.min.css` outputs (including `bundle-app.min.css` / `bundle-admin.min.css`) are generated artifacts and are **not committed** — `composer setup` and CI run `minify:css` for you. `layouts/app.blade.php` loads `css/bundle-app.min.css`; `layouts/admin.blade.php` loads `css/bundle-admin.min.css`. Page-critical rules should remain in the early modules. Module 10 handles responsive overrides, and the theme-toggle module owns light-theme overrides.

## Inline styles

Blade views must not use `style="…"` attributes for static presentation — rules belong in the cascade. `scripts/inline-styles-to-classes.mjs` converts remaining static inline styles into `.iu-*` utility classes emitted into `14-inline-utilities.css` (appended last in both bundles, so it wins ties). The script is idempotent and manifest-driven (`scripts/.inline-utilities.json`, committed — do not delete or regenerated utilities will be lost). Declarations containing Blade output stay inline as a residual `style` attribute; attributes wrapped in Blade control directives (`@if … @endif` inside the tag) are left untouched. `scripts/audit-blade-styles.mjs` reports leftover/unbalanced cases. Exceptions that must keep inline styles: `resources/views/emails/**` (mail clients strip classes), `resources/views/errors/**` and `resources/views/widgets/event-embed.blade.php` (self-contained pages that do not load the bundles), `resources/views/checkout/pdf-*.blade.php` (dompdf), and genuinely dynamic values (`style="width: {{ $pct }}%"`).

## Module ownership

- `01-tokens.css` — color, typography, spacing, radius, elevation, motion, and layout tokens. Use `var(--color-*)` instead of hardcoded hex values in application markup.
- `02-typography-layout.css` — type scale, headings, containers, grids, stacks, and responsive layout primitives.
- `03-buttons-forms.css` — canonical `eb-btn` variants/states and accessible form controls.
- `04-surfaces-cards.css` — cards, badges, alerts, and panel surfaces.
- `05-navigation-motion.css` — navigation, disclosure, focus, and reduced-motion rules.
- `06-components.css` — shared Blade component pieces and domain widgets.
- `06-progressive-disclosure.css` — progressive disclosure and conditional content.
- `07-page-specific.css` — homepage, app shell, event discovery, event detail, and event-create compositions. Do not add global selectors here.
- `08-button-variants.css` — compatibility layer for legacy button dialects. New markup must use `eb-btn` and an `eb-btn-*` variant.
- `09-icon-system.css` — dimensions and layout for the SVG icon component.
- `10-responsive.css` — width and device-specific overrides that cannot be expressed locally.
- `theme-toggle.css` — light-theme token overrides and theme-control behavior.
- `brand.css` and `animations.css` — brand assets and shared decorative motion.
- `14-inline-utilities.css` — generated `.iu-*` classes converted from former inline `style` attributes. Do not edit by hand; regenerate via `scripts/inline-styles-to-classes.mjs`.

## Buttons

Canonical usage:

```blade
<x-button variant="primary" size="md" href="/events">Explore events</x-button>
```

Variants are `primary`, `secondary`, `outline`, `ghost`, `destructive`, and `icon`. Sizes are `sm`, `md`, and `lg`. Legacy classes (`btn-glass`, `btn-gradient-*`, and `studio-button-*`) are mapped to the same base and variant rules for compatibility; do not introduce new usages. New event-detail and studio markup should migrate to `x-button`.

## Icons

Use `<x-icon name="..." size="sm|md|lg" />` for decorative icons. The component renders SVG, sets `aria-hidden="true"` and `focusable="false"` by default, and emits `role="img"` plus `aria-label` only when a label is supplied. Never use emoji or Unicode symbols as UI icons. Text arrows or symbols may remain only when they are part of readable content rather than an icon affordance.

## Colors

Application colors belong in module 01 tokens. The `legacy-*` aliases preserve older Tailwind-like values while keeping views on CSS variables. Brand, provider, and QR-safe-zone exceptions are documented beside their tokens. Printable documents and email templates may keep their own palette because email clients and print engines do not load the web bundle.

## Tests and verification

`tests/Feature/BladeComponentsTest.php` verifies canonical button selectors, SVG icon accessibility, and module delivery. Run:

```bash
npm run minify:css
php artisan view:clear
php artisan test --filter=BladeComponentsTest
```

Visual review should cover homepage, event discovery/detail, event creation, checkout, dashboards, auth, legal pages, and both themes at mobile and desktop widths.
