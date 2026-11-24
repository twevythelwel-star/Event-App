# Event Creation: Progressive Disclosure & Simple Setup Wizard

EventBite offers two ways to create an event:

- **Full studio** — `GET /events/create` (`events.create`): the complete form with every section.
- **Simple setup wizard** — `GET /events/create/wizard` (`events.create.wizard`): a guided six-step flow for first-time hosts.

Both post to the same `POST /events` endpoint (`events.store`), so validation, Event Compliance acknowledgement, draft handling, `creation_key` idempotency and the publication readiness check behave identically. The wizard is a presentation layer, never a shortcut around the rules.

## Routes

| Method | URI | Name | Purpose |
|---|---|---|---|
| GET | `/events/create/wizard` | `events.create.wizard` | Render the wizard (`?template=<key>` and `?draft=<id>` supported) |
| POST | `/events/create/wizard/progress` | `events.create.wizard.progress` | JSON step-completion report (throttled 120/min) |

`EventWizardController::show` applies the same host-privilege guard as `EventController::create` and records `host_wizard_seen` in the session for the dashboard checklist. `EventWizardController::progress` returns `EventWizardService::completion()` for the submitted field names.

## Wizard steps (`EventWizardService::steps()`)

1. **basics** — title, category (+ optional tagline, description, photo subject)
2. **when-where** — date/times, timezone, venue name/type/address/city/state/ZIP
3. **contact** — organizer name, phone (+ optional WhatsApp, email)
4. **tickets** — currency + dynamic `ticket_tiers[n]` rows
5. **compliance** — jurisdiction (county/municipality), food/alcohol service modes, all `decl_*` declarations
6. **review** — live summary, optional flyer, Save draft / Publish

Everything else (menu, schedule, seating, branding details, ticket designer, refund policies) stays in the full studio, reachable from the event's edit page after saving.

### Templates (`EventWizardService::templates()`)

`blank`, `community-gathering`, `food-event`, `workshop`, `music-night`. Templates are anchors to `?template=<key>` so they work without JavaScript (server-side prefill); with JS the click is intercepted and fields are filled in place. Keys map to form input names, e.g. `ticket_tiers.0.price`.

### Completion (`EventWizardService::completion()`)

Returns `{steps: {key: complete|partial|empty}, percent: int}`. The page computes the same client-side for the step dots; the progress endpoint exposes it for integrations.

## Progressive disclosure components

### `<x-progressive-section>`

`resources/views/components/progressive-section.blade.php` — a native `<details>` element, so it works without JavaScript. Props: `id`, `title`, `subtitle`, `summary` (collapsed hint), `open`, `status` (`complete|incomplete|optional`), `icon`.

Used in `events/partials/form.blade.php` to wrap the **Legal, compliance & requirements** group (food safety, Event Compliance declarations, requirements checklist). It renders collapsed by default and auto-opens when:

- a compliance-related field has a validation error (`$errors->hasAny(...)` over the compliance field/declaration keys),
- the `'compliance'` error key is present (e.g. `EventComplianceService::assertComplete`),
- the event being edited is already `published`.

An **"Show advanced options"** toggle (`data-advanced-toggle`) opens/closes every `details.eb-progressive` on the page. Anchor jumps (studio nav, "Go there" links) open a collapsed section before scrolling to it.

### `<x-tooltip>`

`resources/views/components/tooltip.blade.php` — CSS-only tooltip on a focusable `role="note"` span; the text is also the `aria-label`, so keyboard and screen-reader users get the same content. `form-field` accepts a `tip` prop that renders one inside the label.

### Section status chips

A script at the end of `form.blade.php` injects an `.eb-section-status` chip (`Complete` / `Needs attention` / `Optional`) into each `[data-studio-section]` card header, computed from required fields (and the Event Compliance declaration checkboxes for that section). It updates on input/change and when ticket/menu rows are added or removed.

## Onboarding

`dashboards/host.blade.php` shows an `.eb-onboarding-card` checklist while milestones remain: take the wizard tour (`host_wizard_seen` session flag), first draft, compliance current, first published event — computed from data the dashboard already loads. `EventWizardService::milestones()` offers the same list as a service API.

## Styles & behaviour

`public/css/06-progressive-disclosure.css` (linked in `layouts/app.blade.php`) covers `.eb-progressive`, `.eb-tooltip`, `.eb-section-status`, `.eb-advanced-toggle`, `.eb-wizard-*` and `.eb-onboarding-*`. Expand/collapse animates via `::details-content` where supported and respects `prefers-reduced-motion`; everything degrades to native `<details>`/visible steps without JavaScript.

## Tests

`tests/Feature/EventWizardTest.php` covers: wizard rendering and host guard, template prefill, the progress endpoint, a full wizard payload creating a draft via `events.store`, compliance enforcement, progressive-disclosure markup and auto-open on errors, the dashboard checklist, and `EventWizardService` step/template/completion consistency.
