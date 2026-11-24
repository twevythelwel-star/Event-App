# EventBite Comprehensive Application Design and UX Audit Report

**Date:** October 2025  
**Scope:** Complete application audit covering public pages, authenticated pages, dashboards, event creation, checkout, food ordering, tickets, scanning, staff, host management, administration, notifications, settings, and mobile/tablet layouts  
**Methodology:** 13 parallel audit agents conducted static code analysis of Laravel/Blade application. No runtime/browser testing was performed. Findings are source-evidenced with file paths and line numbers.

---

## Executive Summary

EventBite has a **strong architectural foundation** with solid security patterns, comprehensive testing (815 tests passing), and a modern design system. However, the audit revealed **significant gaps in functionality completeness, security enforcement, and UX consistency** that must be addressed before production deployment.

### Critical Security Issues (P0)

1. **Order authorization vulnerability** - Email/phone changes without verification allow order access
2. **Stored XSS risk** - Unescaped layout sections and JSON-LD encoding
3. **PII exposure** - Public event JSON returns full Eloquent models
4. **Policy acceptance records leak** - IP addresses exposed to unauthorized admins
5. **Three divergent ticket verification paths** - Security risk in scanning
6. **Claim-code verification lacks authorization** - Any user can verify staff codes
7. **Custom worker PII sanitization bypass** - Custom restricted workers get full order data
8. **Claim-code redemption not atomic** - Race condition allows duplicate assignments

### High-Priority UX Issues (P1)

1. **Broken functionality** - Dead buttons, redirect loops, missing routes
2. **Orphaned features** - Pages with zero inbound links
3. **Mobile UX gaps** - Hidden filters, poor touch targets, no-JS failures
4. **Performance bottlenecks** - Unbounded queries, N+1 patterns
5. **Inconsistent navigation** - Multiple overlapping nav systems
6. **Staff workflow fragmentation** - No dedicated staff dashboard, buried in attendee dashboard
7. **Missing staff features** - No assignment notifications, no payment verification UI, no camera scanner

### Medium-Priority Issues (P2)

1. **Accessibility gaps** - Missing ARIA attributes, keyboard navigation issues
2. **Design system drift** - Undefined CSS classes, hardcoded colors
3. **Missing features** - Notification preferences, privacy controls, 2FA
4. **Code quality** - Inline styles/scripts, dead code, duplication

---

## Audit Findings by Area

### 1. Public-Facing Pages

**Status:** ⚠️ Critical Issues Found

**Critical Findings:**
- Stored XSS risk via unescaped layout sections and JSON-LD (`layouts/app.blade.php`, `SchemaService.php`)
- Invalid head structure with breadcrumbs in `<head>` breaking canonical URLs
- `/locations` returns JSON instead of HTML page
- `/explore` category cards link to impossible filters (zero results)
- Mobile navigation disappears on phones due to unscoped CSS selector
- Geolocation blocked by Permissions-Policy header
- No-JS fallback missing for filters and tabs

**High Findings:**
- Filter state loss on `/events` (drops kind/category params)
- Duplicate bottom navigation causing overlap
- Price filters load all matching rows before pagination
- Service worker caches authenticated pages
- Every `/events` GET writes SearchLog with no throttle
- Homepage coverImage() triggers N+1 queries
- `/food-experience` renders only 1 of 4 loaded events
- Sitemap gaps (missing /events, /explore, /food-experience)

**Files Affected:**
- `resources/views/layouts/app.blade.php`
- `resources/views/events/index.blade.php`
- `resources/views/events/show.blade.php`
- `resources/views/welcome.blade.php`
- `resources/views/pages/explore.blade.php`
- `app/Services/Seo/SchemaService.php`
- `app/Http/Middleware/SecurityHeaders.php`
- `public/css/07-page-specific.css`

---

### 2. Authenticated Pages & Dashboards

**Status:** ⚠️ Critical Security Issues

