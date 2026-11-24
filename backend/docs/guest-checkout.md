# Guest Checkout

EventBite supports buying tickets and simple food orders **without an account**, matching the
competitor baseline (Hi.Events, Ticket Tailor, Luma). Guests give a name, email and phone; the
order is placed through the same `OrderPlacementService` pipeline as account orders, so stock,
pricing, discounts, fees, taxes and idempotency are identical.

## Flow

1. **Entry** — the event page (`events/show`) sends signed-out visitors to
   `GET /events/{event}/order/guest` (`guest.checkout.show`) instead of `/login`.
   Signed-in users are redirected to the normal `checkout.tickets` flow.
2. **Choose** — `checkout/guest.blade.php` lists sellable ticket tiers and *guest-orderable*
   food (fixed-price, non-package items inside their availability window). Guests pick
   quantities, food collection (pickup/delivery where offered), pickup window, dietary tags,
   and payment method. `POST …/order/guest` (`guest.checkout.save`) validates everything,
   intersects choices with what is actually sellable, and stores them in the session cart
   (`CheckoutCart`, same session keys as the account flow).
3. **Review** — `GET …/order/guest/review` re-prices the cart with `OrderQuoteService`
   (user id `null`), shows the full charge breakdown, guest details and a discount-code field
   (`guest.checkout.code.apply/remove`). `POST …/order/guest/place` re-quotes, requires the
   quoted total to match, then calls `OrderPlacementService::placeOrder` with `is_guest`.
4. **Confirmation** — the buyer lands on `GET /guest/orders/{order}/{token}`
   (`guest.orders.show`), the private tracking page, which also serves as the order
   confirmation. A `guest_order_confirmation` notification (SMS + email) is queued through the
   normal `NotificationService` pipeline; the email is rendered by
   `App\Mail\GuestOrderConfirmation` and carries the same tracking link plus the itemized receipt.

## Data model (`orders` table)

| Column | Purpose |
| --- | --- |
| `is_guest_order` | Marks orders placed without an account |
| `guest_email` / `guest_name` / `guest_phone` | Buyer contact snapshot (also mirrored into `email` / `customer_*` so notifications and receipts work unchanged) |
| `guest_token_hash` | SHA-256 of the `gtok_…` access token (256-bit CSPRNG). The raw token is **never stored** |
| `guest_token_expires_at` | Token lifetime, `commerce.guest_token_days` (default 400 days) |

`user_id` stays `null` at purchase; see "Account creation" below.

## Security

- **Token, not enumeration** — tracking URLs are `/guest/orders/{order_uuid}/{gtok_…}`.
  `GuestOrderService::findForToken` requires the order id *and* a `hash_equals` token match,
  an unexpired token and `is_guest_order`; every failure is a plain 404.
- **Hash-only storage** — like `secure_ticket_token`, only the SHA-256 hash is persisted.
- **Rate limits** — `guest.checkout.save` 30/min, `place` 10/min, tracking reads 60/min,
  cancel/payment-reference 10/min.
- **Scope limits** — guests can only buy public tiers and fixed-price food; seat-selection
  events redirect guests to sign in (seats must attach to a holder). Customisable items,
  packages, custom-amount items and meal-package builders remain account-checkout features.
- **Payments** — unchanged: orders start `awaiting_payment`/`payment_submitted`, payment is
  only confirmed by the organizer; no card data touches EventBite (PCI scope unchanged).
- **Self-cancel** — guests may cancel only while `awaiting_payment` with nothing paid;
  `StockReturnService` returns tickets/food to stock inside a locked transaction and the
  action is written to `security_audit_logs` as `guest_order_cancelled`. Paid or submitted
  orders go through the normal cancellation policy (needs an account).
- **Payment reference** — `POST /guest/orders/{order}/{token}/payment-reference` lets a guest
  submit a transfer reference (`CustomerPaymentService::submitGuestReference`, audited as
  `actor_role = guest`).

## Guest order pages

- `guest.orders.show` — status, items, totals, payment instructions, pay-reference form,
  ticket link, cancel (when allowed), and a prompt to create an account.
- `guest.orders.ticket` — the same digital-ticket view signed-in buyers see (`checkout.ticket`),
  including the admission QR once payment is settled.

## Account creation after purchase

Registering with the same email links every guest order to the new account:
`AuthenticationService::register` calls `GuestOrderService::mergeForUser`, which sets
`user_id` on orders where `is_guest_order` and `guest_email` match (case-insensitive).
`is_guest_order` and the guest contact fields are preserved, so the orders still appear
in My tickets / order history with their guest provenance.

## Analytics / audit

- `guest_order_placed` audit-log entries (actor role `guest`) distinguish guest conversions.
- `guest_order_confirmation` is a first-class `notification_logs` trigger alongside
  `order_received`, so delivery, retries and idempotency are identical to account orders.

## Tests

`tests/Feature/GuestCheckoutTest.php` covers: public page, signed-in redirect, full
place→track→ticket flow with token security (wrong/expired/foreign tokens 404),
validation and price-mismatch guards, guest self-cancel with stock return, account merge,
and token expiry/revocation lookups.
