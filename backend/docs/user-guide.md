# EventBite — User Guide

End-user documentation for attendees, hosts and event staff. Role dashboards are reached after
sign-in; guests can browse events and check out without an account where guest checkout is enabled.

---

## For attendees

### Discovering events
- `/` (home) and `/events` show published upcoming events; filter by city, category, date and
  dietary needs. `/explore` and `/food-experience` are the unified mobile/desktop discovery pages.
- Tap **Save** (heart) on any event to bookmark it — find them under **Saved** in the bottom nav
  or `/saved`.

### Buying tickets & food
1. Open the event → pick a ticket tier (early-bird pricing applies inside its window) and any
   menu items/packages. The quote updates live — check the total before confirming.
2. Choose a payment method the host enabled (card via Stripe, cash at the door, bank transfer
   with reference, etc.). Only methods the host set up appear.
3. For cash/reference orders you get a confirmation with a **QR ticket** once payment is verified.
   Card orders issue the ticket immediately after Stripe confirms.
4. Your tickets live under **My Tickets** (`/tickets`): QR code, event details, add-to-calendar
   (.ics), Apple/Google Wallet passes where enabled, transfer to another guest (if the host allows
   transfers), and refund requests per the event's cancellation policy.

### At the event
- Show your QR at the gate — each ticket admits **once**. Screenshots of an old ticket won't work
  after reissue/revoke; always use the newest ticket page.
- Food orders show pickup window/delivery status on the order; track fulfillment in My Tickets.

### Account
- `/settings` — profile, password, notification preferences, theme (light/dark/system), saved
  payment methods where offered.
- `/rewards` — loyalty wallet: points, redeemable rewards, campaigns from hosts you attend.

---

## For hosts

### Becoming a host
- Apply via the host application form; an admin reviews it. Approval grants the host role and
  creates/links your organizer workspace.

### Creating an event (wizard)
1. **Basics** — title, tagline, category, format (in-person/virtual/hybrid), expected attendance,
   age restriction, dress code, accessibility notes, languages.
2. **When & where** — date(s), times, timezone, venue details or virtual URL; location lookup can
   verify a map pin. Multi-day events supported.
3. **Tickets** — tiers with names, prices (USD/JMD), stock, per-customer limits, sale windows and
   early-bird pricing; seating map optional.
4. **Menu & packages** — items, categories, photos, dietary tags, customizable choices, meal
   packages, add-ons, stock and availability windows. Food ordering modes: preorder / event-day /
   both; fulfillment: pickup / delivery / both; pickup windows and service fee.
5. **Compliance declarations** — jurisdiction, food & alcohol declarations; required permits must
   be verified before publishing (see your compliance dashboard).
6. **Partners** — vendors (booth applications you approve) and sponsors (credited on page, flyer,
   tickets by level).
7. **Review & publish** — the readiness checklist lists anything missing; publishing is blocked
   until identity verification, policy acknowledgements and requirements are satisfied.

### Running the event
- **Host dashboard** — sales, orders, check-in counts, payout/settlement status, staff.
- **Event terminal** (`/host/events/{event}/terminal` or staff links) — QR scanner for gates;
  offline-tolerant scanning queues admissions and syncs.
- **Menu studio / schedule studio / partners studio** — edit food, timetable and sponsors after
  publishing.
- **Compliance dashboard** — identity status, policy acknowledgements, permits & expirations.
- **Cancellation** — cancel with a reason; attendees are notified and eligible refunds follow the
  published policy.

### Getting paid
- Connect your payout account in **Payment settings** (Stripe Connect). Settlement/payout reports
  live in the dashboard; disputes appear under support requests.

---

## For event staff (check-in crews)

- You receive an event-scoped assignment (ticket checker, supervisor, etc.). Open the terminal
  link from your dashboard — it only works for events you're currently assigned to.
- Scan ticket QRs with the device camera; manual code entry is supervisor-only and logged.
- Check-in is idempotent — rescanning the same ticket returns the original result, not a double
  admission. Offline scans queue safely and reconcile when connectivity returns.

---

## For administrators

- **Admin console** (`/admin`) — permission-scoped areas: events moderation, users, payments,
  compliance centre, locations/markets, reports, audit log, settings. Delegated admins see only
  their organizers; every sensitive action is audited and append-only.
- **Compliance centre** — jurisdiction rules, document review (two-person rule for approvals),
  policy versions, safety reports.
- Legal/policy pages are versioned; material changes require re-acknowledgement before
  restricted actions.

---

## Mobile experience

- One responsive codebase — no separate app. Bottom nav: **Home · Explore · Saved · My Tickets ·
  Profile** (Saved and Tickets appear when signed in).
- Installable PWA: `site.webmanifest` + service worker (`offline-sw.js`) give an app-like shell
  and limited offline ticket viewing; scanning requires connectivity for final admission.
- Themes: light/dark/system in Settings; respects `prefers-color-scheme` before first paint.
