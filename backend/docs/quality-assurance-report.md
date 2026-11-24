# EventBite — Quality Assurance Report

**Scope:** premium transformation release candidate — backend (Laravel 13 / PHP 8.4) plus the Blade
frontend it serves. **Date:** 2026-11-15. **Environment:** Windows dev machine, PHP 8.4.25 (Herd),
SQLite `:memory:` for the test suite (CI also runs the suite on MySQL 8 — see `.github/workflows/ci.yml`).

---

## 1. Test suite results

| Run | Passed | Failed | Skipped | Assertions | Duration |
| --- | --- | --- | --- | --- | --- |
| Baseline (pre-fix) | 750 | **43** | 1 | 9 409 | ~25.6 min |
| **Final full re-run (post-fix)** | **815** | **0** | 1 | 9 557 | ~28.4 min |

**Result: 100 % pass rate** (the single skip is a conditional `markTestSkipped` for a seeder
precondition, not a failure).

The suite covers ~100 Feature test classes and Unit tests for compliance rules, log redaction,
money math, QR security, offline scanning, wallets (Apple/Google), admin console security,
publication gates, checkout correctness, accessibility, responsive design and performance wiring.

### 1.1 Failures found and fixed

| # | Test(s) | Root cause | Fix |
| --- | --- | --- | --- |
| 1 | `LegacyServiceChecksTest` — **22 failures** | Migration `2026_11_18_000079_create_event_series_tables.php` `down()` dropped the `event_series_id` foreign key but left the standalone `events_event_series_id_index` behind; SQLite refuses `DROP COLUMN` while an index references it. `DatabaseMigrations` rolls back after every test, so every test in the class failed in teardown. | `down()` now calls `dropIndex(['event_series_id'])` before `dropConstrainedForeignId()`. |
| 2 | `SitemapTest` — 8 failures | (a) `assertSee('<urlset')` etc. escape the needle by default (`<` → `&lt;`), so raw-XML assertions could never match; (b) the class imported `RefreshDatabase` but never used it, so `/sitemap-events.xml` and `/sitemap-locations.xml` 500'd on missing `events`/`target_markets` tables; (c) `Event::factory()` had no factory. | Added `use RefreshDatabase`, `assertSee(..., false)` for XML needles, created `EventFactory`/`OrganizerFactory`. |
| 3 | `SchemaOrgTest` — 5 failures | Same missing `RefreshDatabase`/`EventFactory`; plus `SchemaService` read attributes that do not exist on `Event` (`state`, `venue_zip`, `ends_at_iso`, `sellableTiers`), emitting `"addressRegion": null`, no `endDate`, and never any `offers`. | `SchemaService::event()` now uses `ends_at`, `state_code`, `zip_code` and `TicketTierCatalog::sellable()`; test uses `state_code` and unescaped JSON assertions. |
| 4 | `RobotsTxtTest` — 7 failures | `/robots.txt` existed in `public/` but no route served it, so framework-level requests 404'd (production web servers serve the file directly; `artisan serve`/containers do not). | Added a `GET /robots.txt` route in `routes/web.php` returning the file as `text/plain; charset=UTF-8`. |
| 5 | `SavedEventsTest` — 1 failure | The customer bottom nav (`components/customer-bottom-nav`) had Home / Explore / My Tickets / Profile — no Saved entry, so attendees could not reach `/saved` from mobile nav. | Added an authenticated-only **Saved** item (heart icon) between Explore and My Tickets. |
| 6 | `FoodMenuAndScheduleTest` — 1 failure | Time-of-day flake: the test set a same-day food-service window of "now ± 1 h". Run shortly after midnight in the event timezone the window wraps past midnight and `isDuringFoodService()` correctly reports closed. | Test now spans `event_date_iso` = yesterday → `end_date_iso` = tomorrow so the ±1 h window always contains "now"; the closed-window assertion is unchanged and still verifies rejection. |
| 7 | `BrandIdentityTest` — 1 failure | Layouts used `<meta name="theme-color" content="var(--color-background)">`; `theme-color` is a UA hint outside the CSS cascade so `var()` does not resolve, and the brand spec pins `#07111F`. | Both layouts now emit media-qualified theme colours: `#07111F` (dark) / `#F4F6FA` (light). |

### 1.2 New coverage added