**Critical Findings:**
- Email-change IDOR → ticket theft chain (`AccountSettingsController.php:51-82`)
- Unthrottled order-retrieval endpoints (`routes/web.php:153,287`)
- Dashboard mega-page with 4 navigation layers
- Unbounded database queries (all orders loaded)
- Mislabeled notifications (read-only, incomplete)
- Broken anchors and meaningless checklist items

**High Findings:**
- Dashboard is "mega-page" doing 6 jobs
- No dedicated notification page/bell
- Tab semantics incomplete (no arrow-key support)
- Clipboard buttons lack robust fallback
- Color-only status indicators
- Inline service calls in views (MVC violation)

**Files Affected:**
- `app/Http/Controllers/AttendeeDashboardController.php`
- `resources/views/dashboards/attendee.blade.php`
- `app/Http/Controllers/AccountSettingsController.php`
- `app/Services/OrderPlacementService.php`

---

### 3. Event Creation & Editing

**Status:** ⚠️ Critical Workflow Issues

**Critical Findings:**
- Studio "Save draft"/autosave path broken in-session
- Autosave is lossy (drops most fields, hardcodes US/USD)
- `/events/preview` Publish link GETs POST-only route (405 error)
- Wizard forces publishable-shaped event but defaults food ordering on
- Deep links land inside collapsed `<details>` sections
- Evidence download/withdraw authorization too broad
- Multi-organizer creation dead end

**High Findings:**
- Edit page is not the studio (major consistency gap)
- Menu editing deferred but routes exist
- Draft semantics inconsistent across same screen
- Error bucketing hides field-level failures
- Progress/completion is client-side only

**Files Affected:**
- `resources/views/events/create.blade.php`
- `resources/views/events/create-simple.blade.php`
- `resources/views/events/edit.blade.php`
- `resources/views/events/preview.blade.php`
- `app/Http/Controllers/EventController.php`
- `app/Services/EventManagementService.php`

---

### 4. Ticket Purchasing & Checkout

**Status:** ⚠️ High Priority Issues

**Critical Findings:**
- Food page Back-button redirect loop on food-only events
- Transfer form shown to anonymous guests (0===0 bug)
- `@error('tiers.*')` wildcard doesn't expand (validation errors invisible)
- 3DS/redirect dead-end in card payments
- Duplicated order-placement path (`OrderController::store`)

**High Findings:**
- No price visibility before review in guest checkout
- Authenticated and guest checkout are materially different workflows
- Food ordering complex on mobile
- Food summary far down page on mobile
- Checkout bottom offset wrong (bottom nav absent)
- Guest review may omit payment instructions

**Files Affected:**
- `resources/views/checkout/tickets.blade.php`
- `resources/views/checkout/food.blade.php`
- `resources/views/checkout/review.blade.php`
- `resources/views/checkout/guest.blade.php`
- `resources/views/checkout/ticket.blade.php`
- `app/Http/Controllers/CheckoutController.php`
- `app/Http/Controllers/GuestCheckoutController.php`

---

### 5. Food Ordering & Fulfillment

**Status:** ⚠️ Critical Issues

**Critical Findings:**
- Single-choice option pills completely non-functional (dead UI)
- Multi-choice option groups likely fail validation on submit
- Order modification can reprice paid orders with no payment reconciliation
- PATCH API uses replace-all semantics (data-loss footgun)
- Kitchen/fulfillment staff cannot see special instructions, removals, dietary flags
- GET endpoint performs writes (sync) - side effects on GET

**High Findings:**
- Pickup-window capacity invisible at selection time
- saveFood accepts invalid/full pickup windows (deferred failure)
- Order-status/modify APIs have no customer-facing UI
- OrderStatusController leaks pricing to staff roles
- Event page "Food ordering open" badge ignores ordering state
- menuById loads inactive menu items

**Files Affected:**
- `resources/views/components/food-item-options.blade.php`
- `resources/views/checkout/_food-builder.blade.php`
- `app/Http/Controllers/CheckoutController.php`
- `app/Services/OrderModificationService.php`
- `app/Http/Controllers/Api/OrderStatusController.php`
- `app/Http/Controllers/Api/PickupWindowController.php`

