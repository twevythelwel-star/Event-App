# EventBite — Operations Runbook

Incident recovery procedures for production. Deploy/rollback basics live in
`docs/deployment-guide.md`; this file is what to do *when something breaks*.

Golden rules first:

- **Never** run `migrate:fresh`, `db:wipe`, or `queue:flush` in production.
- **Never** change `APP_KEY` — ticket QR tokens, pass tokens, encrypted PII and
  session payloads are all keyed to it. Rotating it invalidates them.
- Payment-affecting actions are append-only (`orders`, `order_adjustments`,
  `cash_ledger`, `order_status_history`). Prefer recording a compensating entry
  over editing history.

## 1. Production configuration guard

The app **refuses to boot** in production unless `APP_ENV=production` and
`APP_DEBUG=false` (`AppServiceProvider`), and refuses without
`SESSION_SECURE_COOKIE=true`. If the site is down after a deploy, check `.env`
first — a guard exception in `storage/logs/laravel.log` names the missing key.

Minimum production `.env` (full list in `docs/deployment-guide.md` §3):

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://<domain>
SESSION_SECURE_COOKIE=true
SESSION_DRIVER=database
CACHE_STORE=database        # or redis when >1 replica
QUEUE_CONNECTION=database   # or redis
TRUSTED_PROXIES=<lb-ip-cidrs>  # NEVER '*' in production — see deployment guide
CSP_MODE=report             # move to 'enforce' after reviewing /csp-report logs
LOG_STACK=daily,slack
LOG_SLACK_WEBHOOK_URL=https://hooks.slack.com/…
```

HTTPS is terminated at the LB/proxy; `trustProxies` (all `X-Forwarded-*` headers)
plus `TRUSTED_PROXIES` makes Laravel see the real scheme, so secure cookies and
canonical/OG URLs are correct. HSTS and security headers come from
`SecurityHeaders` middleware + `public/.htaccess`.

## 2. Queue workers

Jobs: `SendNotificationJob` (tries=4, backoff 30s/2m/10m, idempotent sends),
`PushWalletPassUpdate` (tries=3). Queue driver: `database` (default) or Redis.

```bash
# Run (Supervisor unit per queue in production)
php artisan queue:work --queue=default,notifications --sleep=3 --tries=3 --max-time=3600

