# 0013: Past events stay discoverable, judged by one rule

Status: Accepted (2026-12-12)

## Context

Decision 0012 records when an event is completed. Listings decided "past" on their own:

- `EventListing::hasEnded` compared the event's start date with today in its time zone. An event running from 9 PM to
  2 AM counted as past at midnight, and one that ended at 6 PM counted as upcoming until the next day.
- The upcoming search and the homepage only loaded events dated today or later, using today's date in UTC. A running
  event could disappear from listings a few hours before it ended.
- Past events showed up only on the organizer's storefront, as a short list without a past-event marker. Search, category
  listings and the homepage had no way to show them. Cards and event pages said "Event has ended" only when the date
  had passed.

Past events were never deleted. Their pages stayed published at `/events/{id}`. They just couldn't be found.

## Decision

- `EventLifecycle::hasEnded()` is the one rule for "past". An event is past when it is completed, or when its stored
  end has passed, or, if it has no stored end, from the day after its date in its own time zone. The rule reads only
  stored columns (`completed_at`, `ends_at`, `event_date_iso`, `timezone`), so listings that load a narrow column set
  can use it. `EventListing::hasEnded` delegates to it, so every existing caller follows the same rule: search, map
  pins, the homepage, the storefront, saved events, recommendations, the attendee dashboard and certificates.
- Queries that pick candidates are supersets, and the rule makes the final call. Upcoming search and the homepage now
  include events dated yesterday or with a stored end still ahead. The past side includes events that are completed,
  have ended, or are dated no later than tomorrow.
- `/events?when=past` is a Past events tab next to Upcoming events on the discovery page. It uses the same text,
  category (`category` and the category shortcuts' `bucket`), place and date filters through
  `EventSearchService::applyFilters` and the same facets, sorted most recent first (`PastEventSearch`). Price,
  free-entry, availability and distance filters are dropped, because nothing past is on sale. The page's own filter
  script keeps `when=past` when filters change, and the canonical link includes it.
- The homepage ends with a "Recently happened" rail of the four most recent past events, linking to the Past events
  tab. The upcoming rails still show only upcoming events.
- The organizer storefront keeps its past events list and marks each one "Past event".
- Cards and the event page label a past event "Past event" (`EventListing::availability`). It already sorted before
  every on-sale state, and the event page's order buttons already depended on that state.
- URLs, slugs and records are unchanged. A past event keeps its `/events/{id}` page, and nothing is deleted or hidden
  because it ended. Cancelled events still read "Cancelled" and stay out of public listings, as before.

## Consequences

- An event that ends late the same day now leaves the upcoming listings when it ends, not the next morning. An event
  running past midnight stays listed until its end.
- The past tab checks each page against the rule after paginating. A page can show fewer cards than its size when the
  superset includes today's events that have no stored end. The upcoming search already behaved the same way.
- `EventSearchService::applyFilters` and `facets` are public, so the past search reuses them instead of copying them.
- `DiscoveryJourneyTest` used to assert that a past event never appears on the homepage. It now asserts the event stays
  out of the upcoming rails and appears under "Recently happened".
- Covered by `tests/Feature/PastEventsDiscoveryTest`: homepage, the past tab, search, category listings, host
  profile, the event page after completion, and an event running past midnight.