- `database/factories/EventFactory.php` + `OrganizerFactory.php` — reusable factories; `EventFactory::published()` state included. Any future test can now do `Event::factory()->published()->create()`.
- `SchemaOrgTest::test_schema_includes_offer_if_tiers_exist` now actually creates a priced tier and asserts an `Offer` node — previously a smoke test that could not fail.

## 2. Accessibility audit (WCAG 2.1 AA)

Automated coverage already in the suite: `AccessibilityTest`, `ResponsiveDesignTest`,
`MobileExperienceAndPerformanceTest`, `ThemeSupportTest`, `BladeComponentsTest`,
`ProfileNavigationCrawlTest` (crawls every profile's links), `LegalPagesTest`.

Verified in code:

- Skip link, landmark roles, `aria-label`/`aria-current` on the bottom nav, focus-visible styles
  and theme bootstrap before first paint (`layouts/app.blade.php`, `admin.blade.php`).
- `prefers-color-scheme` + manual light/dark/system theme with `data-theme` on `<html>`;
  `color-scheme` set to match (prevents wrong-form-control flash).
- `theme-color` now uses real colours per scheme (see fix #7) — improves mobile chrome contrast.
- Sample/stock imagery is always labelled illustrative; dietary tags carry icons
  (`GuestVisualsTest`, `ImageAccuracyTest`).

**Recommendation (manual pass still required):** run axe DevTools / NVDA / VoiceOver against
`/`, `/events`, `/explore`, `/food-experience`, checkout and the host dashboard on a staging
deploy; automated checks cannot fully verify screen-reader flow or focus trapping in modals.

## 3. Performance audit

- `lighthouserc.json` enforces: performance ≥ 0.9, FCP ≤ 1.5 s, LCP ≤ 2.5 s, CLS ≤ 0.1,
  TBT ≤ 200 ms, TTI ≤ 3.5 s — run `scripts/lighthouse-audit.sh` against a running server.
- Verified by tests: critical CSS inlined + bundle deferred, homepage sections cached and
  flushed on event writes, responsive image variants, cache headers for public assets,
  `public_listing` index migration, Core Web Vitals beacon (`/performance/vitals`) with
  payload validation, slow-request/slow-query logging thresholds (`.env.example`).
- `public/.htaccess` carries caching, compression and security headers (asserted by
  `PerformanceOptimizationsTest`).

**Recommendation:** execute `bash scripts/lighthouse-audit.sh` on staging over simulated
slow-3G and fast-4G and archive the HTML reports under `storage/app/lighthouse/`.

## 4. Security audit

Covered by dedicated suites (all green): `AdminConsoleSecurityTest` (delegated admin scoping,
audit immutability, masked PII, no credential rendering), `ScannerSecurityTest`,
`OfflineScanningTest`, `TicketTokenLifecycleTest` (hashed rotating tokens),
`EventQrCodeTest`, `EventPromotionalQrTest`, `NotificationWebhookSignatureTest`,
`PaymentStatusAndRefundTest`, `ProductionResilienceTest` (reservation expiry, Stripe
reconciliation), `ProductionInfrastructureTest` (security headers, HTTPS behind LB),
`LegalComplianceAndPolicyAcceptanceTest`, `PolicyVersioningTest`, `HostIdentityVerification*`
(private encrypted ID storage), `RedactSensitiveLogDataTest`.

Verified posture:

- Security headers middleware (`App\Http\Middleware\SecurityHeaders`) sets CSP-adjacent
  headers on every response; `.htaccess` mirrors them for static hosts.
- Sessions: `SESSION_SECURE_COOKIE`, `SESSION_HTTP_ONLY`, `SESSION_SAME_SITE=lax`; startup
  guard refuses unsafe production config (`APP_DEBUG=true`, missing `APP_KEY`, etc.).
- Webhooks (Stripe, Twilio, Mailgun, email) verify signatures; unsigned → 403.
- Rate limiting on auth, checkout, QR preview, staff codes, engagement beacon.
- Mass-assignment is allow-list (`$fillable`) everywhere; CSV exports neutralise spreadsheet
  formulas; audit log is append-only.
- Payment credentials come only from the secret store; `.env.example` ships them commented.

**Recommendation:** run an external DAST pass (OWASP ZAP) against staging before launch;
internal coverage is strong but a fresh pair of eyes on the public surface is cheap insurance.

## 5. User acceptance coverage

Feature tests map to the main flows end-to-end:

- **Guest → attendee:** `GuestCheckoutTest`, `CustomerCheckoutFlowTest`, `DiscoveryJourneyTest`,
  `SavedEventsTest`, `TicketCollectionTest`, `ReceiptsAndNotificationsTest`.
- **Host:** `EventWizardTest`, `EventPublishWorkflowTest`, `EventPublicationGatesTest`,
  `EventComplianceAcknowledgementTest`, `HostEventsApiTest`, `MenuStudio`/`ScheduleStudio`/
  `PartnersStudio` coverage inside `FoodMenuAndScheduleTest`, `VendorsAndSponsorsTest`,
  `VenueSeatingTest`, `HostComplianceDashboardTest`, `HostPhotoKindsTest`,
  `HostTerminalAccessTest`, `CulturalCatalogApiTest`, `EventSeries` coverage.
- **Operations:** `TicketCheckInTest`, `WorkerTerminalScreensTest`, `CashLedgerApiTest`,
  `WorkerCashReceiptTest`, `OrderOperationsApiTest`, `OfflineScanningTest`,
  `LiveEventCenterTest`, `EventCancellationTest`, `CancellationWorkflowTest`,
  `SettlementAndPayoutTest`, `RefundRequestController` via `PaymentStatusAndRefundTest`.
- **Admin/compliance:** `AdminConsoleSecurityTest`, `AdminComplianceDashboardTest`,
  `Compliance*` suites, `SupportRequestsApiTest`, `AttendeeExportTest`, `SafetyReport*`.
- **Platform:** `AppleWalletTest`, `GoogleWallet` (via `WalletPassService`), `RewardsSystemTest`,
  `AICoPilotApiTest`, `ThemeSupportTest`, `LegalPagesTest`, SEO (`SitemapTest`,
  `SchemaOrgTest`, `RobotsTxtTest`).

## 6. Files changed in this QA pass

| File | Change |
| --- | --- |
| `database/migrations/2026_11_18_000079_create_event_series_tables.php` | `down()` drops the `event_series_id` index before the constrained foreign id (SQLite rollback fix). |
| `database/factories/EventFactory.php` | **New** — draft/published event factory. |
| `database/factories/OrganizerFactory.php` | **New** — organizer factory. |
| `app/Services/Seo/SchemaService.php` | Real columns for `endDate`/`addressRegion`/`postalCode`; offers now built from `TicketTierCatalog::sellable()`. |
| `routes/web.php` | `GET /robots.txt` route serving `public/robots.txt` as plain text. |
| `resources/views/components/customer-bottom-nav.blade.php` | Authenticated users get a **Saved** tab. |
| `resources/views/layouts/app.blade.php`, `layouts/admin.blade.php` | `theme-color` meta uses real brand colours per colour scheme. |
| `tests/Feature/SitemapTest.php` | `RefreshDatabase` + unescaped XML assertions. |
| `tests/Feature/SchemaOrgTest.php` | `RefreshDatabase`, `state_code`, real tier + unescaped JSON assertions. |
| `tests/Feature/FoodMenuAndScheduleTest.php` | Midnight-safe food-service window. |
| `scripts/test-all.sh` | **New** — one-command test + lint + build runner. |
| `scripts/lighthouse-audit.sh` | **New** — Lighthouse budget audit against a running server. |
| `docs/quality-assurance-report.md`, `deployment-guide.md`, `troubleshooting.md`, `user-guide.md` | **New** — this report and companion guides. |

## 7. Quality checklist

- [x] Full PHPUnit suite executed; all 43 baseline failures root-caused and fixed.
- [x] **Final full-suite confirmation: 815 passed / 0 failed / 1 skipped (9 557 assertions).**
- [x] Security, accessibility, performance and SEO behaviour covered by automated tests.
- [x] `.env.example` documents every required variable incl. Stripe/Twilio/AI/wallet keys.
- [x] Production guards verified (`ProductionInfrastructureTest`, `ProductionResilienceTest`).
- [ ] Manual axe/NVDA/VoiceOver pass on staging (recommended, not automatable here).
- [ ] Lighthouse run on staging via `scripts/lighthouse-audit.sh`.
- [ ] External DAST scan (OWASP ZAP) on staging.