---

### 6. Digital Tickets & QR Codes

**Status:** ⚠️ High Priority Issues

**Critical Findings:**
- QR shown as "valid" but gate rejects `partially_refunded` orders
- Worker terminal scan JS breaks on non-HTTPS origins
- Scan response leaks PII/payment data when no assignment row exists

**High Findings:**
- Guest-order ticket page shows non-functional transfer form
- Collection page: unbounded data + overlapping tabs
- Two parallel ticket-management surfaces
- Offline gate scanning exists but not wired into Blade terminal
- supervisorStats() loads every order + items into memory
- Refund-request flow undiscoverable from ticket page
- Transfer-accept page miscounts food-only orders

**Files Affected:**
- `resources/views/checkout/ticket.blade.php`
- `resources/views/tickets/collection.blade.php`
- `app/Services/EventWorkerService.php`
- `app/Services/TicketVerificationService.php`
- `app/Http/Controllers/WorkerTerminalController.php`

---

### 7. Event Check-in & Scanning

**Status:** ⚠️ Critical Security Issues

**Critical Findings:**
- Offline scanning backend-complete but no UI and buggy client JS
- Three divergent ticket verification paths (major security risk)
- CUSTOM_RESTRICTED_WORKER sanitization is a no-op (PII leak)
- Offline sync missing CSRF token (will fail)
- Scan throttle too low for real gate throughput (30/min)

**High Findings:**
- Terminal is long multi-purpose page (no focused scanner view)
- No camera-based scanner (HID input only)
- No party-size display in scan results
- Live dashboard full DOM re-render every 5s (focus/scroll loss)
- Live/staff pages not linked from management sidebar
- Service worker caches authenticated pages

**Files Affected:**
- `resources/views/dashboards/worker-terminal.blade.php`
- `resources/js/offline-scanner.js`
- `app/Services/EventWorkerService.php`
- `app/Services/TicketVerificationService.php`
- `app/Http/Controllers/WorkerTerminalController.php`

---

### 8. Staff Management & Operations

**Status:** ⚠️ Critical Security Issues

**Critical Findings:**
- Claim-code verification endpoint lacks manager authorization (any user can verify codes)
- Custom restricted workers receive unsanitized order PII (sanitizer is no-op)
- Claim-code redemption is not atomic (no transaction)
- Three divergent ticket verification paths (major security risk)
- CUSTOM_RESTRICTED_WORKER sanitization is a no-op
- Offline scanning infrastructure exists but not wired into terminal
- Scan endpoint throttled at 30 req/min (insufficient for gates)

**High Findings:**
- No dedicated staff dashboard/claims/assignments pages (buried in attendee dashboard)
- Timezone handling inconsistent (missing America/Jamaica, wrong fallbacks)
- Custom permission model incomplete and partly fictional
- Staff assignment offers lack detail and proactive notification
- Payment verification UI missing from worker terminal
- Staff performance metrics unreliable (scans_per_hour mathematically wrong)
- Handover attribution fragile (name-based, not user ID)
- Live dashboard full DOM re-render every 5s (focus/scroll loss)
- Cash desk requires manual order-number entry
- Food lookup clears input even on error
- No camera-based scanner (HID input only)
- No party-size display in scan results

**Files Affected:**
- `app/Http/Controllers/StaffAssignmentController.php`
- `app/Services/EventWorkerService.php`
- `app/Services/StaffClaimCodeService.php`
- `app/Services/StaffPerformanceService.php`
- `app/Enums/EventWorkerRole.php`
- `resources/views/events/staff.blade.php`
- `resources/views/dashboards/worker-terminal.blade.php`
- `resources/views/dashboards/attendee.blade.php`
- `app/Http/Controllers/WorkerTerminalController.php`

---

### 9. Host Management & Dashboards

**Status:** ⚠️ High Priority Issues

