# 0014: Closed events take no money, refused on the server at every door

Status: Accepted (2026-12-12)

## Context

Decision 0012 stamps an event completed and closes its ordering flag, and decision 0013 makes "past" one rule. A
purchase was still possible after an event ended:

- Each flow checked `is_ordering_open` and `status === 'published'` its own way. The flag is only switched off when the
  scheduler stamps the event, which runs every five minutes, and a host or administrator could switch it back on. Until
  the stamp, and after any mistaken toggle, a finished event still sold.
- The checkout steps (choosing tickets, saving food, applying a code, joining the waitlist), quick orders, the
  `/api/v1/events/{slug}/orders` endpoint, order changes, ticket resale and starting a Stripe payment for an existing
  order did not look at the event's lifecycle at all.
- The event page hid its buttons only through the availability label, which follows the date, not the end.

These are all the routes that create an order or start a payment, found with `php artisan route:list --method=POST`
and by reading every caller of `OrderPlacementService::placeOrder` and `StripeConnectService::createPaymentIntent`:

| Route | Creates |
| --- | --- |
| `events/{event}/order` (orders.store) | Order (form and JSON) |
| `events/{event}/order/tickets`, `/food`, `/checkout`, `/checkout/code`, `/waitlist` | Cart, ticket holds, waitlist place, order, card payment |
| `events/{event}/order/guest`, `/guest/review/code`, `/guest/place` | Guest cart, guest order, card payment |
| `events/{event}/quick-order`, `/quick-order/quote` | Food order and wallet payment |
| `api/v1/events/{eventSlug}/orders` | Order and card payment (API) |
| `api/v1/orders/{order}` (PATCH), `tickets/{order}/modify` | Added or repriced items |
| `worker/events/{event}/walk-up` | Paid cash order at the door |
| `resale/tickets/{ticket}` | Resale listing, sold on to the waitlist |
| `tickets/{order}/pay/card`, `guest/orders/{order}/{token}/pay/card` | Stripe PaymentIntent for an unpaid order |

## Decision

- `EventPurchaseEligibility::isClosed()` is the one rule. An event is closed to purchases when it is cancelled, when
  `EventLifecycle::of()` says completed (stamped, or its resolved end has passed), or when `EventLifecycle::hasEnded()`
  says it is past (an event with no end time, from the day after its date). It never reads `is_ordering_open`, so a
  wrong toggle cannot reopen a finished event.
- The notice is fixed: "This event has ended. Purchases and food orders are no longer available. You can still explore
  the event, view photos, and read reviews." A cancelled event says it was cancelled instead.
- The rule is enforced twice on the server:
  - **On the route.** The `event.purchasable` middleware (`EnsureEventOpenForPurchases`) sits on every route in the
    table above except resale and the card-payment pages. It resolves the event from `{event}`, `{eventSlug}` or
    `{order}`, sends pages back to the event with the notice, and answers JSON with 409 and `code: event_closed`.
    Removing a code, leaving a waitlist and the other `DELETE` steps stay open, since they take no money.
  - **In the services.** `OrderPlacementService::placeOrder` checks before validation and again under the event row
    lock, so every order path (checkout, guest, API, quick order, walk-up) is covered even if a route loses its
    middleware. `StripeConnectService::createPaymentIntent` refuses to start a new payment. `WaitlistService::join`,
    `OrderModificationService::modify` and `TicketResaleService::list` refuse too.
- `EventClosedForPurchasesException` extends `OrderPlacementException`, so every flow that already shows an order
  problem to the buyer shows this one. Where nothing catches it, it renders as 409 JSON or a redirect with the notice.
- The event page computes `purchasesClosed` once (`EventPageData::purchaseOptions`). It shows the notice above the
  details and in the ticket panel. The ticket, food and sticky buy-bar buttons depend on `canOrder`, which is now false
  for a closed event. The menu, tiers, photos and reviews still show.

These stay open, on purpose:

- **Payments already started.** A Stripe payment opened before the end is reused by `createPaymentIntent` before the
  check, and `PaymentWebhookController` and the reconciliation command never ask the rule, so they still settle.
- **Payment references** (`tickets/{order}/payment-reference` and the guest version). They report money already sent
  for an order placed before the end, so they settle that order rather than start a new purchase.
- **Refunds, cancellations and corrections.** Refund requests and their review, `CashLedgerService` refunds,
  cancellation requests, host and admin payment decisions (`api/v1/operations/orders/{id}/payment`), cash recorded
  against an existing order, admin order review, receipts, invoices, tickets and order history never ask the rule.
- **Host-side issuing.** Complimentary tickets, pass issuing and waitlist offers are host tools, not purchases. They are
  left to the host, and an offer still ends in `placeOrder`, which refuses it.
- **Ticket transfers.** A transfer moves an existing ticket and takes no money.

## Consequences

- A new route that sells something needs `event.purchasable`, and a new service that takes money must call
  `EventPurchaseEligibility::ensureOpen()`. `ClosedEventPurchaseLockdownTest` walks every route in the table above
  against a completed event, with the ordering flag switched back on, and checks that no order, resale listing,
  waitlist place or payment is created.
- An event with no stored end and no end time closes from the day after its date (decision 0013's rule), not at the
  moment it finishes. Hosts who want it closed sooner mark it completed (decision 0012).
- A buyer whose card payment had not started before the end can no longer pay by card. The order stays pending, and the
  host can still record a payment or cancel it.
- An idempotent retry of an order placed before the end, sent after the end, is refused rather than replayed. It
  creates nothing, and the original order is unchanged.
