# 0015: Mandatory admin two-factor can be switched off by a named setting for local demo sign-in

Status: Accepted (2026-12-13)

## Context

`DemoAccountsSeeder` creates one sign-in per account type, all with `DemoAccountsSeeder::DEMO_PASSWORD`, and the login
page offers them as presets on a local machine. The attendee and host presets signed in, but the Administrator and
System Admin presets did not reach their console. `mandatory_2fa_for_admins` defaults to on (its migration and
`SystemAdminSeeder`), so `EnsureTwoFactorEnrolled` sent both demo administrators to authenticator-app enrollment.

## Decision

- Following decision 0005, the difference is a named setting: `security.enforce_admin_two_factor`
  (`SECURITY_ENFORCE_ADMIN_TWO_FACTOR`, default `true`). `EnsureTwoFactorEnrolled` enforces the platform setting only
  while this is on.
- Only a local `.env` sets it to `false`. `phpunit.xml` forces it to `true`, so the gate tests do not depend on a
  developer's `.env`.
- Demo administrators are not enrolled in two-factor by the seeder: nobody would hold their authenticator secret.

## Consequences

- Production behaviour does not change: with the variable unset, the admin console setting decides as before.
  `TwoFactorAuthenticationTest` proves the default is on and that switching it off lets unenrolled administrators
  through.
- On a machine with the setting off, the admin console's "mandatory two-factor" checkbox has no effect. To try the
  enrollment gate locally, set `SECURITY_ENFORCE_ADMIN_TWO_FACTOR=true`.
