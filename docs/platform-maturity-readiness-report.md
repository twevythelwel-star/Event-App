# EventBite platform maturity and production readiness

**Assessment date:** 10 December 2026  
**Scope:** Host, venue, entitlement, authorization, API, integrations, operations, accessibility, performance, recovery and Laravel Cloud practices in the current repository.  
**Decision:** **Not cleared for production transactions.** This review improves entitlement administration, tenant-team mutation safety and API input handling. Existing deployment and recovery material is useful, but provider-backed payment, tested recovery and deployment verification remain release gates.

## Changes completed

- Removed Business Suite entitlement fields from `Organizer::$fillable`, preventing normal mass assignment from granting premium access.
- Replaced the host self-enable route and form with a support/checkout-unavailable state. Added an admin-only entitlement page and action with required reason, transaction, grant/revoke timestamp and security audit entry. The page explicitly says manual entitlement is not a subscription payment or billing workflow.
- Serialized organizer team membership changes by locking the organizer row inside a transaction. The last-active-owner check and membership mutation now share that transaction, avoiding concurrent requests independently removing the final owner.
- Validated the organizer API `updated_since` parameter before date parsing. Added API regression coverage for malformed dates and bounded pagination.
- Added a system-admin entitlement authorization and audit test, host self-grant denial test and mass-assignment test.

No schema migration was needed: the existing organizer entitlement columns are reused. No billing integration or plan matrix was invented.

## Logical domain map

These are business boundaries within the existing Laravel application. They are not separate deployments or services. Ownership below identifies the current code areas that are the natural home for behavior and data; it does not imply that every capability in the target list is complete.

| Domain | Current Laravel ownership | Boundary and maturity notes |
|---|---|---|
| **A. Event Management** | `Event`, `EventController`, `EventWizardController`, event policies, location/media support | Own event lifecycle, publication, venue details, schedules, capacity and event configuration. Reusable cross-event venues are not modeled yet. |
| **B. Ticket Commerce** | `TicketType`, `Ticket`, checkout services, ticket lifecycle/token support, admission scan controllers, wallet controllers | Own ticket inventory, purchase constraints, issuance, verification, attendance and wallet presentation. Admission remains a separate eligibility decision from payment. |
| **C. Food Commerce** | `Menu`, `MenuItem`, menu customization and ingredient models, `CheckoutController`/food-order flows | Own menus, pricing, options, availability and food order lines. Inventory consumption and ordering belong here through the Inventory and Fulfillment boundaries. |
| **D. Payments and Financial Operations** | `Payment`, `CashPayment`, `ChargeRule`, payment gateway contract, reconciliation and settlement services/commands | Own payment attempts and financial records, reconciliation, refunds and host/platform reporting. Provider-backed card transactions remain a release gate per the findings below. |
| **E. Event Fulfillment** | fulfillment/order status services, kitchen/worker controllers, order status events and notification listeners | Own preparation, stations, item progress, ready state and collection verification. Food collection must remain distinct from ticket admission. |
| **F. Customer Experience** | `User`, attendee/dashboard controllers, account settings, notification jobs/listeners, order documents and support request APIs | Own profiles, history, preferences and transactional updates. Consent and provider delivery configuration need environment-level verification. |
| **G. Event Staff** | `OrganizerUser`, event worker/assignment models, `TenantRole`, `EventWorkerPermission`, assignment middleware and team controllers | Own organizer membership plus event-specific assignment/permissions. Tenant and event scoping are server-side; owner change serialization was improved in this task. |
| **H. Inventory** | `Ingredient`, inventory movement/adjustment models and checkout reservation/consumption services | Own ingredient stock, reservations, movements, adjustments and wastage. Retry/concurrency guarantees still need MySQL execution evidence. |
| **I. Analytics and Intelligence** | `AnalyticsService`, event reports, dashboard services/controllers and operational report endpoints | Own event-scoped sales, attendance, payment and operations summaries. Bound dashboard reads and realistic load profiling remain necessary. |
| **J. Platform Administration** | `AdminAuthorization`, admin controllers/routes, audit/compliance services, platform settings and organizer entitlement support | Own tenant boundaries, privileged roles, platform controls and audits. Business Suite is manually provisioned; subscription billing lifecycle is absent. |

Keep cross-domain coordination explicit through application services, events/listeners and database transactions. For example, a successful paid order may lead to ticket issuance and food fulfillment records, while payment, admission and collection retain independent states and authorization checks. Avoid moving domain tables or introducing service-to-service calls until separate scaling or ownership requirements are evidenced.

