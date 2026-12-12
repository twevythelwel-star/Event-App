# 0010: Order abilities defer to the order operations capabilities

Status: Accepted (2026-12-11)

## Context

Two sets of rules decided who may act on an order, and they disagreed.

- `OrderOperationsService::capabilities()` is what the application enforces. The operations desk, the cash ledger,
  payment updates, cash reversals, refunds, refund-request and cancellation review, and the order-status API all ask
  it. An active membership of the order's organizer acts by its `TenantRole`. Without one, a live staff assignment to
  the order's event acts by its permissions. Refunds and reversals belong to owners and platform admins, plus system
  administrators.
- `OrderPolicy` kept its own rules. It treated anyone who manages staff (owners, platform admins, supervisors) as able
  to take payments, and let a supervisor member with a host account refund and edit items. It refused a
  payment-verifier member everything, and made refunds depend on the account holding the `event_host` role.

Only `recordCashPayment` was called, from the worker cash terminal, and that terminal also asks the ledger. `view`,
`verifyPayment`, `issueRefund` and `modifyItems` had no callers. `VerifyPaymentRequest` authorized through
`verifyPayment` but was never used. No feature lets anyone but the buyer change an order's items.

The disagreement was harmless only while nothing called the policy. The first new caller would have brought in a
supervisor's refund authority, or a payment verifier's lockout.

## Decision

- `recordCashPayment`, `verifyPayment` and `issueRefund` return the matching capability (`cash`, `verify`,
  `refund`). The policy keeps no rules of its own.
- `view` allows the buyer, anyone who verifies, collects or scans for the order (the rule the order-status API
  already uses), and a delegated administrator through `AdminAuthorization::ORDER_VIEW` (payments visibility, organizer in scope).
- The abilities take the order alone. A staff assignment is looked up by the capabilities, so callers no longer pass
  one.
- `modifyItems` and `VerifyPaymentRequest` are deleted.

## Consequences

- A change to who may handle an order's money is made once, in `OrderOperationsService::capabilitiesFor()`, and
  the policy follows.
- Compared with the previous policy: supervisor members can no longer refund; payment-verifier members can take and
  verify payments; food-collector members can view; owners act by membership whatever their account role; ticket
  checkers and food station workers can view.
- The worker cash terminal answers as before. The ledger already required the `cash` capability, and the terminal's
  `worker.active` middleware still admits only managers without an assignment.
- The order-status API shows staff who scan or collect the order's line prices and payment status. The previous
  staff security notes said these roles cannot see order financial details. This decision records the behavior as it
  is. Narrowing what those roles see is separate work.
- Covered by `tests/Authorization/OrderPolicyTest`, which checks every ability for every kind of account.
