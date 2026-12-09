# Walk-up POS, lock-screen Web Push and official face-value resale

Decision record (2026-12-09). These are three features that sit next to each other at the gate and the waitlist.

## 1. Walk-up Box Office / Kitchen POS (worker terminal)

- **Where:** the "Walk-up POS" section of the staff terminal (`worker.terminal#walk-up-pos`), for staff with the `record_cash_received` permission only. It is also enforced by the route middleware.
- **What a sale is:** one real order placed through `OrderPlacementService::placeOrder` (the same inventory, holds and pricing path as online checkout), plus a cash receipt from `CashLedgerService::recordReceipt`.
  - Both run in one transaction, so a sale is either fully paid and receipted or nothing at all.
  - Short cash, a sold-out tier or a closed sale window rolls everything back.
- **Ownership:** a walk-up order belongs to **no account**. It is never the clerk's: `$walkUpStaff` forces `user_id = null`, cash only, and no guest or affiliate flags. The clerk's name is recorded in the order notes and on the receipt.
- **Buyer phone is required**, matching the cash ledger's walk-up rule. It gives the host a way to reach the buyer.
- Tickets are issued as normal, so the buyer can be admitted with the printed or shown codes.

## 2. Lock-screen Web Push (VAPID)

- **No new dependency.** The protocol is implemented natively with PHP's openssl:
  - RFC 8291 `aes128gcm` payload encryption
  - RFC 8292 VAPID ES256 JWT
  - See `App\Services\Notifications\WebPush\WebPushCrypto`, and the unit tests that decrypt the payload as a browser would.
- **Keys:**
  - Generate them with `php artisan webpush:vapid` and put them in `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY`. `VAPID_SUBJECT` is optional.
  - Push is off until both keys are set.
  - Changing the pair invalidates every browser subscription.
- **Opt-in:**
  - Settings → Notifications → "Lock-screen alerts". This is per device, using vanilla `public/js/web-push.js`.
  - Subscriptions are stored encrypted (`push_subscriptions`) and deduplicated by endpoint hash.
  - `offline-sw.js` shows the notification and opens only same-origin URLs.
- **SSRF guard:** the server POSTs to the endpoint the browser gives it, so endpoints must be https on an allow-listed browser push service.
  - The list is set by `VAPID_ALLOWED_PUSH_HOSTS` and defaults to FCM, Mozilla, Apple and Windows.
  - The guard is enforced when the subscription is stored and again before each send.
- **What is pushed:** `PUSH_TRIGGERS` in `NotificationService`.
  - **Food ready** is `pickup_instructions`, sent with `Urgency: high`.
  - **Gate alert** is `gate_admitted`, raised by the `AdmissionScanned` listener for each scan. It is **push-only** (never SMS or email). It welcomes the buyer, and it is also an early warning if a copy of their ticket was used without them.
  - Ticket issued, reissued and revoked, host announcements, and resale sold are also pushed.
- **Delivery:** push is another `notification_logs` channel (`web_push`), so it gets the same idempotency, retries and audit trail as SMS and email.
  - The recipient is the user id.
  - A 404/410 from the push service deletes that subscription.

## 3. Official face-value resale (waitlist only)

- **Who can list:**
  - the buyer of a **paid**, unrevoked, un-admitted ticket
  - on an event with the waitlist on
  - before the event ends
  - for a ticket that was not passed to someone else
- **Price:** face value is the order line's `unit_price_minor`. The seller never sets a price, and there is no open market: a listed ticket is offered only to the next person on the tier's waitlist.
- **While listed, the ticket admits nobody.** This is enforced in single-ticket scans (reason `resale_listed`) and excluded from group admission (`Ticket::notListedForResale()`).
- **States:** listed → offered (held for the next waitlisted buyer) → pending (their order placed) → sold.
  - A lapsed offer or an unpaid buyer order goes back to listed.
  - The seller can cancel only while the ticket is listed.
- **Inventory (one seat, never counted twice):**
  - When an offer is made under the event lock, the seat goes back to the tier's stock (+1) and stops counting as sold to the seller (`TicketPricing::soldByTierForEvents` subtracts offered, pending and sold listings while the seller order still holds its seats).
  - The waitlist hold then reserves it for the buyer, and the buyer's order takes it like any other seat.
  - If an offer lapses, the seat returns to the listing (stock −1) if it is still free. If it was sold meanwhile, the listing is settled as sold.
- **Settlement:** when the buyer's order is paid (`OrderStatusUpdated` → `SettleTicketResale`, and on every waitlist run), the listing is marked sold and a **refund request** for the face value is opened on the seller's order.
  - The organizer reviews it like any refund. A failure to open it is logged and the sale still stands.
  - The seller gets a `resale_sold` notification.
- **Known limits:**
  - one ticket per listing
  - matching only fills a waiting entry when enough listed tickets cover its whole quantity
  - refunds are not automatic: they go through the normal organizer review
