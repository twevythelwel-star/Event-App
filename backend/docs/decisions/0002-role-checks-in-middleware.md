# 0002: Role checks live in route middleware with one refusal rule

Status: Accepted (2026-12-06)

## Context

Controllers repeated their own role checks (for example `guardHostAccess`, and checks in the admin dashboards and
the rewards API). Each answered a refusal differently: some with a JSON 403 carrying `required_roles` and
`active_role`, some with an HTML 403, and some with a redirect. After sign-in, a user could also be sent to an
"intended" URL in an area their roles do not open.

## Decision

- Role checks belong on routes, through the `account.type` middleware (`App\Http\Middleware\EnsureAccountType`).
  Controllers keep only record-level checks: ownership and tenancy.
- Every refusal follows one rule:
  - An API or JSON request (`api/*` or `expectsJson()`) gets a 403 with `{error, message}`. This matches the choice
    the exception handler makes in `bootstrap/app.php`.
  - A page request to an area that only needs the Event Host role is redirected to `host.apply`, with the flash
    "You must apply and be approved as an Event Host to use this." For a non-host, applying is the only way in.
  - Any other page request gets the 403 error page.
  - A suspended account is always refused, and a system administrator always passes.
- After sign-in (password or two-factor), `App\Support\IntendedDestination` drops an intended URL that lies under
  `/system-admin/`, `/admin/` or `/host/` unless the user holds that area's role. The user goes to their own
  dashboard instead.

## Consequences

- The JSON 403 body no longer includes `required_roles` or `active_role`. No first-party client read them, and
  leaving them out stops the response from revealing which roles open an area.
- An attendee who opens a host page is guided to the host application instead of seeing a dead end.
- Tests that expected a 403 on host pages now expect the redirect, plus a JSON 403 for the same URL requested as
  JSON (for example `tests/Payment/HostTaxSummaryTest.php`).
