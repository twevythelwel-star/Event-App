# EventBite Accessibility (WCAG 2.1 AA)

This document records the critical accessibility fixes shipped for WCAG 2.1 AA
compliance, where they live, and how to verify them.

## 1. Skip-to-content link (WCAG 2.4.1 Bypass Blocks)

- `resources/views/layouts/app.blade.php`
  - `<a class="skip-link" href="#main-content">Skip to main content</a>` is the
    first focusable element in `<body>`, before the app shell.
  - `<main id="main-content" tabindex="-1">` is the skip target; `tabindex="-1"`
    lets the browser move focus to it programmatically without adding it to the
    tab order.
  - `.skip-link` is visually hidden (`top: -100px`) until `:focus`, then slides
    into view with the accent gradient and a strong outline.

**Verify:** Tab once on any page — the "Skip to main content" link appears at
the top-left; Enter jumps focus past the sidebar/header into `<main>`.

## 2. Modal focus trap (WCAG 2.1.2 No Keyboard Trap / 2.4.3 Focus Order)

- `resources/views/components/modal.blade.php`
  - The dialog keeps `role="dialog"`, `aria-modal="true"`,
    `aria-labelledby="{id}-title"` and now also `tabindex="-1"` on both the
    backdrop and the panel so it can receive programmatic focus.
  - On open, focus moves to the first focusable control (falling back to the
    close button, then the dialog itself).
  - `Tab` / `Shift+Tab` cycle within the dialog (`trapTab`).
  - `Escape`, the ✕ button, or a backdrop click closes it; focus returns to the
    element that opened it (`lastTrigger.focus()`).
  - While open, every top-level `<body>` region outside the dialog is marked
    `inert` (with an `aria-hidden` fallback for older engines) so neither
    keyboard focus nor assistive technology can reach the page behind it.

## 3. Mobile navigation drawer (WCAG 4.1.2 Name/Role/Value)

- `resources/views/layouts/app.blade.php` (inline script + markup)
  - Toggle button: `aria-expanded`, `aria-controls="appSidebar"`,
    `aria-label="Toggle Navigation Drawer"`.
  - On open (viewport ≤ 1023px only): the `<aside>` becomes
    `role="dialog" aria-modal="true" aria-label="Navigation menu"`, focus moves
    into the drawer, and `.app-main` is made `inert` (aria-hidden fallback).
  - `Tab` is trapped inside the drawer; `Escape` closes it.
  - On close, dialog semantics are removed, the background is restored, and
    focus returns to the toggle (or the previously focused element).
  - If the viewport grows past the breakpoint while open, the drawer resets to
    its desktop semantics automatically.
  - Backdrop is `aria-hidden="true"` and closes on click.

## 4. Event page tabs (WCAG 4.1.2 / ARIA Authoring Practices tabs pattern)

- `resources/views/events/show.blade.php`
  - Tablist: `role="tablist"`, `aria-label="Event sections"`.
  - Each tab: `role="tab"`, `aria-selected`, `aria-controls="pane-{name}"`,
    roving `tabindex` (active = 0, others = -1).
  - Each panel: `role="tabpanel"`, `aria-labelledby="tab-{name}-btn"`,
    `tabindex="0"`, and `hidden` toggled in sync with `.active`.
  - `switchSection()` keeps `aria-selected`, `tabindex` and `hidden` in sync.
  - ArrowLeft/ArrowRight/Home/End move between tabs and move focus to the
    newly activated panel.

## 5. Progress indicators (WCAG 4.1.2 / 1.3.1)

- Wizard (`resources/views/events/create-simple.blade.php`):
  - New `.eb-wizard-progressbar` element with `role="progressbar"`,
    `aria-valuemin="0"`, `aria-valuemax="6"`, `aria-valuenow`, and a descriptive
    `aria-valuetext` ("Step N of 6: Title"), updated by the wizard script.
  - Step-dot buttons have `aria-label="Step N: Title"` and the active dot gets
    `aria-current="step"`; the step number bubble is `aria-hidden`.
  - Each wizard panel is `role="group"` with an `aria-label`; per-step status
    messages are `role="status" aria-live="polite"`.
- Studio (`resources/views/events/create.blade.php`):
  - `.studio-progress-track` is now `role="progressbar"` with
    `aria-valuemin/max/now/valuetext/label`; the scroll-spy `completion()`
    function updates `aria-valuenow`/`aria-valuetext` as sections complete.

## 6. Decorative icons & emoji (WCAG 1.1.1)

- `resources/views/components/icon.blade.php` already renders every `<x-icon>`
  as `aria-hidden="true" focusable="false"` unless an explicit `label` prop is
  given (then `role="img" aria-label`). This is reused everywhere.
- Emoji/glyph spans marked `aria-hidden="true"` in
  `events/show.blade.php` (📅 📍 🎟️ 🍲 ℹ️ 🔗 📞 💬 ✉️ ✓ badges),
  `events/create.blade.php` (studio art is already inside an `aria-hidden`
  container; nav checks, rail note glyph, preview placeholder, live-pill dot
  and footer glyph are now hidden), and
  `components/image-placeholder.blade.php` (the placeholder emoji is hidden;
  the text label remains).
- Interactive icon-only buttons keep explicit `aria-label`s (share, settings,
  sign out, modal close, lightbox prev/next).

## 7. Color contrast (WCAG 1.4.3)

- `public/css/01-tokens.css`: `--color-text-muted` was `#8494A8`, which measured
  **3.93:1** on `--color-surface-floating` (#1B3756) — below the 4.5:1 AA
  minimum. It is now `#93A5BA`:

  | Foreground | Surface | Ratio |
  |---|---|---|
  | #93A5BA | #07111F background | 7.51:1 |
  | #93A5BA | #0B192B secondary | ~7.0:1 |
  | #93A5BA | #10243A surface | ~6.2:1 |
  | #93A5BA | #152C45 elevated | 5.64:1 |
  | #93A5BA | #1B3756 floating | 4.82:1 |
  | #93A5BA | #050C17 recessed | ~7.7:1 |

  `--color-text-secondary` (#A8B6C8) and `--color-text-primary` (#F8FAFC)
  already exceed AA (and AAA on most tiers) on every surface.

## Testing

- Automated: `tests/Feature/AccessibilityTest.php` (8 tests, 62 assertions)
  covers the skip link, drawer ARIA/script hooks, modal semantics + focus trap
  code, wizard/studio progressbars, tab semantics, hidden decorative glyphs, and
  a computed WCAG contrast check for the muted token.
  Run: `php artisan test --filter=AccessibilityTest`
- Manual checklist:
  - Keyboard-only: Tab to skip link → main content; open drawer (Escape/Tab
    trap/focus return); open any `<x-modal>` (focus trap, Escape, focus return);
    event page tabs with arrow keys.
  - Screen readers: NVDA/JAWS (Windows), VoiceOver (macOS/iOS) — verify the
    drawer announces as a dialog, tabs announce selected state, and progress
    bars announce "Step N of 6".
  - Browser tools: axe DevTools / Lighthouse accessibility audit on `/`, an
    event page, `/events/create/wizard`, and `/events/create`.

## Known follow-ups (not blocking AA)

- `events/index.blade.php`, `auth/*`, `events/preview.blade.php` and a few
  dashboard views still contain decorative emoji spans that could receive the
  same `aria-hidden` treatment in a follow-up pass.
- Livewire-driven regions should keep `aria-live`/`role="status"` on dynamic
  updates (pattern already used for toasts and the studio save indicator).
