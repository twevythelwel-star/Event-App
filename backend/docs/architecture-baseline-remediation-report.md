# Architecture Baseline & Remediation Report

Branch audited: `feature/ticketing-commerce-ops` (uncommitted Larastan work included). Date: 2026-12-06.
No application code was changed to produce this report.

## Baseline at a glance

| Metric | Value |
| --- | --- |
| PHP files in `app/` | 512 (324 declare `strict_types`) |
| Controllers / Services / Models / Policies / FormRequests | 77 / 121 / 118 / 14 / 24 |
| Livewire components | 0 |
| Blade templates | 250 (19 over 300 lines) |
| Classes over 500 lines | 17 |
| Methods over 100 lines | 41 (two over 400) |
| Inline `$request->validate()` / `Validator::make()` in controllers | 164 |
| Inline role checks / `abort(403)`-style guards in controllers | 53 / 98 |
| PHPStan (Larastan level 5) | 0 new errors, 1,139 errors held in baseline |
| `composer audit` / `npm audit` | 0 advisories / 0 vulnerabilities |
| Tests | 135 Feature files (flat), 4 Unit files, SQLite `:memory:` only |

Architecture: a Laravel 13 / PHP 8.4 monolith. The UI is server-rendered Blade with three plain JS files (`app.js`, offline scanner, offline storage) and no JS framework, so it meets the Laravel-native requirement. Business logic is mostly in `app/Services`, with large controllers and views still holding a lot of logic. Multi-tenancy is by `organizer_id`, through the `BelongsToTenant` trait, `TenantScope`, `TenantContext` and `EnsureTenantAccess` middleware.

---

## P0: Fix first (correctness and security)

### 1. Tenant isolation is not enforced by the framework layer
- The `tenant` middleware alias (`EnsureTenantAccess`) is registered in `bootstrap/app.php:45` but **no route uses it**. `TenantContext::set()` is only called inside that middleware.
- So during web and API requests `TenantContext::id()` is always `null`. `TenantScope::apply()` adds no filter, and the `creating` hook in `BelongsToTenant` never assigns `organizer_id`.
- Isolation therefore depends entirely on hand-written filters and policies: 70 `allTenants()` calls, many `withoutGlobalScopes()` calls, and per-controller `whereIn('organizer_id', …)` blocks. Any query that leaves out a filter can return data across tenants.
- Branches written for a set tenant context are effectively dead code, e.g. `HostDashboardController::index` lines 67–85.
- Only 12 models use `BelongsToTenant`. 28 models with an `organizer_id` column don't, including `Payment`, `RefundRequest`, `EventWorkerAssignment`, `HostPaymentPolicy`, `RewardCampaign`, `TicketDispute` and `SecurityAuditLog`.
- `TenantScope` fails open: with no tenant set, it returns every row.

