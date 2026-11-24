# Competitive feature set

This document covers the premium-platform features added on top of the existing
multi-organizer ticketing core: real-time card payments (Stripe), interactive
analytics charts, embeddable event widgets, server-side faceted discovery, Google
Wallet passes, and customer refund requests.

---

## 1. Real-time payments (Stripe)

Card checkout is powered by **Stripe PaymentIntents**. Card details are entered in
Stripe's Payment Element on a dedicated page — EventBite never sees, stores, or logs
card numbers (PCI scope stays with Stripe).

### Flow

1. Customer places an order with a processor method (`card`, `apple_pay`,
   `google_pay`, `cash_app_pay`). `OrderPlacementService` still owns order
   creation, pricing, stock protection and idempotency.
2. `CheckoutController::place()` / `GuestCheckoutController::place()` redirect to
   the secure card page (`checkout.card-pay`) which calls
   `StripeConnectService::createPaymentIntent()`.
3. One open PaymentIntent per order+provider is reused, so refreshes never
   double-charge. The intent carries `metadata.eventbite_order_id` /
   `eventbite_payment_id` and — when the organizer has onboarded a Stripe Connect
   account — a `transfer_data.destination` so funds settle to the organizer.
4. Stripe.js confirms the payment client-side; **the webhook is authoritative**.
   The order is only marked paid by `payment_intent.succeeded` (or the existing
   reconciliation service).

### Webhooks

`POST /api/webhooks/stripe` (`PaymentWebhookController`, CSRF-exempt, throttled):

- `Stripe-Signature` is verified against `STRIPE_WEBHOOK_SECRET` with a
  timestamp tolerance (`STRIPE_WEBHOOK_TOLERANCE`, default 300s) before anything
  is parsed.
- `payment_webhook_events` enforces `(provider, event_id)` uniqueness — replays
  are acknowledged as `duplicate` without re-applying.
- Handled types: `payment_intent.succeeded`, `payment_intent.payment_failed`,
  `payment_intent.canceled`, `account.updated`, `payout.paid`, `payout.failed`.
- Amount/currency/order-id mismatches are logged at `critical` and ignored.

### Payouts

`PayoutService::startDuePayouts()` moves due scheduled payouts to `processing`
and — when `STRIPE_AUTO_PAYOUTS=true` and the organizer has a connected account —
calls `StripeConnectService::dispatchPayout()` (Stripe payout on the connected
account, idempotency-keyed). `payout.paid`/`payout.failed` webhooks complete or
fail the payout through the existing `markCompleted`/`markFailed` paths. Manual
payout methods remain the default when auto-payouts are off.

### Refunds

`StripeConnectService::refundPayment()` creates Stripe refunds for succeeded
card payments; `RefundRequestService` uses it for approved refund requests and
records an append-only `OrderAdjustment` plus stock return on full refunds.

### Configuration

| Env | Purpose |
| --- | --- |
| `STRIPE_SECRET_KEY` / `STRIPE_PUBLISHABLE_KEY` / `STRIPE_WEBHOOK_SECRET` | API + webhook verification |
| `STRIPE_API_BASE` | Defaults to `https://api.stripe.com` |
| `STRIPE_CURRENCIES` | Comma-separated supported currencies (default `USD`) |
| `STRIPE_AUTO_PAYOUTS` | Dispatch scheduled payouts to Connect accounts |
| `STRIPE_RECONCILIATION_*` | Stale-payment reconciliation tuning |

Manual methods (Zelle, Cash App, bank transfer, cash) are unchanged and still
go through host verification / cash ledger.

---

## 2. Analytics charts

- `public/js/charts.js` lazily loads Chart.js 4 and renders three chart types
  from one JSON feed: settled-revenue line (with a 7-day least-squares forecast),
  orders-per-day bar, and order-status doughnut.
- `GET /host/dashboard/chart-data?days=7|30|90|365&event=<id>` returns the series
  (`HostDashboardController::chartData`), scoped to the same organizer set as the
  dashboard. `&format=csv` streams a CSV export.
- `resources/views/components/chart.blade.php` (`<x-chart>`) renders the canvas;
  the host dashboard date-range selector reloads with `?days=` and keeps the
  existing breakdown tables collapsed under `<details>` for accessibility.

---

## 3. Embeddable widgets

Hosts configure a widget per event at **Host → event → Widget**
(`GET/POST /host/events/{event}/widget`):

- Types: `event_card`, `ticket_button`, `banner`.
- Customization: theme (dark/light/brand), accent colour, size, toggles for
  price/date/venue, active flag.
- The page shows a copy-paste snippet (iframe + `public/js/widget.js`), a live
  preview URL (`/widgets/{event}/embed?theme=…&accent=…`), and analytics.

### Public endpoints

- `GET /widgets/{event}/embed` — self-contained HTML card/button/banner. Only
  published, public events render (404 otherwise); `Cache-Control: public,
  max-age=60`.
- `POST /widgets/{event}/track` — anonymous beacon (`impression`, `click`,
  `calendar_add`, `embed_view`). CSRF-exempt for cross-origin `sendBeacon`;
  throttled 120/min; stores only an event/widget id, referrer and a hashed
  session id — no personal data.
- `GET /host/events/{event}/widget/analytics?days=N` — impressions, clicks,
  calendar adds and a per-day series.
