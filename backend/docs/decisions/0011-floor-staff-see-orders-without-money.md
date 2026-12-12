# 0011: Staff who only scan or collect see orders without money

Status: Accepted (2026-12-11)

Settles the open point in [0010](0010-order-abilities-defer-to-order-operations.md) about what staff who scan or
collect may see of an order.

## Context

The order-status API (`GET /api/v1/orders/{order}/status` and its event stream) is open to the buyer and to anyone
who verifies, collects or scans for the order. Everyone got the same payload: line prices, order totals, the amount
paid, the payment status, history notes such as "payment awaiting_payment → paid", and the buyer's modification
window, whose reason can name the payment status.

The staff security notes said ticket checkers and food station workers cannot see order financial details. The worker
terminal already follows that rule: its food view shows no prices, only whether the order is cleared for handover.

## Decision

- The buyer, and staff with the `verify` or `cash` capability, get the full payload as before.
- Staff with only the `scan` or `collect` capability get the order without `status`, `status_label`, `totals`,
  `modification`, item `unit_minor`, `line_total_minor` and `currency`, or history `status` and `note`. They get
  `cleared_for_handover` instead: `Order::isEligibleForHandover()`, the yes/no the worker terminal shows.
- Access itself is unchanged: who may open the order is still decided as in 0010.

## Consequences

- Floor staff can still tell whether to hand food over without seeing what the order cost or how it was paid.
- The payload has two shapes. A client that reads `status` or `totals` must expect them to be absent for staff. The
  only client in this repository is the buyer's ticket page, which gets the full payload.
- Organizer reports, exports and live dashboards are unaffected. They are open only to people who manage the event.
- Covered by `tests/Authorization/OrderStatusPayloadAuthorizationTest`. Its staff tests fail against the previous code.
