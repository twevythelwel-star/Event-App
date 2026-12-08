# 0007: A failed Stripe webhook is reprocessed when Stripe redelivers it

Status: Accepted (2026-12-07)

## Context

`StripeConnectService::handleWebhookEvent()` records each event in `payment_webhook_events`, unique per provider
and event id, before applying it. If applying it threw, the row was saved as `failed` and the endpoint answered 500
so that Stripe would retry. But every retry found the row already there and was answered `duplicate` without being
applied. So one failed attempt lost the event for good. The 5-minute reconciliation job recovers payment
successes, but nothing recovered `charge.refunded`, `payout.paid`, `payout.failed` or `account.updated`.

The 2026-12-07 regrade found this.

## Decision

- A redelivery takes over an earlier delivery whose row is `failed`, or `received` and not updated for
  `StripeConnectService::WEBHOOK_STALE_MINUTES` (10). The second case is a worker that died mid-event.
- The takeover is one conditional `UPDATE` back to `received`. When two redeliveries race, only one changes the
  row and reprocesses the event. The other is answered `duplicate`.
- A row that is `applied` or `ignored`, or `received` and recent, is still answered `duplicate`. Stripe is told the
  event was handled and an event already applied is never applied twice.
- Each takeover writes a `payments.webhook.retrying` warning with the event id and the earlier result.
- No schema change: the existing `result` column and timestamps hold this state.

## Consequences

- Reprocessing relies on each handler being safe to run again. They are: a payment intent checks
  `Payment::SUCCEEDED` under a row lock, payouts check their status under a row lock, and settlement refund
  adjustments are recalculated from the total refunded rather than added. A new event type must keep that property.
- An event that keeps failing is retried on Stripe's schedule (up to three days) and logged each time. After that it
  needs a person: the row stays `failed` with the error in `note`.
- Covered by `tests/Regression/StripeWebhookRetryTest`.
