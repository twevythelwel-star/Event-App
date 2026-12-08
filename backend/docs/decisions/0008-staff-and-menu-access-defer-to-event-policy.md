# 0008: Staff and menu access for non-members defer to EventPolicy

Status: Accepted (2026-12-08)

## Context

Static analysis found three authorization checks that read user columns that do not exist (`users.role`,
`users.organizer_id`). Every such read was null:

- `StoreMenuItemRequest::canManageMenu` let a user who is not a member of the event's organizer through only when
  `$user->role` was `platform_admin`. That was never true, so no administrator could edit the menu of an organizer
  they did not belong to. This differed from the event itself, which `EventPolicy::update` lets them manage.
- `EventWorkerAssignmentPolicy` compared `$assignment->organizer_id` with `$user->organizer_id`. Hosts were always
  refused, and every delegated administrator was allowed with no check of scope or permissions. Nothing calls this
  policy today, but it is registered, so the first caller would have opened an unscoped hole.
- `HomeController` chose a dashboard from `current_context_role ?? $user->role`. The column cannot be null, so the
  fallback was unreachable. The redirect also trusted the stored role without checking it was still held.

`PaymentPolicy`, `TicketPolicy`, `StaffPolicy` and `ReportPolicy` gated on a nonexistent `is_platform_admin`
attribute, and none of their abilities was ever checked. The tenancy architecture document nevertheless listed them
as an enforcement layer.

## Decision

- A user who is not a member of the event's organizer may manage its menu exactly when `EventPolicy::update`
  allows them. That covers system administrators, and delegated administrators who have `can_manage_events` and the
  organizer in scope. Members keep the `TenantRole::canManageEventConfiguration()` check.
- `EventWorkerAssignmentPolicy` decides every host and administrator ability (`view`, `create`, `update`, `revoke`,
  `manageForEvent`) with `EventPolicy::manageStaff` on the assignment's event. The worker named on an assignment may
  view it, and may update it while it is `pending_acceptance` or `pending_invite`. An assignment with no event is
  refused. `delete` stays with system administrators only. `create` now takes the event:
  `can('create', [EventWorkerAssignment::class, $event])`.
- The homepage redirect uses `User::getActiveRole()`, so a context role the user no longer holds falls back to the
  attendee dashboard.
- The four unused policies are deleted, and the architecture document is corrected.

## Consequences

- Administrators gain menu access on the same terms as event access. Out-of-scope administrators are still stopped
  first by the `tenant` middleware (404), and an in-scope administrator without `can_manage_events` gets 403.
- Rules for who manages an event's staff or menu live in one place, `EventPolicy`. A change there carries through.
- `EventWorkerAssignmentPolicy` is still not called by any action. `EventWorkerService` enforces staff management
  itself. Routing those actions through the policy is separate work.
- Covered by `tests/Authorization/MenuManagementAuthorizationTest`, `tests/Authorization/EventWorkerAssignmentPolicyTest`
  and `tests/Feature/SignedInHomeRedirectTest`. Each fails against the previous code.
