## Summary

Ticketing, commerce and event-operations work on `feature/ticketing-commerce-ops`. The latest commits are:

- **Organizer REST API keys and signed webhooks.** Settings → Developers.
  - **API keys:** read-only and hashed. Each key is shown once, limited to its own organizer, and rate-limited separately.
  - **Webhooks:** HMAC-signed, sent for paid, refunded, cancelled and ready-for-pickup orders and for gate check-ins.
  - **Delivery safety:** an SSRF guard checks every endpoint, and each request is pinned to the address that passed the check. Failed deliveries are retried with backoff, and an endpoint switches itself off after repeated failures.
- **Post-event NPS survey.**
  - **Timing:** each settled order gets one signed survey link, 2 hours to 7 days after the event ends. Guests are included.
  - **Results:** the host sees the private NPS score and comments on the event's Reviews page.
  - **Come-back code:** each answer earns a one-use code for the organizer's next event.
- **Name badges and self check-in kiosk.**
  - **Badges:** the QR on each badge opens a signed "this badge is genuine" link. It is never the admission token.
  - **Kiosk:** full-screen self check-in that admits guests through the existing gate endpoint, then prints their badge.
- **1-tap Apple Pay / Google Pay food ordering, and table cards.**
  - **Paying:** ticket holders pay through Stripe's Express Checkout Element. The page quotes the exact total before payment, and only the Stripe webhook marks an order paid.
  - **Table cards:** each printed card has a QR that fills in the table number.

Earlier commits on the branch: walk-up box office and kitchen POS, Web Push lock-screen alerts, face-value waitlist resale, ticket PDFs, the inquiry inbox, order changes, Stripe Connect, team management, the service split, and PHPStan level 6.

Decision records are in `docs/`:
- `organizer-integrations.md`
- `post-event-surveys.md`
- `name-badges-and-kiosk.md`
- `quick-order-wallet-pay.md`

## Before deploying

- Run the migrations: organizer integrations tables, survey responses, and `orders.survey_requested_at`.
- Register the site's domain for Apple Pay in the Stripe Dashboard (Payment method domains).
- **New config:**
  - Optional: `REENGAGEMENT_DISCOUNT_PERCENT` (default 10).
  - Schedule: `surveys:send-post-event` runs hourly.
- **CSP:** `frame-src` now also allows `https://*.js.stripe.com`, for the wallet frames.

## Test plan

- [x] Full suite: 1226 tests passed (13,082 assertions).
- [x] New tests:
  - `OrganizerIntegrationsTest`
  - `PostEventSurveyTest`
  - `NameBadgesAndKioskTest`
  - `QuickOrderTest`
- [ ] Apple Pay and Google Pay on a real device against Stripe test mode, after domain registration.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