## Database and domain rules audit

No migration was added for this review. Existing migrations already define the core tables and relationships, including orders and immutable order items, independent payment attempts, refund/adjustment records, individual tickets, item-level fulfillment fields, event staff assignments, and event-scoped ingredient stock movements. The implementation is uneven in a few legacy areas, so these are audited as invariants to preserve rather than a reason to duplicate tables.

| Rule | Existing implementation found | Assessment |
|---|---|---|
| Correct event and customer ownership | Checkout derives organizer/event from the locked event and user from the authenticated account; guest checkout records guest identity separately. Menu items are selected by event ID. | Enforced in the placement service; add/retain cross-event and cross-customer tests at API boundaries. |
| Immutable purchase snapshot | `OrderPlacementService` computes server-side totals and stores order-level totals/charges. `FoodLineReserver` freezes item name, category, base/unit price, selected options, customizations, currency, vendor and preparation time. | Strong food snapshot. Confirm every ticket tier’s price/label/restriction snapshot is captured on its order line or ticket before later event edits. |
| Authoritative amount | `InitialPaymentState` consumes calculated total minor units; payment initiation derives due amount from `order.total_minor - order.amount_paid_minor`; provider reconciliation checks provider amount and currency. | Client-submitted amounts are not the source of truth. Maintain this across every payment adapter and callback. |
| Order atomicity and stock reservation | Event row is locked before tier reservation; menu rows and discount code are locked; order, lines, ticket credentials, charges, discount redemption and seat claims are created inside one transaction. | Good transaction boundary. Verify row-lock/concurrency guarantees using MySQL, not only SQLite. |
| Idempotency | Order key unique per event, duplicate requests return the existing order only for the same buyer; payment attempts have a unique idempotency key; webhook events unique by provider/event ID; individual ticket hashes unique. | Good duplicate-processing controls. Ensure new providers/operations reuse these identities. |
| Ticket issuance and verification | One `Ticket` row per ticket unit, each with a unique token hash, encrypted QR value and check-in state. Ticket rows are created after the order and order lines have been saved, inside the encompassing order transaction. | Supports independent credentials and atomic order creation. Payment eligibility is a separate gate from ticket/admission authorization and should remain explicitly tested. |
| Independent states and transitions | Payment attempts have their own status and `PaymentStatusService` transition graph. Order payment status remains on the order for legacy/manual-payment flow; fulfillment state and per-line preparation/collection fields are separate; ticket check-in is held per ticket. | Conceptual separation exists, but order `status` still carries payment lifecycle values in current compatibility paths. Avoid describing it as a purely commercial order lifecycle until migrated safely. |
| Fulfillment/inventory | Collection locks order and order item, validates collected quantity, updates fulfillment, writes handover audit and ingredient ledger in one transaction. Normal food recipe consumption happens on handover; ticket bundle recipe consumption occurs during order placement. | Different consumption timing may be intended for included ticket food, but should be explicitly documented and covered by tests. Ingredient movement schema has no per-line idempotency key; safety currently depends on serialized item counters/transaction. A concurrent MySQL retry test is warranted. |
| Refunds | Refund requests and order adjustments/payment linkage already exist; provider refund execution remains unverified per readiness findings. | Do not introduce a parallel refunds table or treat order cancellation as a payment refund. Test partial/full provider reconciliation when a real adapter is available. |
| Staff assignments | Organizer and event assignment records are separate, with permission middleware/service checks; assignment date ranges and event scoping are already represented. | Preserve server-side permission checks on each transition, not only UI restrictions. |

### Database follow-up checks

- Verify actual schema constraints and foreign keys on both SQLite and MySQL migrations before introducing any schema change. In particular, early core `orders.event_id` is nullable and later paths must enforce event ownership at the application boundary.
- Add/retain regression cases that edit catalog prices/customizations after purchase and prove order snapshots remain unchanged.
- Cover order creation rollback across stock, charges, seats, ticket issuance and notification-after-commit; cover duplicate order/payment/webhook callbacks.
- Add MySQL concurrency coverage for tier/menu reservation, ingredient consumption, ticket scan and collection transitions.
- Keep one payment-attempt model, one ticket credential model, one order-line snapshot model and one ingredient movement ledger; extend them only when a demonstrated invariant requires it.

## Engineering quality gates