**Remediation:** pick one tenancy model and enforce it.
- (a) Resolve the tenant for every authenticated host/staff route group, from the active organizer in the session or a route parameter, through middleware.
- (b) Add `BelongsToTenant` to all organizer-owned models.
- (c) Replace scattered `allTenants()` calls with explicit `forOrganizer()` or policy-checked queries.
- (d) Add a cross-tenant regression test for each organizer-owned resource (host A cannot read or change host B's data).

### 2. `EnsureTenantAccess` leaks identifiers in 403 bodies
It returns `attempted_tenant` and `authenticated_user_id` in the error JSON. Remove both before the middleware goes into use, and log them instead.

### 3. Static analysis is not in CI
`.github/workflows/ci.yml` runs Pint, PHPUnit, the lint script and `composer audit`, but not PHPStan. Add a `composer analyse` step so the baseline can only shrink.

---

## P1: Structural debt that blocks safe change

### 4. Oversized classes (over 500 lines)
| Lines | Class |
| --- | --- |
| 1163 | `Http/Controllers/EventController` |
| 1149 | `Services/EventManagementService` |
| 1015 | `Services/OrderPlacementService` |
| 1012 | `Services/EventWorkerService` |
| 832 | `Services/HostIdentityVerificationService` |
| 828 | `Models/Order` |
| 818 | `Http/Controllers/HostDashboardController` |
| 795 | `Http/Controllers/AccountSettingsController` |
| 677 | `Services/TicketVerificationService` |
| 652 | `Services/LegalComplianceService` |
| 646 | `Models/Event` |
| 636 | `Http/Controllers/CheckoutController` |
| 609 | `Services/OrderOperationsService` |
| 590 | `Services/Payments/StripeConnectService` |
| 557 | `Services/OrderModificationService` |
| 539 | `Http/Controllers/Api/HostEventsController` |
| 509 | `Http/Controllers/WorkerTerminalController` |

### 5. Oversized methods (top offenders; 41 methods are over 100 lines)
| Lines | Method |
| --- | --- |
| 443 | `HostDashboardController::index` |
| 432 | `OrderPlacementService::placeOrder` |
| 265 | `EventResource::toArray` |
| 260 | `EventWorkerService::admitLockedTicket` |
| 212 | `StoreEventRequest::rules` |
| 204 | `Checkout/OrderQuoteService::quote` |
| 201 | `AttendeeDashboardController::index` |
| 173 | `EventManagementService::createEvent` |
| 166 | `RefundRequestService::review` |
| 159 | `EventController::show` |
| 157 | `WorkerTerminalController::scanTicket` |
| 151 | `AccountSettingsController::updateHostSettings` |
| 143 | `AppServiceProvider::boot` |

**Remediation:**
- Move dashboard aggregation out of `HostDashboardController::index` and `AttendeeDashboardController::index` into dedicated query/service classes, e.g. `HostDashboardMetrics`, and let controllers only orchestrate.
- Split `placeOrder` into pipeline steps (validate cart → reserve inventory → price → persist → dispatch events).
- Break `EventController` into resource controllers: draft/autosave, publishing, tiers.

### 6. Inline validation (164 call sites)
The worst files are `PartnersStudioController` (10), `Api/OrderOperationsController` (9), `CheckoutController` (8), `Api/HostEventsController` (8), `HostEmergencyController` (6) and `AccountSettingsController` (6). Inline rule arrays are also duplicated between web and API paths: `EventController::autosave` and `Api/HostEventsController::eventIdentityRules`, for example, overlap `StoreEventRequest`.

**Remediation:** create FormRequests per action, starting with checkout, event authoring and order operations. Share rule sets through a single source, such as a rules class or a FormRequest method, rather than copying them.

### 7. Inline authorization (53 role checks, 98 `abort(403)`-style guards)
There are 14 policies and about 110 `authorize()`/`can()` calls, but controllers still do `hasRole(AccountType::EVENT_HOST)` checks by hand. The worst are `HostDashboardController` (15), `CheckoutController` (9), `TwoFactorController` (8), `Api/RewardsController` (7) and `Admin/UserManagementController` (7). The same "host or system admin" block is copied across `HostDashboardController` methods. 5 FormRequests return `true` from `authorize()`.

**Remediation:** move role gates to route middleware or Gates (`can:host-dashboard`) and object checks to policies. Have FormRequests delegate `authorize()` to policies.

### 8. Oversized Blade templates
| Lines | Template |
| --- | --- |
| 1206 | `events/partials/form.blade.php` |
| 1047 | `dashboards/worker-terminal.blade.php` |
| 1012 | `events/show.blade.php` |
| 874 | `events/index.blade.php` |
| 830 | `auth/login.blade.php` |
| 759 | `dashboards/host.blade.php` |
| 704 | `dashboards/attendee.blade.php` |
| 702 | `events/create-simple.blade.php` |
| 695 | `checkout/ticket.blade.php` |
| 644 | `auth/register.blade.php` |
| 584 | `dashboards/settings.blade.php` |

There are 320 `@php` blocks across the views, and 10 views run Eloquent queries directly (see #9).

**Remediation:** extract Blade components or partials per section, and move data preparation into view models or controllers. Interactive panels (the worker terminal, the event form wizard) are good candidates for Livewire, which stays within the Laravel-only requirement.

---

## P2: Performance (queries and N+1)

### 9. Queries inside views
- **`components/event-card.blade.php:33`** runs a `SavedEvent::…->exists()` query **per card** unless `:saved` is passed. Four call sites don't pass it, so each of their lists does one query per card: `dashboards/attendee.blade.php:229,296`, `events/show.blade.php:863` (related events) and `saved/index.blade.php:31`.
- `emergency/_banner.blade.php:11` runs one `EventEmergencyAck` query per announcement inside a loop.
- `components/management-sidebar.blade.php:46–55` runs about 4 queries on every management page render.
- `events/show.blade.php:47,810` query `HostPaymentPolicy` and `SavedEvent` from the view.

### 10. Unbounded loads
`HostDashboardController::index` loads **all** events, orders, cash payments and worker assignments for the organizer(s) with `->get()`, then aggregates them in PHP loops. For a system admin (`$organizerIds === null`) that is the whole platform. Replace this with SQL aggregates (`selectRaw` sums and counts grouped by event), date windows and pagination.

### 11. No lazy-loading guard
Nothing calls `Model::preventLazyLoading()` or `Model::shouldBeStrict()`, so N+1 problems go unnoticed. Turn it on outside production (`Model::shouldBeStrict(! app()->isProduction())`), run the suite, and fix what it reports.

Also: `rewardCampaigns()` calls `campaignsForHost($user)` twice.

---

## P3: Quality, tests and tooling

### 12. Static analysis baseline
Larastan level 5 baselines 1,139 errors (887 entries). Most are undefined-property errors on `Model`, which `@property` docblocks or typed relations would fix. The hot spots are `EventResource` (72), `EventManagementService` (44), `OrderResource` (37) and `MenuItemResource` (33). Plan: add model docblocks → regenerate the baseline → raise to level 6 → then 8.

### 13. Strict typing
188 of 512 PHP files lack `declare(strict_types=1)`. Add it file by file, with tests, starting with Services and Http.

### 14. Test organisation
- 135 Feature test files in one flat folder; only `Compliance/` has a subfolder. Group them by domain (Checkout, Events, Host, Admin, Tenancy, Worker).
- `LegacyServiceChecksTest.php` is 2,909 lines. Split it by domain.
- Only 4 unit tests, although pricing, quoting and schedule services are pure logic that unit tests would cover well (`ChargeCalculator`, `MealPackage::price`, `EventSchedule::resolve`, `OrderQuoteService`).
- Tests run only on SQLite in memory. If production runs MySQL or Postgres, add a CI job against that engine, because JSON columns, locking (`admitLockedTicket`, `resolveAndReserveTicketTier`) and collation behave differently.
- There are no cross-tenant isolation tests per resource (see #1).

### 15. Dependencies
No advisories. Patch and minor updates are available for `aws/aws-sdk-php`, `league/flysystem-aws-s3-v3`, `laravel/tinker`, `laravel/pint`, `laravel/pail`, `laravel/boost` and `nunomaduro/collision`. Major versions are out for `phpunit/phpunit` 13 and `chillerlan/php-qrcode` 6. Hold the majors until the test suite is reorganised, and apply the patch updates (they need approval under project rules).

---

## Known defects found during the audit
1. The tenant middleware is unused, so `TenantScope` never filters and the `BelongsToTenant` auto-assignment never fires (#1).
2. `EnsureTenantAccess` exposes the user ID in 403 JSON (#2).
3. Per-card N+1 queries on the attendee dashboard, saved list and related events (#9).
4. The host dashboard does unbounded full-table loads for system admins (#10).
5. Fixed in the current uncommitted diff: wrong return types on `rewardCampaigns()` and `toggle()` (TypeError when returning JSON), and dead slug code in `autosave()`.

## Suggested order of work
1. Write cross-tenant regression tests, then fix tenancy enforcement (#1, #2).
2. Add PHPStan to CI (#3) and turn on `shouldBeStrict` locally (#11).
3. Fix the N+1 problems and unbounded loads (#9, #10).
4. Extract FormRequests and policies per controller as each one is touched (#6, #7).
5. Decompose the largest controllers, services and views (#4, #5, #8).
6. Shrink the baseline, add strict types and reorganise tests (#12–#14).
