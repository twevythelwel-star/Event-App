# 0001: Request validation lives in FormRequests

Status: Accepted (2026-12-06)

## Context

Controllers validated input inline with `$request->validate()` or `Validator::make()`. At the start there were
165 such calls, many repeated between the web and API controllers (menu items, image placement and crop, order
operations). Repeated rules drift apart. Rules buried in controller bodies are also hard to review next to the
business checks around them.

## Decision

- Each validation that only checks input shape (types, lengths, enums, dates, files) moves to a FormRequest in
  `app/Http/Requests`. The controller then reads `$request->validated()`.
- Rules shared by a store/update pair are written once. The update request extends the store request and changes only
  the presence rule (for example, `presence()` returns `required` in `StoreHostMenuItemRequest` and `sometimes` in
  `UpdateHostMenuItemRequest`).
- Logic about validated values that belongs with the input goes on the request (for example,
  `EventImageUploadRequest::crop()` and `focalPoint()`).
- Checks that encode business rules stay in the controller or service. These include ownership, tenancy and whether
  an action is allowed, such as "only an administrator may feature an event". The same applies to rules built from
  loaded records, so they are not run twice.
- `authorize()` returns true. Authorization belongs to route middleware and policies (see 0002), not FormRequests.
- The migration happens in tranches, one controller at a time. Each tranche adds tests for the refused input.

## Consequences

- Failure responses do not change. A FormRequest throws the same `ValidationException` as `$request->validate()`.
  JSON clients get a 422 with `{message, errors}`, and pages are redirected back with errors.
- Order changes in one place. A FormRequest runs before the controller body, so a request that is both invalid and
  aimed at a record the caller does not own now gets 422 instead of 404. This affects
  `RewardsController::updateCampaign`. Route middleware (`tenant:record`, `tenant:order`) still runs first, so
  unknown or foreign IDs on those routes still get 404 before validation.
- Done so far: RewardsController (3 validations), Api\HostEventsController (6) and Api\OrderOperationsController (9).
  147 inline validations remain across 69 files. HostEventsController `store` and `update` stay inline on purpose,
  because their rules depend on the loaded event and on the `is_featured` business rule.