- `GET /host/events/{event}/widget/calendar.ics` — "add to calendar" `.ics` for
  the event itself.

Tables: `event_widgets`, `widget_events`.

---

## 4. Server-side faceted discovery

`EventSearchService` (`app/Services/Discovery/EventSearchService.php`) backs
`GET /events`:

- Filters (all URL-synced via `withQueryString`): `q`, `kind`, `category`,
  `city` (+ `state`, incl. legacy `STATE:city` form), `zip`, `from`/`to` dates,
  `date=weekend` preset, `price_min`/`price_max`, `free`, `available`, `near`
  (`lat,lng` — Haversine ≤ 50 mi, `sort=distance` supported), `sort`
  (`date|price_asc|price_desc|distance`).
- Price/free/price-sort filters run in PHP over a lightweight column set because
  tier prices live in JSON with several key spellings; the page slice is then
  hydrated normally.
- Facet counts (categories, states, cities) are computed over the filtered set
  and rendered as chips on the discovery page.
- `GET /events/suggest?q=` returns type-ahead events/categories/cities (public,
  throttled).
- Every search is logged to `search_logs` (query, filters, result count, hashed
  session) — analytics powers `GET /admin/console/events/search-analytics`
  (top terms, zero-result queries, averages).

The discovery page controls now navigate with query parameters instead of
filtering only the current page client-side; pagination links preserve the
filters.

---

## 5. Google Wallet

`GoogleWalletService` issues **Generic passes** for paid, valid tickets:

- Builds the pass object, wraps it in the save-to-wallet JWT (`origJSON` +
  RSA-SHA256 signature, outer RS256 JWT) and returns a
  `https://pay.google.com/gp/v/save/<jwt>` link.
- `GET /tickets/{order}/wallet/google` (`GoogleWalletController::saveUrl`)
  authorizes the ticket holder exactly like Apple Wallet and redirects to the
  save URL (or returns JSON `{"save_url": …}` for API clients).
- `google_wallet_passes` stores the stable object id per order+user;
  `WalletPassService::orderChanged()` calls `syncOrder()` so refunds/revokes
  mark Google objects `EXPIRED` (best-effort, never breaks order updates).

Configuration (`config/services.php` → `google_wallet`):

- `GOOGLE_WALLET_ISSUER_ID` — issuer ID from Google Pay & Wallet Console.
- `GOOGLE_WALLET_SERVICE_ACCOUNT_B64` — base64 service-account JSON
  (`client_email` + `private_key`), or `GOOGLE_WALLET_SERVICE_ACCOUNT` as a
  file path / inline JSON.

Without both, the button is hidden and the endpoint returns a friendly refusal.
Apple Wallet (`/tickets/{order}/wallet.pkpass`) is unchanged.

---

## 6. Customer refund requests

`refund_requests` + `RefundRequestService`:

- Customer flow: order ticket page → **Request a refund**
  (`GET/POST /tickets/{order}/refund-request`) or **My refund requests**
  (`GET /refund-requests`). They can withdraw a still-pending request
  (`POST /refund-requests/{id}/cancel`).
- Eligibility (`ineligibilityReason`): order must have a paid, un-refunded
  balance, no open request, and the ticket must not be checked in.
- Host review: `POST /host/refund-requests/{id}/review` with
  `decision=approved|denied` + reason. Pending requests surface on the host
  dashboard's **Refund requests** section.
- Approval executes the refund atomically under row locks: Stripe orders refund
  through `StripeConnectService::refundPayment()` (idempotency-keyed); other
  orders go through `CashLedgerService::refundOrder()` with an `RR-…`
  reference. Both paths write an append-only `OrderAdjustment`, update
  `refunded_minor`/status (`paid → partially_refunded → refunded`), return stock
  on full refunds, audit-log, and notify via `NotificationService`
  (`refund_requested` / `refund_completed`).
- `RefundRequestService::analytics($organizerIds)` provides counts, approval
  rate, refunded amounts and turnaround for reporting.

This complements (does not replace) the existing event-cancellation workflow:
cancellation requests remain policy-driven; refund requests are for orders the
customer wants money back on outside a full event cancellation.

---

## API surface added

| Method & path | Auth | Purpose |
| --- | --- | --- |
| `POST /api/webhooks/stripe` | Stripe signature | Payment/payout/account webhooks |
| `GET /events/suggest` | public | Search type-ahead |
| `GET /admin/console/events/search-analytics` | admin | Search analytics |
| `GET /host/dashboard/chart-data` | host | Chart JSON / `?format=csv` |
| `GET /widgets/{event}/embed` | public | Embeddable widget |
| `POST /widgets/{event}/track` | public (throttled) | Widget analytics beacon |
| `GET/POST /host/events/{event}/widget[/…]` | host member | Widget config/analytics/calendar |
| `GET /tickets/{order}/wallet/google` | ticket holder | Google Wallet save URL |
| `GET/POST /tickets/{order}/refund-request`, `GET /refund-requests`, `POST /refund-requests/{id}/cancel` | customer | Refund request flow |
| `POST /host/refund-requests/{id}/review` | organizer | Refund decision |
| `GET /tickets/{order}/pay/card`, `GET /tickets/{order}/payment-status`, `GET /guest/orders/{order}/{token}/pay/card`, `…/payment-status` | owner / token | Card payment page + status poll |
