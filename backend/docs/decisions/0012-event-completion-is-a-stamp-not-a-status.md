# 0012: Event completion is a stamp, not a status

Status: Accepted (2026-12-12)

## Context

Events had four stored statuses (`draft`, `published`, `unpublished`, `cancelled`, listed in
`EventManagementService::STATUSES`) and nothing that recorded an event as over. A published event kept taking orders
until its host closed ordering, and "past" was worked out in each place that needed it, mostly from the start date
(`EventListing::hasEnded`).

`EventSchedule::resolve()` already turns an event's local dates and times into exact UTC instants. That covers events
that end after midnight (an end time at or before the start time means the next day) and multi-day events. The editor
stores the result as `starts_at` and `ends_at`.

About 60 places check `status === 'published'`, including several that must keep working after an event: the
post-event survey (sent 2 hours to 7 days after the end), reviews, certificates, the public event page, wallet passes
and the attendee's past tickets. Introducing a `completed` status would mean finding and changing every one of them.

## Decision

- The lifecycle is explicit in `App\Enums\EventLifecycle`: draft, upcoming, live, completed, cancelled and
  unpublished. `EventLifecycle::of($event)` derives it from the stored status, the completion stamp and the clock.
- Completion is stored as `events.completed_at`. The status stays `published`, so every existing published-event
  check keeps working for past events. Completing an event also closes ordering, and a completed event cannot have
  ordering reopened, by its host or by an administrator.
- Upcoming and live are derived, not stored. Live means the clock is between the resolved start and end. Storing it
  would need a second scheduled transition at the start, and it would be wrong between runs. Nothing writes based on
  it.
- The end instant is the stored `ends_at`. For older rows that have no `ends_at` but do have an end time,
  `EventSchedule::resolve()` computes it. There is no new date logic. An event with no end time is never completed
  automatically: its start passing does not end it. It stays live until someone marks it completed.
- `events:complete-ended` runs every five minutes (`withoutOverlapping`, `onOneServer`). It stamps only published
  events that are not yet completed and whose end has passed. Each stamp is one conditional update and audits
  `event_completed` with the system as the actor. Running it again, or running it at the same time as a host, completes
  and audits an event once. Drafts, unpublished and cancelled events are never stamped.
- Hosts and administrators can complete a started event by hand: `POST /events/{id}/complete` (with an optional note)
  on the host screens, and `POST /admin/console/events/{event}/complete` (with a required reason) in the admin console.
  `EventPolicy::complete` decides who may do this, and it is the same rule as `update`: active owner or
  platform-admin members, system administrators, and delegated administrators with event management for an organizer
  in scope. `EventCompletion::markCompleted` refuses events that have not started, are not published, or are already
  completed. Each manual completion is audited as `event_completed` with the actor and their note.
- An event marked completed counts as ended in public listings (`EventListing::hasEnded`), even if its date is today.
- Archived is not added. Hiding an event administratively already exists as `unpublished` (the admin console's
  unpublish action, which also closes ordering). Removing an event exists as soft deletion, which only system
  administrators can do. A separate archived state would duplicate `unpublished` and need every listing to filter it.

## Consequences

- Asking whether an event is over means checking `completed_at` or `EventLifecycle::of()`. The status alone says only
  whether the event is public.
- Completion cannot be undone in the application. A mistaken manual completion needs `completed_at` cleared by hand.
- Moving a completed event to a new date does not reopen it. The host should duplicate it instead.
- Public listings still judge an event that was not marked completed by its start date, as before. Only manual
  completion changes what they show.
- Covered by `tests/Feature/EventCompletionTest` (automatic and manual transitions, after midnight, started but not
  ended, no end time, drafts, unpublished and cancelled) and `tests/Authorization/EventCompletionAuthorizationTest`
  (the policy matrix and both routes).
