# EventBite — Troubleshooting Guide

Symptom → likely cause → fix. Logs: `storage/logs/laravel-*.log` (daily channel in production).

## Application won't boot / 500 on every page

- `php artisan about` — look for the real exception.
- **Production guard tripped:** `APP_ENV=production` refuses unsafe config — check
  `APP_DEBUG=false`, `APP_KEY` set, `SESSION_SECURE_COOKIE=true`, HTTPS `APP_URL`.
- **Missing `.env`:** copy `.env.example`, `php artisan key:generate`.
- **Stale caches after deploy:** `php artisan config:clear route:clear view:clear` then re-cache.

## Database errors

- `SQLSTATE ... no such table` → migrations not run: `php artisan migrate --force`.
- `SQLSTATE[HY000] ... index ... after drop column` → a rollback hit a migration that forgot to
  drop an index first (fixed for `event_series_id`; if it recurs on another column, add
  `dropIndex` before `dropConstrainedForeignId`/`dropColumn` in that migration's `down()`).
- `Lock wait timeout` / deadlocks on checkout → expected under `lockForUpdate` stock reservation;
  keep transactions short and scale the queue, not the web tier.
- SQLite `:memory:` is for tests only — never set `DB_DATABASE=:memory:` in production.

## Payments

- **Card checkout missing:** requires all three `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY`,
  `STRIPE_WEBHOOK_SECRET`. Webhook endpoint must be registered in Stripe and reachable publicly.
- **Webhook 403:** signature verification failed — wrong `STRIPE_WEBHOOK_SECRET` or a proxy
  stripping the raw body. Check `TrustProxies`.
- **Order stuck "submitted":** `php artisan` reconciliation (`STRIPE_RECONCILIATION_ENABLED`) runs
  on the scheduler; verify `schedule:run` cron and queue worker are alive.
- **Payouts not arriving:** `STRIPE_AUTO_PAYOUTS` off by default; organizer Connect onboarding
  must be complete (`stripe_connect_status`).

## Tickets & QR

- **Ticket QR won't scan:** token rotates on reissue/revoke — the guest must use the newest
  ticket page (`/tickets`). Old printed QRs die on purpose.
- **Scan says "not for this event":** demo/UUID binding — the worker terminal must be opened for
  the event that issued the ticket (`HostTerminalAccessTest` covers the rules).
- **Guest says ticket vanished after refund:** refunded orders hide the QR by design.

## Email / SMS

- **No mail:** `MAIL_MAILER=log` in dev writes to the log; in production use SMTP/API mailer and
  verify `MAIL_FROM_ADDRESS` domain auth (SPF/DKIM).
- **No SMS:** `TWILIO_*` all empty → messages logged as not sent (feature-disabled by design).
  Delivery callbacks need `TWILIO_STATUS_CALLBACK_BASE` reachable from Twilio.

## Uploads & media

- **Flyer upload fails:** must be a real image ≤ limits; non-images are rejected without losing
  the rest of the event form. Check `MEDIA_DISK` — `local` needs writable `PRIVATE_MEDIA_ROOT`.
- **Images 404 after deploy on Cloud/containers:** ephemeral disk — set `MEDIA_DISK=s3` + `AWS_*`.
- **Host ID uploads fail:** private disk + malware scan gate (`HOST_ID_MALWARE_SCAN`); check
  `HOST_ID_MAX_BYTES` (default 5 MB).

## Performance

- **Slow pages:** check `SLOW_REQUEST_THRESHOLD_MS`/`SLOW_QUERY_THRESHOLD_MS` log lines; homepage
  sections are cached — flush happens automatically on event writes; manual `php artisan cache:clear`
  if stale content persists.
- **Lighthouse failing:** run `bash scripts/lighthouse-audit.sh`; budgets live in `lighthouserc.json`.
- **CWV beacon errors:** `/performance/vitals` validates payloads — 422s mean the client beacon
  is sending malformed data (check `public/js/performance-monitor.js` version vs. route).

## Auth & roles

- **Locked out of admin:** only `SYSTEM_ADMIN_*` bootstrap or an existing system admin can grant
  roles; delegated admins start with zero permissions by design.
- **Host can't publish:** publication gates — verified host identity, policy acknowledgements,
  required permits (food/alcohol), complete event details. See the host compliance dashboard.
- **Staff can't scan:** assignment must be current and event-scoped; expired supervisor rights
  are refused (`ProfileAccessAuditTest`).

## SEO / crawling

- `/robots.txt` and `/sitemap*.xml` return 200 via routes; if a CDN caches an old robots.txt,
purge it. Sitemap URLs use `APP_URL` — wrong `APP_URL` = wrong canonical URLs everywhere.
- Legal pages show "draft wording" until `LEGAL_COUNSEL_REVIEWED*` is set — intentional.

## Tests failing locally

- PHP not on PATH (Windows/Herd): `scripts/test-all.sh` auto-detects `~/.config/herd/bin/php.bat`.
- `artisan test` needs `ext-sqlite3`, `gd`, `intl` — same list as CI (`shivammathur/setup-php`).
- Memory: QR decode crawls need `memory_limit=512M` (already set in `phpunit.xml`).
- One known historical flake class — wall-clock-dependent windows — was fixed; if a new time-based
  test fails only near midnight, check it spans multiple event days like
  `FoodMenuAndScheduleTest` now does.
