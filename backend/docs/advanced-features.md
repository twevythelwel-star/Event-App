# Advanced Features — EventBite

This document covers the host-facing advanced features added on top of the core event, ticketing
and food-ordering flows: recurring event series, calendar integrations, mobile engagement
analytics and the celebration/premium-polish layer.

## Recurring event series

Hosts who run the same event on a schedule (weekly fish fry, monthly market, biweekly service)
define it once and EventBite generates one **draft event per occurrence**.

### Data model

- `event_series` — organizer, template event, title, frequency
  (`weekly` | `biweekly` | `monthly`), timezone, first occurrence date, optional end date,
  occurrence count (1–52), status (`active` | `paused` | `cancelled`).
- `events.event_series_id` — nullable FK linking each generated occurrence back to its series.

Files: `app/Models/EventSeries.php`, `app/Services/EventSeriesService.php`,
`app/Http/Controllers/EventSeriesController.php`,
`database/migrations/2026_11_18_000079_create_event_series_tables.php`.

### How it works

1. **Create** — `POST /event-series` (`event-series.store`). The host picks one of their own
   events as the template; anything they cannot manage is a 404, matching `EventController`.
2. **Schedule** — `EventSeriesService::occurrenceDates()` walks from `first_occurrence_date`
   stepping by frequency, stopping at whichever comes first: `end_date` or
   `occurrences_count` (hard cap `EventSeries::MAX_OCCURRENCES` = 52).
3. **Generate** — `POST /event-series/{series}/generate`. Each missing occurrence clones the
   template event: title, description, ticket tiers, flyer and **menu items** carry over;
   `event_date_iso`, `date_str`, `starts_at`/`ends_at` (same time-of-day and duration, re-anchored
   in the series timezone) and a unique date-suffixed slug are rewritten. Every clone is a
   **draft** — publication still goes through the normal readiness gates.
4. **Idempotent** — regenerating skips dates that already have an event, so hosts can top up a
   partially generated series safely.
5. **Manage** — `POST /event-series/{series}/status` pauses, resumes or cancels. Cancelling also
   cancels occurrences still in `draft`/`unpublished`; published occurrences stay live for
   individual management.

### UI

- `GET /event-series` — list series, create form (`events/series.blade.php`).
- `GET /event-series/{series}` — schedule summary, pending occurrence badges, generated
  occurrences with edit/view links, series controls (`events/series-show.blade.php`).

## Calendar integrations

Public, no-login "add to calendar" for published events (hidden for drafts/private — 404 like
the public page):

| Route | Purpose |
|---|---|
| `GET /events/{event}/calendar.ics` | RFC 5545 download (Apple, Google, Android, Outlook import) |
| `GET /events/{event}/calendar/google` | Redirect to a prefilled Google Calendar template |
| `GET /events/{event}/calendar/outlook` | Redirect to a prefilled Outlook.com compose deep link |

`app/Support/Ics.php` is the shared iCalendar writer (escaping + 75-octet line folding);
`CalendarIntegrationController` builds the deep links. The event detail page shows all three
links under the venue info when the event has a date.

Tickets keep their own richer `.ics` (`tickets.calendar`) that includes the ticket code — the
public event file never carries admission data.

## Social sharing & QR

- Event page share button uses `navigator.share` with clipboard fallback.
- Promotional QR (`/e/{code}` short links, `/e/{code}/qr.svg` artwork) is explicitly labelled
  "not an admission ticket"; admission QRs live on tickets only.
- QR design endpoints: `events.qr.download` (svg|png|poster), `events.qr.preview`,
  `events.qr.redesign` — see `docs/EVENT_PROMOTIONAL_QR_CODE_REPORT.md`.

## Email & SMS notifications

- Transactional mail via Laravel notifications (`app/Mail`, `app/Notifications`).
- SMS through Twilio: outbound in `App\Services\Notifications`, delivery-status callbacks are
  signature-verified at `POST /api/webhooks/twilio/status-callback`
  (`VerifyTwilioSignature`). Email webhooks are verified at `POST /api/webhooks/email`
  (`VerifyEmailWebhookSignature`).

## Mobile engagement analytics

See `docs/mobile-optimization.md`. Whitelisted beacon events are counted per day in the cache
under `mobile_analytics:{date}`.

## Premium polish

- `x-celebration` (`resources/views/components/celebration.blade.php`) — one-shot flourish for
  real milestones; rendered on the ticket page when payment is confirmed. `role="status"`,
  decorative particles `aria-hidden`, fully neutralised by `prefers-reduced-motion`.
- Scroll reveals (`.eb-reveal`), haptics, sticky mobile CTAs, dynamic viewport — all in
  `11-mobile-enhancements.css` / `mobile-enhancements.js`.
- Skeletons: `x-skeleton`, `x-loading-skeleton`, `EventBiteAnimations.showSkeleton()`.

## Tests

- `tests/Feature/EventSeriesTest.php` — schedule math, generation, idempotency, menu cloning,
  cancel semantics, authorization.
- `tests/Feature/CalendarIntegrationTest.php` — ICS content, Google/Outlook redirects,
  visibility rules, event-page links.
- `tests/Feature/MobileEnhancementsTest.php` — bundle contents, layout wiring, celebration
  component, analytics beacon validation.
