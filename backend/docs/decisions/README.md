# Architecture decision records

Each record states one decision: the situation, the choice, and what follows from it. Records are never rewritten
after the fact. A later decision that changes an earlier one gets a new record that names the one it replaces.

| No. | Decision | Status |
| --- | --- | --- |
| [0001](0001-validation-in-form-requests.md) | Request validation lives in FormRequests; business rules stay in controllers and services | Accepted |
| [0002](0002-role-checks-in-middleware.md) | Role checks live in route middleware with one refusal rule | Accepted |
| [0003](0003-test-suite-layout-and-parallel-runs.md) | Tests are grouped by concern and run in parallel | Accepted |
| [0004](0004-password-hashing-through-laravel.md) | Passwords are hashed through Laravel's hasher | Accepted |
| [0005](0005-environment-differences-as-settings.md) | Behaviour that differs by environment is a named setting, not an environment check | Accepted |
| [0006](0006-entry-restrictions-fail-closed.md) | Entry restrictions the gate cannot evaluate refuse admission | Accepted |
| [0007](0007-failed-stripe-webhooks-are-retried.md) | A failed Stripe webhook is reprocessed when Stripe redelivers it | Accepted |
| [0008](0008-staff-and-menu-access-defer-to-event-policy.md) | Staff and menu access for non-members defer to EventPolicy | Accepted |
| [0009](0009-static-analysis-only-tightens.md) | Static analysis only tightens: the level never drops and the baseline never grows | Accepted |
| [0010](0010-order-abilities-defer-to-order-operations.md) | Order abilities defer to the order operations capabilities | Accepted |
| [0011](0011-floor-staff-see-orders-without-money.md) | Staff who only scan or collect see orders without money | Accepted |
| [0012](0012-event-completion-is-a-stamp-not-a-status.md) | Event completion is a stamp, not a status: the scheduler and authorized people set `completed_at` | Accepted |
| [0013](0013-past-events-stay-discoverable.md) | Past events stay discoverable, judged by one rule (`EventLifecycle::hasEnded`) | Accepted |
| [0014](0014-closed-events-take-no-money.md) | Closed events take no money, refused on the server at every door (`EventPurchaseEligibility`) | Accepted |
| [0015](0015-local-demo-admins-skip-mandatory-two-factor.md) | Mandatory admin two-factor can be switched off by a named setting for local demo sign-in | Accepted |
| [0016](0016-every-event-image-is-its-own-and-vibrant.md) | Every event image is its own, drawn from the event's details, and checked for lookalikes and dullness (`ImageInspector`) | Accepted |