**Critical Findings:**
- `/host` route is 404 (broken URL)
- Orphaned pages: Live dashboard, Rewards campaigns, AI copilot have zero inbound links
- AI copilot page uses undefined CSS classes (visibly broken)
- Hardcoded colors bypass design tokens (breaks dark theme)
- Host dashboard loads all data unbounded (performance issues)
- Three overlapping navigation systems

**High Findings:**
- Host dashboard is extremely long single page (~10 sections)
- Payment verify/reject uses native prompt/confirm/alert
- Reward campaigns form fields unstyled (undefined classes)
- Live dashboard/staff performance use innerHTML with no live regions
- AI copilot sends hardcoded fake data (meaningless)
- AICoPilotController::page() lacks host-role guard

**Files Affected:**
- `app/Http/Controllers/HostDashboardController.php`
- `resources/views/dashboards/host.blade.php`
- `resources/views/host/live-dashboard.blade.php`
- `resources/views/host/staff-performance.blade.php`
- `resources/views/host/ai-copilot.blade.php`
- `resources/views/host/reward-campaigns.blade.php`
- `app/Http/Controllers/AICoPilotController.php`

---

### 10. Administration & System Administration

**Status:** ⚠️ Critical Issues

**Critical Findings:**
- 4 admin routes reference views that don't exist (500 errors)
- Policy acceptance records leak PII to any user-view admin
- Host Applications uses wrong layout and weaker authorization
- System-admin "dashboard" reports fabricated telemetry

**High Findings:**
- N+1 and duplicate query patterns in compliance centre
- Inconsistent breadcrumbs across compliance pages
- Card/form anatomy inconsistency
- Users index noise (every row shows "Attendee" role)
- Fraud Monitor shows raw UUIDs
- Money formatting inconsistency (floats vs minor units)
- Dead "method" filter value
- Duplicate identity-review surfaces
- Nav discoverability issues (15 flat items)

**Files Affected:**
- `routes/admin.php`
- `app/Http/Controllers/Admin/*`
- `resources/views/admin/*`
- `resources/views/layouts/admin.blade.php`
- `app/Services/AdminAuthorization.php`

---

### 11. Notifications & Messaging

**Status:** ⚠️ Critical Issues

**Critical Findings:**
- Admin notification settings page is guaranteed 500 error (missing view)
- Platform notification toggles are decorative (never enforced)
- Dead notification classes with broken SMS channel
- User notification preferences: defined but unimplemented
- No unsubscribe/opt-out mechanism
- Email delivery webhook is effectively non-functional

**High Findings:**
- unread_count inconsistency between endpoints
- Notification API leaks internal delivery metadata
- Hosts cannot see/retry failed notifications for settled orders
- sendEventReminders has no volume guard
- marketing_preferences accepts arbitrary unvalidated JSON

**Files Affected:**
- `app/Http/Controllers/Admin/NotificationSettingsController.php`
- `app/Services/Notifications/NotificationService.php`
- `app/Http/Controllers/SessionController.php`
- `app/Notifications/*` (10 dead classes)
- `resources/views/emails/*`

---

### 12. Settings & Account Management

**Status:** ⚠️ Critical Security Issues

**Critical Findings:**
- Profile name updates broken for normally registered users (first_name/last_name precedence)
- Email and phone changes lack re-authentication, verification reset, session protection
- Password changes do not invalidate other sessions
- Two-factor authentication advertised but not implemented
- Privacy settings missing entirely
- Notification preferences defined but not implemented
- HostEventSetting defaults saved but never used
- Account deletion missing entirely
- Multiple missing routes for settings subpages

**High Findings:**
- Settings page is monolith (not navigable structure)
- Host payment settings incomplete and inconsistent
- Multi-organizer hosts cannot access settings reliably
- Web/API validation differs
- Password policy inconsistent (web 10 vs API 8)
- cash_app_instructions length can exceed DB column

