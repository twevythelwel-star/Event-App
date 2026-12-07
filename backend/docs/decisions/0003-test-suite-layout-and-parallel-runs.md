# 0003: Tests are grouped by concern and run in parallel

Status: Accepted (2026-12-06)

## Context

About 1,100 tests sat almost entirely in `tests/Feature`, and a serial run took roughly 27 minutes (1,609 s on the
baseline run). A reviewer could not run, for example, only the payment or tenant-isolation tests.

## Decision

- `phpunit.xml` declares eight suites, one directory and namespace each:

  | Suite | Directory | Holds |
  | --- | --- | --- |
  | Unit | `tests/Unit` | Isolated classes, with no framework boot |
  | Feature | `tests/Feature` | HTTP and Livewire behaviour of one feature |
  | Integration | `tests/Integration` | Several parts together: seeders, schema, webhooks, calendars, infrastructure |
  | Authorization | `tests/Authorization` | Roles, two-factor sign-in, magic links, route access |
  | TenantIsolation | `tests/TenantIsolation` | One organizer can never read or change another's data |
  | Payment | `tests/Payment` | Checkout, totals, cash ledger, refunds, settlement, tax |
  | Tickets | `tests/Tickets` | Tickets, QR codes, wallets, scanning and check-in |
  | Regression | `tests/Regression` | Guards for defects found in earlier audits |

- Moving a test changes only its namespace. No test was deleted or weakened.
- `brianium/paratest` (dev only, approved) runs test classes across all cores: `composer test:parallel`, or
  `php artisan test --parallel`. A single suite runs with `php artisan test --testsuite=Payment`.
- Laravel's parallel testing gives each process its own in-memory database and its own `Storage::fake` paths, so
  classes do not share state.

## Consequences

- A test class must not depend on another class having run first. Parallel runs would expose that, which is wanted.
- New tests go in the directory for their concern. A test that fits several goes where its failure would be read
  first (a tenant leak through a payment endpoint belongs in TenantIsolation).
- The largest remaining fixed cost per test is `ComplianceDatabaseSeeder`, about 950 ms, used by 9 classes.
