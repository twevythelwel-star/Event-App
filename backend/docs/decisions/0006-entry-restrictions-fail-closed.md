# 0006: Entry restrictions fail closed

Status: Accepted (2026-12-06)

## Context

Tickets and orders can carry entry restrictions (`tickets.restrictions`, `orders.ticket_restrictions`). Only
`time_window` was ever evaluated. `max_uses` and `age_restriction` were placeholders that passed, and any unknown
type also passed. So did an entry stored without a `value`, because each of the five call sites skipped it. A
restriction someone added would therefore be ignored at the gate, and the guest admitted. Nothing writes those types
today, so no real ticket was affected.

## Decision

- A restriction the gate cannot evaluate refuses admission. `TicketRestrictionEvaluator::failureReason()` returns
  `UNSUPPORTED_REASON` for every type except `time_window`, whether or not a value is stored.
- `TicketRestrictionEvaluator::firstFailure()` is the only way to check a stored list. It is used by the worker
  terminal (`EventWorkerService`), group admission (`TicketIssuanceService`) and ticket verification, online and by
  hash (`TicketVerificationService`). It ignores entries that are not arrays or have no `type`, because those are
  not restrictions.
- The worker terminal keeps the reason code `entry_window` for every restriction failure. The rejection message
  says which kind of failure it was.

## Consequences

- To support a new restriction type, add a `match` arm in the evaluator with tests. Until then, any ticket carrying
  that type is refused at the door, which is safer than admitting it unchecked.
- A `time_window` whose bounds cannot be parsed still admits. That is a separate choice, because those windows come
  from the event's own ticket tiers at issuance. A refusal there would turn away real attendees over a data error.
- Covered by `tests/Tickets/TicketRestrictionEvaluatorTest` and
  `IndividualTicketCheckInTest::test_an_entry_condition_the_gate_cannot_check_refuses_entry_on_every_scan_path`.