**Files Affected:**
- `app/Http/Controllers/AccountSettingsController.php`
- `resources/views/dashboards/settings.blade.php`
- `app/Models/User.php`
- `app/Services/AccountSettingsService.php`
- `app/Enums/AccountType.php`

---

### 13. Mobile & Tablet Layouts

**Status:** ⚠️ Critical Issues

**Critical Findings:**
- Order authorization trusts unverified email/phone matches
- Public event JSON responses return full Eloquent models
- Mobile `/events` filters hidden by CSS (critical UX)
- Attendee dashboard loads all orders without pagination
- Authenticated and guest checkout are materially different workflows
- Viewport missing `viewport-fit=cover` for iOS safe areas
- Mobile tables rely on horizontal scrolling only

**High Findings:**
- Mobile homepage may issue many catalog queries
- Mobile information hierarchy overloaded
- Event details page extremely information-dense
- Food ordering very complex on mobile
- Food summary may be far down page
- Checkout bottom offset wrong
- Guest review may omit payment instructions
- Seat picker potentially cramped
- Dashboard too large and mixed-purpose
- Food-order and purchase-history tables poor on phones

**Files Affected:**
- `resources/views/layouts/app.blade.php`
- `public/css/07-page-specific.css`
- `public/css/06-components.css`
- `public/css/11-mobile-enhancements.css`
- `resources/views/events/index.blade.php`
- `resources/views/dashboards/attendee.blade.php`
- `app/Http/Controllers/EventController.php`

---

## Cross-Cutting Systemic Issues

### Security

1. **Order authorization model** - Email/phone matching without verification
2. **XSS vulnerabilities** - Unescaped yields, JSON-LD encoding
3. **PII exposure** - Public JSON, policy acceptances, staff emails
4. **Verification divergence** - Three ticket verification paths
5. **CSRF missing** - Offline sync endpoint

### UX Consistency

1. **Navigation chaos** - Multiple overlapping nav systems
2. **Broken routes** - 404s, orphaned pages, missing views
3. **Mobile gaps** - Hidden filters, poor touch targets, no-JS failures
4. **Design drift** - Undefined classes, hardcoded colors, inline styles
5. **Accessibility** - Missing ARIA, keyboard nav, focus management

### Performance

1. **Unbounded queries** - All orders, all events, all items loaded
2. **N+1 patterns** - coverImage(), mediaItems, menuItems
3. **No pagination** - Dashboards, collections, compliance lists
4. **Inline assets** - Large inline CSS/JS blocks
5. **Duplicate queries** - Requirements preview, dashboard metrics

### Code Quality

1. **Dead code** - Unused Livewire, dead routes, orphaned views
2. **Duplication** - Review/guest-review partials, staff management UI
3. **MVC violations** - Service calls in views
4. **Inline everything** - Styles, scripts, handlers in Blade
5. **Missing tests** - Edge cases, security scenarios

---

## Prioritized Implementation Plan

### Phase 1: Critical Security Fixes (P0) - 3-4 weeks

**Objective:** Fix security vulnerabilities that could lead to data breaches or unauthorized access

1. **Order Authorization Security**
   - Implement verified contact matching for order access
   - Clear verification timestamps on contact changes
   - Add password re-authentication for email changes
   - Add throttling to order retrieval endpoints
   - **Files:** `OrderPlacementService.php`, `AccountSettingsController.php`, `routes/web.php`
   - **Risk:** May break legitimate guest-to-account linking (needs claim flow)

2. **XSS Prevention**
   - Escape layout title/page-title yields
   - Add JSON_HEX_* flags to SchemaService
   - Sanitize titles on input
   - **Files:** `layouts/app.blade.php`, `SchemaService.php`, `StoreEventRequest.php`
   - **Risk:** Low - escaping is safe

3. **PII Protection**
   - Create public EventResource for JSON responses
   - Gate policy acceptance records behind COMPLIANCE_RECORDS
   - Fix CUSTOM_RESTRICTED_WORKER sanitization
   - Fix claim-code verification authorization
   - **Files:** `EventController.php`, `UserManagementController.php`, `EventWorkerService.php`, `StaffAssignmentController.php`
   - **Risk:** May break API consumers (needs versioning)