The following requirements apply to each domain change, not only platform work. They extend the current [CI workflow](../.github/workflows/ci.yml); they do not authorize lowering or bypassing existing gates.

| Gate | Existing repository enforcement | Required practice |
|---|---|---|
| Static typing | PHPStan/Larastan level 6; the baseline has a ceiling of 506 entries; a unit test rejects growth and inline suppressions. | Raise the analysis level progressively and shrink the baseline as errors are fixed. Add strict types to applicable touched PHP files; current app coverage is broad but not complete. Improve typed model relationships and service contracts. |
| Architecture | Existing Form Requests, policies, focused application services and enum/domain state definitions are present. | Continue extracting business transitions from controllers and oversized services. Use Form Requests and policies on new flows, and consolidate repeated rules rather than adding parallel logic. |
| Tests | CI runs PHPUnit on SQLite and MySQL 8. The suite includes unit, feature, integration, tenant-isolation, authorization, payment, ticket and accessibility coverage. | Add behavior-focused tests for new changes and run the full gates. Preserve existing expectations; investigate defects rather than weakening assertions. |
| Frontend | Blade is the primary UI, with reusable components, generated design tokens/styles, and an npm/Vite build. | Keep Blade/Livewire patterns, remove inline styling incrementally, reuse components, preserve EventBite branding, and verify accessible responsive flows. |
| Security | Tenant scopes, policies/middleware, provider webhook signature boundaries, QR token hashing/encryption, and sensitive-log redaction are represented in code/tests. | Test each new authorization boundary and replay path, keep payment signature/amount/currency checks server-side, and preserve staff/event isolation. |
| CI/CD | Workflow runs Composer audit/validation, Pint, PHPStan, Blade view compilation, tests, PHP syntax lint, fresh migrations/seeders, Vite and CSS production bundles. Separate MySQL 8 job validates real-engine migrations and tests. | Treat all as mandatory release gates. Track failing gates to resolution; never loosen them merely to make a pipeline green. |

Existing quality evidence is configuration and repository coverage, not proof that the current branch is green. The test/bootstrap and failure limitations recorded under Verification evidence still apply.

## Implementation governance for every phase

Use this sequence for each future implementation phase and record the result in its change summary:

1. Audit the relevant existing implementation before editing.
2. Document the proposed changes and expected behavior.
3. Identify affected application and package dependencies.
4. Inspect the current database schema and state whether a migration is required.
5. Identify security risks, including tenant scope, authorization, replay, and sensitive data exposure.
6. Identify regression risks and existing behavior that must be preserved.
7. Implement in small, logically reviewable changes.
8. Run focused unit or feature tests for the changed behavior.
9. Run relevant integration and tenant/security tests.
10. Run static analysis and all applicable repository quality gates.
11. Review the resulting diff for scope, correctness, security, and unintended changes.
12. Document completed work and attach test/tool evidence; state clearly what could not be verified.

Keep changes within the requested scope. Do not make unrelated edits or remove existing functionality without a specific, documented justification. Do not run destructive operations against production or expose secrets/credentials in code, logs, command output, or reports. Do not claim completion beyond the evidence actually collected.

## Architecture findings

