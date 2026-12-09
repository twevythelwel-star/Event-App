# 0009: Static analysis only tightens

Status: Accepted (2026-12-08)

## Context

Larastan runs at level 5 in CI against `phpstan-baseline.neon`. The baseline records the errors that existed when it
was generated, and CI fails on any error it does not record. Regenerating the baseline records every current error,
including new ones, so a single command could hide a regression with nothing in review to show it.

The aim is level 10. Without a baseline, level 6 reports about 870 errors, level 8 about 1,800 and level 10 about
5,300. Most of the level 10 errors come from values typed `mixed` (request input, configuration, decoded JSON, array
cast columns). They are fixed by giving those values real types at the point they enter the application, not by
suppressing them.

## Decision

- `tests/Unit/StaticAnalysisBaselineTest` records a minimum level and a ceiling for the number of baseline entries.
  The test fails when the level drops below the minimum or the baseline grows past the ceiling.
- `phpstan.neon` has no `ignoreErrors`, and code carries no inline `@phpstan-ignore` comments. The baseline is the
  only record of known errors, and it only shrinks.
- A commit that fixes baseline entries lowers the ceiling to the new total. A commit that raises the level raises the
  minimum, and may raise the ceiling once to record the new level's existing errors. That commit says so in its
  message.
- Errors are fixed with precise types: generic relation and collection types, array shapes, `@property` docs for
  columns Larastan cannot see, and typed reads of input and configuration. `mixed` is not used to silence an error.

## Consequences

- Hiding a new error now means editing the test's ceiling, which shows up in review.
- Raising the level is a deliberate step taken together with its ceiling, rather than a side effect of regenerating
  the baseline.
