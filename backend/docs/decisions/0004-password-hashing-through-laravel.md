# 0004: Passwords are hashed through Laravel's hasher

Status: Accepted (2026-12-06)

## Context

Registration, password reset, password change, admin provisioning and the demo seeders called PHP's
`password_hash(..., PASSWORD_DEFAULT)` and `password_verify()` directly. That bypassed `config/hashing.php`, so
`BCRYPT_ROUNDS` had no effect. Every hash cost bcrypt's default of 12 rounds, about 350 ms, including in tests.
Seeding the demo accounts alone took about 1.5 s per test.

## Decision

- All password hashing and checking goes through `Illuminate\Support\Facades\Hash` (`Hash::make`, `Hash::check`).
- The algorithm stays bcrypt. Production keeps 12 rounds (the default in `config/hashing.php`). `phpunit.xml` sets
  `BCRYPT_ROUNDS=4` for tests only.

## Consequences

- Existing stored hashes stay valid. They are standard `$2y$` bcrypt, which `Hash::check` verifies at any cost.
  `tests/Regression/LegacyServiceChecksTest` still checks new hashes with `password_verify` to prove it.
- The cost can be raised later with `BCRYPT_ROUNDS` alone. Laravel's rehash-on-login can then upgrade old hashes.
- `tests/Feature/PasswordHashingTest` proves seeded and changed passwords follow the configured cost.
- Per-test seeding time fell by about 1 s (demo accounts: 1,477 ms to 431 ms).
