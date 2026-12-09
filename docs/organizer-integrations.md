# Organizer integrations: REST API keys and outbound webhooks

Decision record, 2026-12-09.

## What organizers get

Organizer owners get a **Settings → Developers** tab with two tools:

- **API keys.** Each key gives read-only REST access to the organizer's own events, orders and attendees.
- **Webhooks.** These are signed HTTPS POSTs sent when an order is paid, refunded, cancelled or ready for pickup, and when a ticket is checked in at the gate.

Co-hosts and staff don't see this tab. Only an organizer owner (`TenantRole::EVENT_OWNER`, as resolved by `App\Services\Organizers\OwnedOrganizer`) can create or revoke keys and webhooks. The team settings use the same resolver, which replaced two private copies of that lookup.

## REST API (`routes/organizer-api.php`)

- Base URL: `/api/organizer/v1`, sent with `Authorization: Bearer ebk_…`.
- Endpoints:
  - `GET /events`
  - `GET /events/{id}`
  - `GET /events/{id}/orders` (accepts `status` and `updated_since`)
  - `GET /events/{id}/attendees`
  - `GET /orders/{id}`
- Results come back as paginated JSON through API Resources in `App\Http\Resources\OrganizerApi`. `per_page` can be at most 100.
- The routes sit outside the `web` group, so they use no session, cookies or CSRF.
- **Rate limit:** each key gets 120 requests a minute (`organizer-api`).
- **Scoping:** the key decides the organizer. A record that belongs to another organizer returns 404, the same as a missing one.
- **What the API never exposes:** ticket QR tokens, secure order tokens and payment details.
- **How keys are stored:** a key is `ebk_` plus 40 random characters. Only its SHA-256 hash is stored, along with a 10-character prefix used to tell keys apart. The full key is shown once. A lost key can't be recovered; it can only be revoked and replaced.
- An organizer can have at most 10 active keys. `last_used_at` is updated at most once a minute.
- **No Sanctum:** adding a package needs approval, and a hashed bearer token is all this read-only API needs.

## Webhooks

**Events:**
- `order.paid`
- `order.refunded`
- `order.cancelled` (also sent when an order expires)
- `order.ready_for_pickup`
- `ticket.checked_in`
- `ping` (sent by the "Send test" button)

**Body:** `{"id": "<delivery uuid>", "type": "...", "created_at": "...", "data": {...order fields...}}`. Receivers should dedupe on `id`.

**Headers:**
- `X-EventBite-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">`, signed with the endpoint's `whsec_…` secret. The secret is stored encrypted and shown once.
- `X-EventBite-Event`
- `X-EventBite-Delivery`

**Where events come from:** the listener `ForwardOrderEventsToWebhooks` raises them from the existing `OrderStatusUpdated` and `AdmissionScanned` events.

**How a delivery is sent:** each delivery is a row in the delivery table plus a queued `DeliverOrganizerWebhook` job, dispatched after the transaction commits.
- Timeouts are 10 s overall and 5 s to connect. Redirects are not followed.
- Any 2xx response counts as success.
- Anything else is retried by the job releasing itself back to the queue, after 30 s, 2 min, 10 min, 30 min and 2 h. That makes at most 6 attempts.
- The job **never throws**, so a broken receiver can't fail the checkout or scan request that raised the event (this matters on the `sync` queue).
- After 15 consecutive failures the endpoint is switched off. A successful "Send test" turns it back on.
- Settings shows the last 5 deliveries for each endpoint.

**SSRF guard** (`App\Support\OutboundUrlGuard`):
- The URL must be `https://` on port 443, with no user or password in it.
- `localhost`, `*.local` and `*.internal` are refused.
- Every A and AAAA address the host resolves to must be public, so private and reserved ranges are refused.
- The guard runs when the webhook is registered and again on every delivery. The request is pinned to the approved IP with `CURLOPT_RESOLVE`, so DNS can't be swapped between the check and the send.
- If a URL starts resolving to a private address, its delivery fails permanently instead of being retried.

## Limits

- At most 5 webhook endpoints and 10 active API keys per organizer.
- Every create, revoke and delete is written to the audit log.

## Tests

`tests/Feature/OrganizerIntegrationsTest.php` covers:
- key scoping and revocation;
- signed deliveries, with the HMAC checked against the shown secret;
- private and plain-HTTP addresses being refused;
- the switch-off after repeated failures.