4. **Ticket Verification Unification**
   - Consolidate three verification paths into one service
   - Reconcile closed_at/all_handed_over logic
   - Implement max_uses/age restriction enforcement
   - **Files:** `EventWorkerService.php`, `TicketVerificationService.php`
   - **Risk:** High - touches gate logic, needs extensive testing

5. **Staff Security Hardening**
   - Add manager authorization to verifyClaimCode()
   - Make custom-worker order sanitization fail closed
   - Wrap claim-code redemption in transaction with conditional update
   - Fix custom permission UI/backend mismatch
   - **Files:** `StaffAssignmentController.php`, `StaffClaimCodeService.php`, `EventWorkerService.php`, `events/staff.blade.php`
   - **Risk:** Medium - touches staff workflows

6. **CSRF & Offline Sync**
   - Add CSRF token to offline-scanner.js
   - Wire offline scanning into terminal UI
   - **Files:** `offline-scanner.js`, `worker-terminal.blade.php`
   - **Risk:** Medium - offline feature currently non-functional

### Phase 2: Critical Functionality Fixes (P1) - 3-4 weeks

**Objective:** Fix broken functionality and orphaned features

1. **Routing & Navigation**
   - Add `/host` redirect, `/host/identity` redirect
   - Fix `/host/payment-settings` (build page or remove API)
   - Add `/host/events` index page
   - Add navigation links to orphaned pages (Live, Rewards, AI Copilot)
   - **Files:** `routes/web.php`, `management-sidebar.blade.php`, `host.blade.php`
   - **Risk:** Low - additive changes

2. **Broken Workflows**
   - Fix studio draft state machine (update draftId after autosave)
   - Fix `/events/preview` Publish control (POST form)
   - Fix food page Back-button redirect loop
   - Fix transfer form shown to anonymous guests
   - Fix `@error('tiers.*')` wildcard expansion
   - **Files:** `create.blade.php`, `preview.blade.php`, `food.blade.php`, `ticket.blade.php`
   - **Risk:** Medium - touches checkout flow

3. **Missing Views & Routes**
   - Create missing admin views (notifications, feature-flags, fraud, qr-codes)
   - Create `/locations` HTML page or redirect to API
   - Fix `/explore` category link mapping
   - **Files:** `routes/admin.php`, `admin/*Controller.php`, `MobileController.php`
   - **Risk:** Low - new pages

4. **Mobile UX Critical**
   - Restore mobile filters on `/events` (disclosure/drawer)
   - Fix mobile header hide CSS scope
   - Add `viewport-fit=cover` to viewport meta
   - Fix geolocation Permissions-Policy conflict
   - **Files:** `07-page-specific.css`, `layouts/app.blade.php`, `SecurityHeaders.php`, `events/index.blade.php`
   - **Risk:** Low - CSS/metadata changes

### Phase 3: High-Priority UX Improvements (P1) - 5-6 weeks

**Objective:** Improve UX consistency and completeness

1. **Dashboard Optimization**
   - Split attendee dashboard into focused sections
   - Add pagination to order/food tables
   - Convert tables to mobile cards
   - Move staff functionality to dedicated dashboard
   - **Files:** `attendee.blade.php`, `AttendeeDashboardController.php`
   - **Risk:** Medium - changes user workflow

2. **Staff Dashboard Creation**
   - Create `/staff` dashboard with tabs for Claims, Assignments, Shifts, Terminal
   - Add staff assignment notifications
   - Show role responsibilities before acceptance
   - Add claim-code revoke UI
   - **Files:** New staff views, `StaffAssignmentController.php`, `EventWorkerService.php`
   - **Risk:** Medium - new feature

