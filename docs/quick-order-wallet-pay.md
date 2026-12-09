# 1-tap mid-event ordering (Apple Pay / Google Pay) and table cards

Decision record, 2026-12-09.

## What attendees get

- **Who can use it:** ticket holders, meaning signed-in accounts with a paid, partially refunded, confirmed or completed order for the event.
- **Where to open it:**
  - `GET /events/{event}/quick-order` (`events.quick-order`);
  - the **Order food** card on their ticket page, shown while the event is running and its kitchen takes orders;
  - a printed table card (`?table=N`).
- **What happens on the page:**
  - They pick dishes, and the page shows the exact total, including fees and taxes.
  - They pay with **Stripe's Express Checkout Element**, which shows Apple Pay or Google Pay when the device supports it.
  - **Pay with card instead** falls back to the existing card page (`tickets.pay-card`).

## How it works

1. **Quote.** `POST …/quick-order/quote` prices the cart with `OrderQuoteService`, the same pricing checkout uses. The page passes that exact amount to `stripe.elements({mode: 'payment', amount, currency})`, so the wallet sheet shows what will be charged.
2. **Place.** On wallet confirm, `POST …/quick-order` places the order through `OrderPlacementService` with method `card`. Stock, prices and charges are re-checked under lock, and a retry-safe idempotency key is used.
   - The order is then given a PaymentIntent by `StripeConnectService::createPaymentIntent`, which reuses an open PaymentIntent and uses destination charges.
   - The page calls `stripe.confirmPayment({elements, clientSecret, redirect: 'if_required'})`.
3. **Settle.** Only the existing Stripe webhook marks the order paid. The browser never does.
4. **Fulfilment.**
   - If the event delivers food to seats (`food_fulfillment = pickup_and_delivery`) and a table is known, the order is delivered to "Table N".
   - Otherwise it is a pickup order. The first pickup window is used when the event defines windows.
   - The table is also written into the order notes.
5. **When it's off.** Ordering is refused (422, and Stripe is never called) when:
   - food ordering is closed;
   - the card method isn't available to the organizer (platform approval, Stripe keys, organizer switch);
   - the person holds no ticket (403).

## Table cards

**Where to print:** Host → event → Attendees → **Print table cards** (`host.events.table-cards?from=&to=`). This opens a printable sheet:
- each card is 4 × 5 in;
- up to 100 tables at a time;
- each card has a QR that opens quick ordering with the table filled in.

The QR is a plain public URL. Ordering still requires sign-in and a ticket.

## Platform setup

- **Apple Pay domain:** Apple Pay only appears after the site's domain is registered in the Stripe Dashboard (Settings → Payment method domains). Google Pay needs no domain step.
- **Payment methods:** Apple Pay and Google Pay must be enabled in Stripe's payment method settings. The PaymentIntent uses `automatic_payment_methods`, so no code change is needed.
- **CSP:** `frame-src` now also allows `https://*.js.stripe.com`, where Stripe serves the Express Checkout frames. Every other directive is unchanged.

## Tests

`tests/Feature/QuickOrderTest.php`, with Stripe faked.
