# EventBite — Deployment Guide

Audience: whoever ships EventBite to production. Two supported targets:

1. **Laravel Cloud** (managed; recommended — ephemeral filesystem requires object storage for media).
2. **Self-managed VPS / PaaS** (NGINX + PHP-FPM + MySQL 8 + Supervisor + cron).

Detailed platform notes already exist in the repository-level docs:
`docs/laravel_cloud_deployment.md` and `docs/production_deployment_and_operations.md`
(read those first — this page is the checklist that ties them together).

---

## 1. Pre-flight checklist

- [ ] `composer install --no-dev --optimize-autoloader` succeeds.
- [ ] `npm ci && npm run build` produces `public/build` assets.
- [ ] `.env` copied from `.env.example`; **every** required key set (see §3).
- [ ] `php artisan key:generate` run once; `APP_KEY` never committed.
- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`.
- [ ] `SESSION_SECURE_COOKIE=true` — the app **refuses to boot** in production without it.
- [ ] Database migrated: `php artisan migrate --force` (MySQL 8 in production; the CI
      `backend-mysql` job proves the full suite passes on MySQL 8).
- [ ] Seed reference data: `php artisan db:seed` (catalogs, policies, demo accounts only if wanted).
- [ ] First system administrator created via `SYSTEM_ADMIN_EMAIL` / `SYSTEM_ADMIN_PASSWORD`
      **before** seeding in production.
- [ ] Media disk decided: `MEDIA_DISK=local` only on persistent filesystems; on Laravel Cloud or
      containers set `MEDIA_DISK=s3` with the `AWS_*` bucket credentials.
- [ ] Queue worker running (`QUEUE_CONNECTION=database` or Redis) for `notifications` queue.
- [ ] Scheduler enabled: `php artisan schedule:run` every minute (cron or Cloud scheduler toggle).
- [ ] Legal pages: set `LEGAL_COUNSEL_REVIEWED=true` + `LEGAL_COUNSEL_REVIEWED_ON=YYYY-MM-DD`
      only after counsel signs off — they render a "draft wording" banner until then.

## 2. Deploy steps (self-managed)

```bash
cd /var/www/eventbite
git pull --ff-only                      # or rsync the release
git submodule update --init --recursive 2>/dev/null || true
composer install --no-dev --optimize-autoloader --no-interaction
npm ci && npm run build
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart                # pick up new code in workers
```

Then reload PHP-FPM/NGINX. Keep the previous release directory for instant rollback
(`ln -sfn /var/www/eventbite-releases/<prev> /var/www/eventbite/current`).

**Never** run `migrate:fresh` or `db:wipe` outside local/CI.

## 3. Required environment variables

Minimum viable production `.env` (everything else has sane defaults in `.env.example`):

```dotenv
APP_NAME="EventBite"
APP_ENV=production
APP_KEY=base64:…                # php artisan key:generate
APP_DEBUG=false
APP_URL=https://tickets.example.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=eventbite
DB_USERNAME=eventbite
DB_PASSWORD=…

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax

CACHE_STORE=database             # or redis
QUEUE_CONNECTION=database        # or redis

MEDIA_DISK=s3                    # Laravel Cloud / ephemeral hosts
AWS_ACCESS_KEY_ID=…
AWS_SECRET_ACCESS_KEY=…
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=eventbite-media

LOG_CHANNEL=stack
LOG_STACK=daily,slack            # optional alerting
LOG_SLACK_WEBHOOK_URL=https://hooks.slack.com/…
LOG_SLACK_LEVEL=error

# Payments — leave commented until the Stripe account is live
STRIPE_SECRET_KEY=sk_live_…
STRIPE_PUBLISHABLE_KEY=pk_live_…
STRIPE_WEBHOOK_SECRET=whsec_…
STRIPE_AUTO_PAYOUTS=false        # enable only after Connect onboarding is verified

# SMS (optional — leave empty to log-and-skip)
# TWILIO_ACCOUNT_SID=…
# TWILIO_AUTH_TOKEN=…
# TWILIO_FROM=…

# Wallets (optional)
# GOOGLE_WALLET_ISSUER_ID=…
# GOOGLE_WALLET_SERVICE_ACCOUNT_B64=…
# APPLE_WALLET_* (see config/wallet.php)

SYSTEM_ADMIN_EMAIL=admin@example.com
SYSTEM_ADMIN_PASSWORD=…          # rotate after first login
```

Payment/webhook credentials **must** come from the platform secret store — never commit them.

## 4. Web server notes

- Document root: `public/`. `public/.htaccess` already carries cache, compression and security
  headers; the app also sets `SecurityHeaders` middleware itself.
- `robots.txt` and all `sitemap-*.xml` routes work through the app, but static `robots.txt`
  in `public/` is served directly by NGINX/Apache — keep both in sync (they are the same file).
- Trust the proxy: set `TrustProxies` correctly so `X-Forwarded-Proto` yields HTTPS URLs and
  secure cookies.

## 5. Post-deploy verification

```bash
php artisan about                          # env, drivers, failed jobs
php artisan schedule:list                   # scheduler wired
php artisan queue:work --once --queue=notifications
curl -sI https://<host>/ | grep -iE 'strict-transport|x-frame|content-security'
curl -s https://<host>/robots.txt | head -5
curl -s https://<host>/sitemap.xml | head -5
```

Then smoke-test: register → publish a draft event → guest checkout (test card) → scan the QR
at the worker terminal → refund one ticket. See `docs/user-guide.md` for the click-path.

## 6. Backups & recovery

- **MySQL:** Laravel Cloud provides automated daily backups (1–30 day retention); on
  self-managed hosts run `mysqldump` nightly and store off-box. Test a restore quarterly.
- **Media:** object storage is the source of truth on Cloud; enable bucket versioning.
  On local-disk deployments, back up `PRIVATE_MEDIA_ROOT`/`storage/app` with the DB.
- **Recovery drill:** restore DB + media into staging, run `php artisan migrate:status`,
  verify a ticket QR still scans (tokens are hashed — restores must keep `APP_KEY`).

## 7. Monitoring & alerting

- `LOG_STACK=daily,slack` ships errors to Slack (`LOG_SLACK_LEVEL=error`).
- `SLOW_REQUEST_THRESHOLD_MS` / `SLOW_QUERY_THRESHOLD_MS` log slow paths — alert on spikes.
- Payment reconciliation runs on the scheduler (`STRIPE_RECONCILIATION_ENABLED=true`,
  `PAYMENT_RECONCILIATION_STALE_MINUTES=5`) — investigate any `payment_reconciliation` log lines.
- Queue failures land in `failed_jobs`; alert on non-zero depth.
- Core Web Vitals beacon (`/performance/vitals`) stores real-user metrics for trending.

## 8. Scaling

- Stateless app tier: scale replicas freely; sessions/cache/queue on shared drivers
  (database or Redis). Avoid `CACHE_STORE=file`/`SESSION_DRIVER=file` when >1 replica.
- Media on S3 so any replica serves uploads.
- Queue workers scale horizontally per queue name.
