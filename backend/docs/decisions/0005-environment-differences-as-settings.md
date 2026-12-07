# 0005: Behaviour that differs by environment is a named setting

Status: Accepted (2026-12-06)

## Context

`RegisterRequest` chose its email rule with `app()->environment('testing')`. Tests skipped the DNS lookup on the
email's domain, and every other environment ran it. A branch keyed on the environment name hides what is actually
different. It cannot be turned on for a test that wants it, and it cannot be turned off for an offline staging box
without pretending to be "testing".

## Decision

- Behaviour that must differ between environments is a named setting in `config/*.php`, read from an environment
  variable whose default is the production behaviour.
- In this case the setting is `security.verify_registration_email_domain` (`SECURITY_VERIFY_REGISTRATION_EMAIL_DOMAIN`,
  default `true`). Only `phpunit.xml` sets it to `false`, because tests have no network.

## Consequences

- Production behaviour does not change: the domain is still checked.
- `tests/Feature/RegistrationEmailRuleTest` proves the default is on when the variable is unset, and that turning it
  off drops only the DNS part of the rule.
- Branches that remain and were reviewed on purpose:
  - `SecurityHeaders` skips HSTS on local and testing, where there is no HTTPS. This is covered by
    `ProductionInfrastructureTest`.
  - `DemoAccountsSeeder` varies the demo ticket tiers under testing. It touches demo data only.
  
  Either can move to a setting when it is next changed.