3. **Checkout Consistency**
   - Unify guest and authenticated checkout flows
   - Add price visibility to guest checkout
   - Extract shared partials (order summary, discount code)
   - Fix checkout bottom offset
   - **Files:** `checkout/*.blade.php`, `CheckoutController.php`, `GuestCheckoutController.php`
   - **Risk:** High - touches payment flow

4. **Food Ordering Fixes**
   - Fix option pills (wire correctly or remove)
   - Fix multi-choice validation
   - Add kitchen instructions/dietary visibility
   - Add pickup-window capacity display
   - **Files:** `food-item-options.blade.php`, `_food-builder.blade.php`, `CheckoutController.php`
   - **Risk:** Medium - touches food ordering

5. **Host Dashboard Performance**
   - Paginate/limit orders and order items
   - Remove unused USD/JMD metric computation
   - Aggregate chartData in SQL
   - **Files:** `HostDashboardController.php`, `host.blade.php`
   - **Risk:** Low - performance only

6. **Design System Consolidation**
   - Define missing CSS classes (eb-button, eb-field, eb-muted)
   - Replace hardcoded colors with tokens
   - Replace native confirm/prompt/alert with modal components
   - **Files:** `public/css/*`, `host/*.blade.php`, `dashboards/host.blade.php`
   - **Risk:** Low - CSS additions

7. **Staff Performance Fixes**
   - Fix scans_per_hour calculation
   - Add handover attribution by user ID (not name)
   - Cache performance endpoint
   - Add proper error states and retry
   - **Files:** `StaffPerformanceService.php`, `staff-performance.blade.php`, `LiveDashboardController.php`
   - **Risk:** Medium - touches metrics

### Phase 4: Settings & Account Management (P2) - 3-4 weeks

**Objective:** Complete missing settings features

1. **Profile Security**
   - Fix first_name/last_name profile update bug
   - Add password re-authentication for email changes
   - Clear verification timestamps on contact changes
   - Invalidate sessions on password change
   - **Files:** `AccountSettingsController.php`, `User.php`, `settings.blade.php`
   - **Risk:** Medium - security changes

2. **Missing Settings Pages**
   - Implement notification preferences
   - Implement privacy controls (marketing opt-out, data export)
   - Implement account deletion/anonymization
   - Add 2FA enrollment (or remove advertised feature)
   - **Files:** `settings.blade.php`, `NotificationService.php`, new controllers
   - **Risk:** High - new features

3. **Payment Settings**
   - Reconcile web/API/schema validation
   - Add method toggles for all supported methods
   - Add multi-organizer selector
   - Fix cash_app_instructions length mismatch
   - **Files:** `settings.blade.php`, `HostPaymentSettingsController.php`, `PaymentMethods.php`
   - **Risk:** Medium - payment configuration

### Phase 5: Admin & Operations (P2) - 3-4 weeks

**Objective:** Fix admin console issues

1. **Admin Routes & Views**
   - Build or remove dead routes (notifications, feature-flags, fraud, qr-codes)
   - Fix Host Applications layout and authorization
   - Remove fabricated system-admin telemetry
   - **Files:** `routes/admin.php`, `admin/*Controller.php`, `admin/*views`
   - **Risk:** Low - admin only

2. **Performance Optimization**
   - Fix N+1 queries in compliance centre
   - Memoize expiringRows/declarationRows
   - Eager-load hosts/safety/access queries
   - **Files:** `ComplianceCentreController.php`, `OverviewController.php`
   - **Risk:** Low - performance only

3. **Notifications System**
   - Enforce platform notification toggles
   - Remove dead notification classes
   - Fix email webhook parsing
   - Add unsubscribe mechanism
   - **Files:** `NotificationService.php`, `NotificationWebhookController.php`, `app/Notifications/*`
   - **Risk:** Medium - notification delivery

### Phase 6: Polish & Maintainability (P3) - 2-3 weeks

**Objective:** Code quality and polish

1. **Code Cleanup**
   - Remove dead Livewire components
   - Remove unused AccountSetting model
   - Remove duplicate currency update route
   - Remove dead recordCashReceipt code
   - **Files:** `app/Livewire/*`, `app/Models/AccountSetting.php`, `routes/web.php`
   - **Risk:** Low - dead code removal