# Health checks
php artisan queue:failed            # failed_jobs table — alert if non-empty
php artisan queue:restart           # graceful reload after deploys
php artisan queue:prune-failed --hours=336   # scheduled daily 03:20
```

**Queue interruption recovery:** jobs are database-backed — a worker crash
mid-job leaves the job reserved until `retry_after` (90s) expires, then it is
released automatically. Notification sends carry deterministic idempotency keys,
so retries cannot double-send. If `failed_jobs` grows:

```bash
php artisan queue:failed            # inspect
php artisan queue:retry all         # after fixing the cause (e.g. mail provider)
php artisan queue:forget <id>       # only for genuinely undeliverable items
```

## 3. Scheduler

`php artisan schedule:run` must run every minute (cron or platform scheduler).
All jobs use `withoutOverlapping()->onOneServer()`.

| Job | Cadence | Purpose |
|---|---|---|
| `queue:prune-failed` | daily 03:20 | prune failed jobs >14d |
| `commerce:expire-reservations` | every minute | release expired ticket/food holds |
| `payments:reconcile-stripe` | every 5 min | catch missed/duplicated Stripe events |
| `settlements:process` | every 15 min | payouts |
| `tickets:offer-waitlist` | every 5 min | waitlist offers |
| `compliance:*` (3 jobs) | daily | ID-doc retention, review flags, expiry notices |
| `wallet:check` | weekly Mon 08:00 | Apple pass cert expiry warning |

Verify: `php artisan schedule:list`. If the scheduler stops, holds never expire
(overselling risk) and Stripe reconciliation stops — check first on any
inventory/payment anomaly.

## 4. Email delivery

`MAIL_MAILER` defaults to `log` (writes to laravel.log — fine for dev, useless
in prod). Production needs SMTP/API mailer credentials. Outbound mail is queued
via `SendNotificationJob`; a provider outage shows as growing `failed_jobs`,
not lost mail — retry after recovery.

## 5. Database & backups

- Driver: MySQL 8 in production (SQLite is dev/CI only).
- **Backups:** platform snapshots (Laravel Cloud: daily, configurable retention)
  or nightly `mysqldump` stored off-box. Back up `storage/app` (private media,
  QR vault) alongside the DB on local-disk deployments; on S3 enable bucket
  versioning.
- **Restore drill (quarterly):** restore DB+media to staging →
  `php artisan migrate:status` → scan a ticket QR (tokens are hashed — the
  restore must keep the same `APP_KEY`).

## 6. Payments incident playbook

- **Missed webhook:** `payments:reconcile-stripe` (every 5 min) re-reads Stripe
  state for stale orders; manual check: `php artisan payments:reconcile-stripe
  --limit=500`.
- **Duplicate callback:** webhook events are idempotency-keyed; replays are
  no-ops (verified by `test_webhook_event_is_idempotent`).
- **Refund stuck:** refunds are append-only ledger entries; check
  `order_adjustments` + `refund_provider_orphaned` audit entries before retrying
  a Stripe refund (it is safe to retry — deterministic idempotency key).
- **Customer claims paid, order not:** customer-submitted references never mark
  orders paid — host confirmation is authoritative by design.

## 7. Ticket scanning / admission

Admission is atomic (`lockForUpdate` + unique constraints). Duplicate scans are
rejected, not silently ignored; offline scans are provisional and reconcile on
sync. If scanners report "duplicate" for a valid ticket, check
`offline_scan_attempts`/audit logs before re-issuing — the ticket may already be
admitted on another device.

## 8. Logging, monitoring, error reporting

- `LOG_STACK=daily,slack`: 14-day daily logs + Slack alerts on `error`+.
  Exceptions also push a best-effort Slack notice from the exception handler.
- `SLOW_REQUEST_THRESHOLD_MS` (default 2000) / `SLOW_QUERY_THRESHOLD_MS` (250)
  log slow paths via `LogSlowRequests` — alert on spikes.
- Real-user vitals beacon at `/performance/vitals` (sampled).
- No Sentry/external APM — Slack webhook + daily logs are the alerting path.
  Add one if budget allows.

## 9. Deployment rollback

Releases live in `/var/www/eventbite-releases/<version>` with `current` symlink.

```bash
ln -sfn /var/www/eventbite-releases/<previous> /var/www/eventbite/current
# then reload PHP-FPM; run php artisan queue:restart
```

Code rollback is safe because migrations are additive — **do not** roll back
code across a destructive migration without a DB restore plan. Take a DB
snapshot before every deploy that includes migrations.

## 10. Rate limiting & abuse

- Login/register/checkout throttles via `throttle:` middleware; CSP reports at
  `POST /csp-report` throttled.
- `TRUSTED_PROXIES` must list real proxy IPs — `*` lets clients spoof
  `X-Forwarded-For` and bypass IP-based rate limits.
- Admin actions are permission-gated (`AdminAuthorization`) and audit-logged.

## 11. What was verified by test (not just config)

| Scenario | Evidence |
|---|---|
| Concurrent purchases can't oversell | `CheckoutCorrectnessTest::test_two_checkouts_holding_the_same_event_cannot_oversell` |
| Duplicate order submission | `test_the_same_submission_creates_one_order` |
| Two scanners, same ticket | `ScannerSecurityTest::test_two_scanners_cannot_both_admit_the_same_ticket` |
| Duplicate admission rejected | `test_duplicate_admission_attempt_is_rejected_not_silently_ignored` |
| Concurrent food handover | `test_concurrent_food_handover_cannot_over_collect` |
| Stripe webhook bad signature / replay | `CompetitiveFeaturesTest` webhook tests |
| Failed-job retry/idempotent mail | `SendNotificationJob` tries=4 + deterministic keys |
| Load: 20 concurrent `/events` | all 200; p50 ≈3.1s on single-process `artisan serve` (PHP-FPM in prod handles real concurrency) |