| Area | Current state and evidence | Readiness |
|---|---|---|
| Host accounts and tenant permissions | Organizer memberships, scoped roles and team administration exist. Owner mutation is now serialized as described above. Existing cross-tenant API tests cover key scope. | Improved; verify locking behavior with MySQL concurrency tests before relying on it at scale. |
| Multi-venue | Hosts can manage multiple organizer accounts and events carry venue details. Capacity seating is attached to event-specific venue areas/seats. No reusable venue entity with shared locations, staff, layouts or inventory was found. | Deliberately not generalized. Add reusable venue management only when shared venue lifecycle and access requirements are established. |
| Premium capabilities | Business Suite is an organizer boolean entitlement checked server-side. There is no Subscription model or billing lifecycle (plans, checkout, renewal, cancellation, provider reconciliation). Self-service grant is removed; system admins can provision with audit reason. | Entitlement gate exists; subscription commerce is not implemented. Do not represent manual grants as paid subscriptions. |
| Public API | Read-only organizer REST v1; hashed bearer-key storage, organizer-scoped queries, revocation, rate limiting and pagination. Date input validation was tightened. | Useful integration boundary; no public write API or version lifecycle commitments were added. |
| Integrations | Existing webhook delivery uses signed payloads, encrypted secrets, URL safety validation, retries and failure disablement. Webhook delivery integration tests did not pass in this environment (details below). | Needs a deterministic queue/after-commit test and delivery verification. |
| Observability and queues | Readiness endpoint checks DB/cache and operational indicators; slow queries and failed jobs are logged, and Slack alerting is best-effort. Database queue/cache are defaults; Cloud-specific managed queue guidance exists. | Code and runbooks exist; actual deployment, queue delivery and alert receipt are unverified. |
| Performance and caching | API results are bounded/paginated; selected dashboards use caching and query aggregates. Prior repository scorecard identifies host dashboard reads that load all scoped orders/events/workers. No load test or production query-plan review was performed here. | Partial; optimize and test against realistic data volume before high-throughput rollout. |
| Accessibility | Automated accessibility regression tests exist and the new admin page uses semantic table headers, labeled fields and status text. No manual keyboard/screen-reader audit was performed for the full application. | Partial; perform a full WCAG-oriented review on key purchase and operations flows. |
| Recovery and deployment | Cloud and self-managed deployment guides, backup and restore-drill scripts, migration guidance and CI configuration exist. The runbooks explicitly say media backup and restore drills require environment setup and execution. No Cloud environment or real backup restore was available to verify. | Not verified; run a staging restore drill and deployment/rollback exercise before launch. |
| Payments | The existing readiness scorecard records payment provider transactions as failing closed and no verified provider-backed settlement, signed webhook or refund path. This task did not change payment integrations. | **Release blocker for card/wallet sales.** Keep unsupported methods disabled until provider sandbox verification is complete. |

## Verification evidence

- Earlier focused run in this work session, before the final Pint pass: `BusinessSuiteTest` — **5 tests, 29 assertions passed**; host-team regression filter — **1 test, 19 assertions passed**; API tenant/revocation filter — **1 test, 22 assertions passed**.
- Earlier broader run: `BusinessSuiteTest`, `OrganizerIntegrationsTest` and `AdminConsoleSecurityTest` — **49 tests, 47 passed, 2 failed**. Both failures were existing webhook delivery expectations: one received zero HTTP calls, and one had a null response status instead of 500. The cause was not proven; the webhook integration path remains unverified.
- After the final Pint pass, PHPUnit could not open `vendor/autoload.php` as its bootstrap, including with an absolute path, though the file exists. Therefore the focused tests were not successfully rerun after formatting. A prior repository scorecard records a much broader backend run of **278 tests, 2 errors and 39 failures**; the current suite is not green.
- `vendor/bin/pint --dirty --format agent` completed; it fixed import order and class spacing in two changed controllers.
- `git diff --check` on the scoped changes reported no whitespace errors (one CRLF-to-LF warning for an edited Blade view).
- CI configuration includes SQLite and MySQL jobs, static analysis, Pint, Composer audit and frontend build. Those CI jobs were not executed as part of this assessment.

## Required before production approval

1. Restore a working, repeatable test bootstrap and rerun the scoped tests, then run the configured CI pipeline. Investigate and fix the two webhook integration failures.
2. Test organizer team-owner and inventory-sensitive transactions against MySQL with concurrent requests; SQLite tests do not establish row-lock behavior.
3. Complete provider sandbox verification for payment creation, signature-verified callbacks, amount/currency/order matching, replay/idempotency, reconciliation and refunds. Keep unavailable methods disabled until complete.
4. Perform a Cloud staging deployment and in-place migration upgrade; verify API/webhook delivery, managed queues, scheduler, alerts, secrets, HTTPS and rollback.
5. Restore database and private media into an isolated staging target using the supplied drill procedure, compare manifests and record achieved RPO/RTO.
6. Profile host dashboards and operational queries with realistic event/order volumes; bound reads and add a target-shaped load/performance test where needed.
7. Audit complete customer purchase and event-day workflows for keyboard operation, labels, focus, contrast and screen-reader feedback.
8. Define subscription plans and billing lifecycle before selling premium access, and decide whether recurring venues require a reusable venue entity and cross-event staffing model.

## References in the repository

- [Laravel Cloud deployment guide](laravel_cloud_deployment.md)
- [Production deployment and operations](production_deployment_and_operations.md)
- [Existing production readiness scorecard](final-production-readiness-scorecard.md) (earlier assessment; this report does not claim to repeat its full system test run)
- [Organizer integration guide](organizer-integrations.md)