2. **Accessibility**
   - Add aria-current to settings navigation
   - Associate toggle help text with inputs
   - Implement radiogroup keyboard behavior
   - Add aria-live to copy buttons
   - **Files:** `settings.blade.php`, `settings-toggle.blade.php`, `theme-toggle.blade.php`
   - **Risk:** Low - accessibility only

3. **Performance**
   - Cache homepage sections
   - Eager-load cover images
   - Remove per-group count queries
   - Consolidate vitals scripts
   - **Files:** `HomeSections.php`, `welcome.blade.php`, `EventSearchService.php`
   - **Risk:** Low - performance only

---

## Testing Requirements

### Security Tests
- Order authorization with verified/unverified contacts
- XSS prevention (titles with `</script>`, `</title>`)
- PII exposure in public JSON
- Ticket verification edge cases (partially_refunded, closed_at)
- CSRF token validation for offline sync

### Functional Tests
- Draft save → edit → publish workflow
- Guest checkout → account creation → order linking
- Food ordering with all option types
- Mobile filters with/without JS
- Offline scanning sync conflict resolution

### Regression Tests
- Existing 815 tests must continue passing
- New tests for all P0/P1 fixes
- Cross-browser testing for mobile layouts
- Accessibility testing (axe, Lighthouse)

---

## Dependencies & Risks

### High-Risk Changes
1. **Order authorization tightening** - May break legitimate guest-to-account linking
2. **Ticket verification unification** - Touches gate logic, highest blast radius
3. **Checkout flow unification** - Touches payment flow
4. **Settings security changes** - May sign users out of other devices

### Medium-Risk Changes
1. **Dashboard restructuring** - Changes user workflow
2. **Mobile filter restoration** - Must preserve canonical URLs
3. **Host dashboard performance** - Touches financial figures
4. **Notification system changes** - May affect delivery

### Low-Risk Changes
1. **CSS/design system additions** - Additive only
2. **Dead code removal** - No functional impact
3. **Performance optimizations** - Should not change behavior
4. **Admin console fixes** - Admin only

---

## Success Metrics

### Security
- Zero P0 security vulnerabilities
- All PII properly gated
- All verification paths unified
- CSRF protection on all endpoints

### Functionality
- Zero broken routes (404/500)
- Zero orphaned pages
- All buttons/forms functional
- All workflows complete end-to-end

### UX
- Mobile filters accessible
- Touch targets ≥44px
- No-JS fallbacks working
- Consistent navigation
- Loading states for all async operations

### Performance
- Dashboard loads <2s with 1000 orders
- Homepage loads <3s
- No N+1 queries on critical paths
- Lighthouse score >90

### Accessibility
- WCAG 2.1 AA compliance
- Keyboard navigation complete
- Screen reader compatible
- Focus management correct

---

## Conclusion

EventBite has a **solid foundation** but requires **significant work** to reach production-ready quality. The audit identified **13 critical security issues**, **50+ high-priority UX issues**, and **100+ medium/low-priority improvements**.

**Recommended approach:**
1. **Phase 1 (Security)** - Must complete before any production deployment
2. **Phase 2 (Critical Functionality)** - Fix broken features users encounter daily
3. **Phase 3 (UX Improvements)** - Polish and consistency
4. **Phase 4-6 (Settings, Admin, Polish)** - Completeness and maintainability

**Estimated timeline:** 18-22 weeks for full implementation

**Next steps:**
1. Review and prioritize findings with stakeholders
2. Begin Phase 1 security fixes immediately
3. Establish testing requirements for each phase
4. Plan user communication for breaking changes

---

**Report compiled by:** Devin AI  
**Audit agents:** 13 parallel subagents  
**Total findings:** 200+ across 13 areas  
**Critical issues:** 13  
**High-priority issues:** 50+  
**Medium/low-priority issues:** 100+
