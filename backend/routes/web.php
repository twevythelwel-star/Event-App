<?php

declare(strict_types=1);

use App\Http\Controllers\AccountSettingsController;
use App\Http\Controllers\Admin\CulturalCatalogController as AdminCulturalCatalogController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\Api\AICoPilotController;
use App\Http\Controllers\Api\AttendeeExportController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CulturalCatalogController;
use App\Http\Controllers\Api\EventReportsController;
use App\Http\Controllers\Api\HostEventsController;
use App\Http\Controllers\Api\LiveDashboardController;
use App\Http\Controllers\Api\LocationCatalogController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\OfflineDataController;
use App\Http\Controllers\Api\OfflineSyncController;
use App\Http\Controllers\Api\OrderOperationsController;
use App\Http\Controllers\Api\OrderStatusController;
use App\Http\Controllers\Api\PickupWindowController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\RewardsController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\SettlementController;
use App\Http\Controllers\Api\SupportRequestsController;
use App\Http\Controllers\AttendeeDashboardController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\MagicLinkController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\CalendarIntegrationController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventInquiryController;
use App\Http\Controllers\EventLocationController;
use App\Http\Controllers\EventPassController;
use App\Http\Controllers\EventPhotosController;
use App\Http\Controllers\EventQrController;
use App\Http\Controllers\EventRequirementsController;
use App\Http\Controllers\EventReviewController;
use App\Http\Controllers\EventSeriesController;
use App\Http\Controllers\EventWizardController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\HostApplicationController;
use App\Http\Controllers\HostAttendeesController;
use App\Http\Controllers\HostAudienceController;
use App\Http\Controllers\HostBusinessController;
use App\Http\Controllers\HostCommunicationController;
use App\Http\Controllers\HostComplianceController;
use App\Http\Controllers\HostDashboardController;
use App\Http\Controllers\HostEmergencyController;
use App\Http\Controllers\HostEventFinancesController;
use App\Http\Controllers\HostIdentityVerificationController;
use App\Http\Controllers\HostInsightsController;
use App\Http\Controllers\HostInventoryController;
use App\Http\Controllers\HostPassController;
use App\Http\Controllers\HostPaymentSettingsController;
use App\Http\Controllers\HostTaxSummaryController;
use App\Http\Controllers\HostTranslationsController;
use App\Http\Controllers\LegalPageController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\MenuStudioController;
use App\Http\Controllers\MobileAnalyticsController;
use App\Http\Controllers\MobileController;
use App\Http\Controllers\NameBadgeController;
use App\Http\Controllers\NotificationWebhookController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrganizerFollowController;
use App\Http\Controllers\OrganizerIntegrationsController;
use App\Http\Controllers\OrganizerStorefrontController;
use App\Http\Controllers\OrganizerTeamController;
use App\Http\Controllers\PartnersStudioController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\PerformanceVitalsController;
use App\Http\Controllers\PolicyAcknowledgementController;
use App\Http\Controllers\QuickOrderController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\RefundRequestController;
use App\Http\Controllers\RoleSwitchController;
use App\Http\Controllers\SafetyReportController;
use App\Http\Controllers\SavedEventsController;
use App\Http\Controllers\ScheduleStudioController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\StaffAssignmentController;
use App\Http\Controllers\SystemAdminDashboardController;
use App\Http\Controllers\TicketingStudioController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\VendorApplicationController;
use App\Http\Controllers\VenueDesignerController;
use App\Http\Controllers\WidgetController;
use App\Http\Controllers\WorkerKioskController;
use App\Http\Controllers\WorkerTerminalController;
use App\Http\Middleware\EnsureAccountType;
use App\Http\Middleware\VerifyEmailWebhookSignature;
use App\Http\Middleware\VerifyTwilioSignature;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes - EventBite Enterprise Ticketing & Authentication
|--------------------------------------------------------------------------
*/

// Public homepage: multicultural event discovery (signed-in users are sent to their dashboard)
Route::get('/', [HomeController::class, 'index'])->name('home');

// Core Web Vitals beacon from js/performance-monitor.js (sampled, throttled, validated).
Route::post('/performance/vitals', [PerformanceVitalsController::class, 'store'])
    ->name('performance.vitals')->middleware('throttle:60,1');

// Mobile engagement analytics beacon (see docs/mobile-optimization.md). sendBeacon cannot send a
// CSRF token, so like the widget track beacon it is CSRF-exempt; the payload is validated and the
// route is throttled.
Route::post('/mobile/engagement', [MobileAnalyticsController::class, 'store'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('mobile.engagement')->middleware('throttle:120,1');

// CSP violation reports from browsers (Content-Security-Policy-Report-Only phase).
// Reports carry no CSRF token; payload is untrusted JSON that is only logged.
Route::post('/csp-report', [CspReportController::class, 'store'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('csp.report')->middleware('throttle:60,1');
Route::get('/events', [EventController::class, 'index'])->name('events.index');
// Public organizer storefront: /organizers/{slug} lists their published public events.
Route::get('/organizers/{slug}', [OrganizerStorefrontController::class, 'show'])->name('organizers.show')->middleware('throttle:60,1');
Route::get('/locations', [LocationCatalogController::class, 'index'])->name('locations.catalog');

// robots.txt lives in public/ for production web servers; serve it through the app as well so the
// crawler directives resolve in every environment (tests, artisan serve, containers without a docroot).
Route::get('/robots.txt', function () {
    // The Sitemap line must point at this deployment's own URL, not a hardcoded domain.
    $body = file_get_contents(public_path('robots.txt'));
    $body = preg_replace(
        '/^Sitemap:.*$/m',
        'Sitemap: '.route('sitemap.index'),
        $body
    );

    return response($body, 200, [
        'Content-Type' => 'text/plain; charset=UTF-8',
    ]);
})->name('robots.txt');

// Sitemap routes (public, rate-limited)
// Readiness probe (database, cache, queue, scheduler heartbeat); liveness stays at /up.
Route::get('/health/ready', ReadinessController::class)->name('health.ready')->middleware('throttle:60,1');

Route::get('/sitemap.xml', [SitemapController::class, '__invoke'])->name('sitemap.index')->middleware('throttle:60,1');
Route::get('/sitemap-main.xml', [SitemapController::class, 'main'])->name('sitemap.main')->middleware('throttle:60,1');
Route::get('/sitemap-events.xml', [SitemapController::class, 'events'])->name('sitemap.events')->middleware('throttle:60,1');
Route::get('/sitemap-locations.xml', [SitemapController::class, 'locations'])->name('sitemap.locations')->middleware('throttle:60,1');
Route::get('/sitemap-legal.xml', [SitemapController::class, 'legal'])->name('sitemap.legal')->middleware('throttle:60,1');

// Public discovery pages — one responsive view tree for every device (see docs/responsive-design.md).
Route::get('/explore', [MobileController::class, 'explore'])->name('explore.index');
Route::get('/food-experience', [MobileController::class, 'foodExperience'])->name('food.experience');
// Legacy mobile-only paths redirect to the unified pages.
Route::redirect('/mobile/explore', '/explore', 301);
Route::redirect('/mobile/food-experience', '/food-experience', 301);

// Public legal and policy pages (LegalPages): each shows the policy version in force and its history.
Route::get('/legal', [LegalPageController::class, 'index'])->name('legal.index');
Route::get('/legal/jurisdictions', [LegalPageController::class, 'jurisdictions'])->name('legal.jurisdictions');
Route::get('/legal/jurisdictions/{state}', [LegalPageController::class, 'jurisdiction'])->where('state', '[A-Za-z]{2}')->name('legal.jurisdiction');
Route::get('/legal/{slug}', [LegalPageController::class, 'show'])->where('slug', '[a-z-]+')->name('legal.show');

// Public company and information pages.
Route::view('/about', 'pages.about')->name('pages.about');
Route::view('/contact', 'pages.contact')->name('pages.contact');
Route::view('/pricing', 'pages.pricing')->name('pages.pricing');
Route::view('/services', 'pages.services')->name('pages.services');
Route::view('/blog', 'pages.blog')->name('pages.blog');
Route::view('/coming-soon', 'pages.coming-soon')->name('pages.coming-soon');

// Event QR short links: resolve only for published events; never used for admission
Route::get('/e/{code}', [EventQrController::class, 'resolve'])->where('code', '[A-Za-z0-9]{10}')->name('event-qr.resolve')->middleware('throttle:120,1');
// A typographic flyer for events whose host has not uploaded one
Route::get('/events/{id}/flyer.svg', [EventController::class, 'generatedFlyer'])->name('events.generated-flyer')->middleware('throttle:240,1');
Route::get('/e/{code}/qr.svg', [EventQrController::class, 'publicArtwork'])->where('code', '[A-Za-z0-9]{10}')->name('event-qr.public')->middleware('throttle:120,1');
Route::get('/events/{eventSlug}/menu', [MenuController::class, 'index'])->name('events.menu.index');

// Public "add to calendar" for published events: .ics download plus Google/Outlook deep links.
Route::get('/events/{event}/calendar.ics', [CalendarIntegrationController::class, 'ics'])->name('events.calendar.ics')->middleware('throttle:60,1');
Route::get('/events/{event}/calendar/google', [CalendarIntegrationController::class, 'google'])->name('events.calendar.google')->middleware('throttle:60,1');
Route::get('/events/{event}/calendar/outlook', [CalendarIntegrationController::class, 'outlook'])->name('events.calendar.outlook')->middleware('throttle:60,1');
// Subscribable calendar feeds: an organizer's whole lineup, and the customer's own ticketed events.
Route::get('/calendar/organizers/{organizer}.ics', [CalendarFeedController::class, 'organizer'])->name('calendar.organizer.feed')->middleware('throttle:60,1');

// Public certificate verification (code is the credential; no attendee data beyond name/event/date).
Route::get('/certificates/{code}', [CertificateController::class, 'verify'])->name('certificates.verify')->middleware('throttle:60,1');

// Discovery search type-ahead suggestions (public JSON; must precede the /events/{id} wildcard).
Route::get('/events/suggest', [EventController::class, 'suggest'])->name('events.suggest')->middleware('throttle:60,1');

// Pre-purchase "Contact the organizer" relay (rate-limited, honeypot-guarded).
Route::post('/events/{event}/inquiries', [EventInquiryController::class, 'store'])->name('events.inquiries.store')->middleware('throttle:5,10');

// Embeddable event widgets: the public embed page and the anonymous interaction beacon.
// The beacon is CSRF-exempt because it is sent cross-origin via sendBeacon/fetch.
Route::get('/widgets/{event}/embed', [WidgetController::class, 'embed'])->name('widgets.embed')->middleware('throttle:120,1');
Route::post('/widgets/{event}/track', [WidgetController::class, 'track'])
    ->withoutMiddleware([PreventRequestForgery::class])->middleware('throttle:120,1')->name('widgets.track');

// Provider Delivery Webhooks (signature-verified; exempt from CSRF since providers cannot send a token)
Route::prefix('api/webhooks')
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:120,1')
    ->group(function () {
        Route::post('/twilio/status-callback', [NotificationWebhookController::class, 'handleTwilioStatusCallback'])
            ->middleware(VerifyTwilioSignature::class)
            ->name('webhooks.twilio.status');
        Route::post('/email', [NotificationWebhookController::class, 'handleEmailWebhook'])
            ->middleware(VerifyEmailWebhookSignature::class)
            ->name('webhooks.email');
        Route::post('/stripe', PaymentWebhookController::class)
            ->name('webhooks.stripe');
    });

// Public Guest Routes (Rate-limited against automated abuse)
Route::middleware(['guest'])->group(function () {
    Route::get('/register', [AuthController::class, 'showRegisterForm'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');

    Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

    // Passwordless sign-in: email a single-use link, then consume it.
    Route::post('/login/magic-link', [MagicLinkController::class, 'send'])->name('magic-link.send')->middleware('throttle:5,1');
    // The emailed link opens a confirm page (scanner-safe); only the POST spends the token.
    Route::get('/login/magic-link/verify', [MagicLinkController::class, 'confirm'])->name('magic-login.verify')->middleware('throttle:20,1');
    Route::post('/login/magic-link/verify', [MagicLinkController::class, 'verify'])->name('magic-login.consume')->middleware('throttle:10,1');

    // Social sign-in (Google/Apple) — enabled per-provider via services.* config.
    Route::get('/login/{provider}', [SocialAuthController::class, 'redirect'])->name('social.redirect')->whereIn('provider', ['google', 'apple'])->middleware('throttle:20,1');

    Route::get('/forgot-password', [PasswordResetController::class, 'showForgotForm'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])->name('password.email')->middleware('throttle:3,1');

    Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetForm'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->name('password.update');

    // Second sign-in step for accounts with authenticator-app 2FA enabled. The pending
    // user id lives only in the session until the code verifies - never authenticated early.
    Route::get('/two-factor', [TwoFactorController::class, 'showChallenge'])->name('two-factor.challenge');
    Route::post('/two-factor', [TwoFactorController::class, 'verifyChallenge'])->name('two-factor.verify')->middleware('throttle:10,1');
});

// Social callbacks serve both guests signing in and signed-in users linking a provider from Settings.
Route::get('/login/{provider}/callback', [SocialAuthController::class, 'callback'])->name('social.callback')->whereIn('provider', ['google', 'apple'])->middleware('throttle:20,1');
// Apple posts its callback (form_post) from appleid.apple.com, which cannot carry a CSRF token.
Route::post('/login/apple/callback', [SocialAuthController::class, 'appleFormPost'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('social.apple.form-post')->middleware('throttle:20,1');

// Authenticated Routes
Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Updated and new policies to acknowledge (RequirePolicyAcknowledgement sends people here).
    Route::get('/policies/acknowledge', [PolicyAcknowledgementController::class, 'show'])->name('policies.acknowledge');
    Route::post('/policies/acknowledge', [PolicyAcknowledgementController::class, 'store'])->name('policies.acknowledge.store')->middleware('throttle:20,1');

    // Authenticated Food Ordering & Checkout
    Route::post('/events/{event}/order', [OrderController::class, 'store'])->name('orders.store')->middleware('throttle:15,1');
    Route::get('/orders/retrieve', [OrderController::class, 'retrieve'])->name('orders.retrieve')->middleware('throttle:30,1');

    // Event Host Application & Approval Workflow
    Route::get('/host/apply', [HostApplicationController::class, 'showApplyForm'])->name('host.apply');
    Route::post('/host/apply', [HostApplicationController::class, 'submit'])->name('host.apply.submit')->middleware('throttle:5,1');
    Route::post('/host/identity-verification', [HostIdentityVerificationController::class, 'store'])->name('host.verification.store')->middleware('throttle:identity-verification');

    // Email verification
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])->name('verification.send')->middleware('throttle:3,1');

    // Context / Role switcher for dual-acting users
    Route::post('/context/switch', [RoleSwitchController::class, 'switchContext'])->name('context.switch');

    // Scoped Account Settings
    Route::get('/settings', [AccountSettingsController::class, 'show'])->name('settings.show');
    Route::post('/settings/profile', [AccountSettingsController::class, 'updateProfile'])->name('settings.profile');
    Route::post('/settings/password', [AccountSettingsController::class, 'updatePassword'])->name('settings.password');
    Route::post('/settings/currency', [AccountSettingsController::class, 'updateDisplayCurrency'])->name('settings.currency');
    Route::post('/settings/notifications', [AccountSettingsController::class, 'updateNotifications'])->name('settings.notifications')->middleware('throttle:30,1');
    Route::post('/settings/sessions/revoke-others', [AccountSettingsController::class, 'revokeOtherSessions'])->name('settings.sessions.revoke-others')->middleware('throttle:10,1');
    Route::post('/settings/deactivate', [AccountSettingsController::class, 'deactivateAccount'])->name('settings.deactivate')->middleware('throttle:5,1');
    Route::post('/settings/avatar', [AccountSettingsController::class, 'uploadAvatar'])->name('settings.avatar.upload')->middleware('throttle:10,1');
    Route::delete('/settings/avatar', [AccountSettingsController::class, 'removeAvatar'])->name('settings.avatar.remove')->middleware('throttle:10,1');
    Route::post('/settings/support', [AccountSettingsController::class, 'submitSupportRequest'])->name('settings.support')->middleware('throttle:10,1');
    Route::get('/settings/export', [AccountSettingsController::class, 'exportAccountData'])->name('settings.export')->middleware('throttle:10,1');
    Route::post('/settings/host/logo', [AccountSettingsController::class, 'uploadOrganizerLogo'])->name('settings.host.logo.upload')->middleware('throttle:10,1');
    Route::delete('/settings/host/logo', [AccountSettingsController::class, 'removeOrganizerLogo'])->name('settings.host.logo.remove')->middleware('throttle:10,1');
    Route::post('/settings/host/stripe/connect', [AccountSettingsController::class, 'connectStripe'])->name('settings.host.stripe.connect')->middleware('throttle:10,1');
    Route::get('/settings/host/stripe/return', [AccountSettingsController::class, 'returnFromStripe'])->name('settings.host.stripe.return')->middleware('throttle:20,1');
    Route::post('/settings/host/team', [OrganizerTeamController::class, 'store'])->name('settings.host.team.store')->middleware('throttle:20,1');
    Route::patch('/settings/host/team/{member}', [OrganizerTeamController::class, 'update'])->name('settings.host.team.update')->middleware('throttle:30,1');
    Route::delete('/settings/host/team/{member}', [OrganizerTeamController::class, 'destroy'])->name('settings.host.team.destroy')->middleware('throttle:20,1');
    // Settings → Developers: organizer REST API keys and outbound webhooks (owners only).
    Route::post('/settings/host/api-keys', [OrganizerIntegrationsController::class, 'storeKey'])->name('settings.host.api-keys.store')->middleware('throttle:10,1');
    Route::delete('/settings/host/api-keys/{key}', [OrganizerIntegrationsController::class, 'revokeKey'])->name('settings.host.api-keys.revoke')->middleware('throttle:20,1');
    Route::post('/settings/host/webhooks', [OrganizerIntegrationsController::class, 'storeWebhook'])->name('settings.host.webhooks.store')->middleware('throttle:10,1');
    Route::delete('/settings/host/webhooks/{webhook}', [OrganizerIntegrationsController::class, 'destroyWebhook'])->name('settings.host.webhooks.destroy')->middleware('throttle:20,1');
    Route::post('/settings/host/webhooks/{webhook}/ping', [OrganizerIntegrationsController::class, 'pingWebhook'])->name('settings.host.webhooks.ping')->middleware('throttle:10,1');
    Route::post('/settings/host', [AccountSettingsController::class, 'updateHostSettings'])->name('settings.host')->middleware('throttle:20,1');
    // Authenticator-app two-factor enrollment (Settings -> Security).
    Route::get('/settings/two-factor', [TwoFactorController::class, 'showSetup'])->name('two-factor.setup');
    Route::post('/settings/two-factor', [TwoFactorController::class, 'confirmSetup'])->name('two-factor.confirm')->middleware('throttle:10,1');
    Route::delete('/settings/two-factor', [TwoFactorController::class, 'disable'])->name('two-factor.disable')->middleware('throttle:10,1');
    Route::post('/settings/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->name('two-factor.recovery-codes')->middleware('throttle:5,1');
    // Linked sign-in methods (Settings -> Security).
    Route::get('/settings/sign-in-methods/{provider}/link', [SocialAuthController::class, 'link'])->name('settings.social.link')->whereIn('provider', ['google', 'apple'])->middleware('throttle:10,1');
    Route::delete('/settings/sign-in-methods/{provider}', [SocialAuthController::class, 'unlink'])->name('settings.social.unlink')->whereIn('provider', ['google', 'apple'])->middleware('throttle:10,1');

    // Event & Flyer Management
    Route::get('/events/create', [EventController::class, 'create'])->name('events.create')->middleware('account.type:event_host');
    // Guided simple-setup wizard for first-time hosts; posts to the same events.store endpoint.
    Route::get('/events/create/wizard', [EventWizardController::class, 'show'])->name('events.create.wizard')->middleware('account.type:event_host');
    Route::post('/events/create/wizard/progress', [EventWizardController::class, 'progress'])->name('events.create.wizard.progress')->middleware('account.type:event_host')->middleware('throttle:120,1');
    Route::post('/events/create/autosave', [EventController::class, 'autosave'])->name('events.create.autosave')->middleware('account.type:event_host')->middleware('throttle:30,1');
    // Jurisdiction-specific requirements: the live checklist, the full list and evidence for verification.
    Route::post('/events/requirements-preview', [EventRequirementsController::class, 'preview'])->name('events.requirements.preview')->middleware('account.type:event_host')->middleware('throttle:120,1');
    Route::get('/events/{id}/requirements', [EventRequirementsController::class, 'show'])->name('events.requirements')->middleware('tenant');
    Route::post('/events/{id}/requirements/evidence', [EventRequirementsController::class, 'submit'])->name('events.requirements.evidence')->middleware(['tenant', 'throttle:compliance-sensitive']);
    Route::delete('/compliance-evidence/{evidence}', [EventRequirementsController::class, 'withdraw'])->name('events.requirements.evidence.withdraw')->middleware('throttle:compliance-sensitive');
    Route::get('/compliance-evidence/{evidence}/document', [EventRequirementsController::class, 'document'])->name('events.requirements.document')->middleware('throttle:compliance-sensitive');
    Route::post('/events', [EventController::class, 'store'])->name('events.store')->middleware('account.type:event_host');
    Route::get('/events/{id}/edit', [EventController::class, 'edit'])->name('events.edit')->middleware('tenant');
    Route::get('/events/{id}/preview', [EventController::class, 'preview'])->name('events.preview')->middleware('tenant');
    Route::put('/events/{id}', [EventController::class, 'update'])->name('events.update')->middleware('tenant');
    Route::post('/events/{id}/flyer', [EventController::class, 'uploadFlyer'])->name('events.flyer.upload')->middleware('tenant');
    Route::delete('/events/{id}/flyer', [EventController::class, 'removeFlyer'])->name('events.flyer.remove')->middleware('tenant');
    Route::post('/events/{id}/photos', [EventPhotosController::class, 'store'])->name('events.photos.store')->middleware(['tenant', 'throttle:30,1']);
    Route::patch('/events/{id}/photos/{mediaId}', [EventPhotosController::class, 'update'])->name('events.photos.update')->middleware('tenant');
    Route::delete('/events/{id}/photos/{mediaId}', [EventPhotosController::class, 'destroy'])->name('events.photos.destroy')->middleware('tenant');
    Route::get('/events/{id}/review', [EventController::class, 'review'])->name('events.review')->middleware('tenant');
    Route::get('/events/{event}/certificate', [CertificateController::class, 'show'])->name('events.certificate');
    Route::post('/events/{id}/publish', [EventController::class, 'publish'])->name('events.publish')->middleware('tenant');
    Route::post('/events/{id}/unpublish', [EventController::class, 'unpublish'])->name('events.unpublish')->middleware('tenant');
    Route::post('/events/{id}/cancel', [EventController::class, 'cancel'])->name('events.cancel')->middleware(['tenant', 'throttle:10,1']);
    Route::post('/events/{id}/duplicate', [EventController::class, 'duplicate'])->name('events.duplicate')->middleware(['tenant', 'throttle:20,1']);
    Route::post('/events/{id}/toggle-ordering', [EventController::class, 'toggleOrdering'])->name('events.toggle-ordering')->middleware('tenant');

    // Recurring events: one schedule generates a draft per occurrence (see docs/advanced-features.md).
    Route::get('/event-series', [EventSeriesController::class, 'index'])->name('event-series.index');
    Route::post('/event-series', [EventSeriesController::class, 'store'])->name('event-series.store')->middleware('throttle:20,1');
    Route::get('/event-series/{series}', [EventSeriesController::class, 'show'])->name('event-series.show')->middleware('tenant:record');
    Route::post('/event-series/{series}/generate', [EventSeriesController::class, 'generate'])->name('event-series.generate')->middleware(['tenant:record', 'throttle:20,1']);
    Route::post('/event-series/{series}/status', [EventSeriesController::class, 'updateStatus'])->name('event-series.update-status')->middleware(['tenant:record', 'throttle:20,1']);

    // Event QR artwork (only for events the user manages)
    Route::get('/events/{id}/qr/{format}', [EventQrController::class, 'download'])->where('format', 'svg|png|poster')->name('events.qr.download')->middleware(['tenant', 'throttle:60,1']);
    Route::get('/events/{id}/qr/preview', [EventQrController::class, 'previewArtwork'])->name('events.qr.preview')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/events/{id}/qr/design', [EventQrController::class, 'redesign'])->name('events.qr.redesign')->middleware(['tenant', 'throttle:20,1']);
    Route::post('/events/{id}/qr/retry', [EventQrController::class, 'retry'])->name('events.qr.retry')->middleware(['tenant', 'throttle:20,1']);

    // Menu studio: Menu Builder, Package Builder and Attendee Preview (events the user manages)
    Route::get('/events/{id}/ticketing', [TicketingStudioController::class, 'show'])->name('events.ticketing')->middleware('tenant');
    Route::post('/events/{id}/ticketing/pricing/{tierId}', [TicketingStudioController::class, 'savePricing'])->name('events.ticketing.pricing')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/events/{id}/ticketing/codes', [TicketingStudioController::class, 'saveCode'])->name('events.ticketing.codes.store')->middleware(['tenant', 'throttle:60,1']);
    Route::put('/events/{id}/ticketing/codes/{codeId}', [TicketingStudioController::class, 'saveCode'])->name('events.ticketing.codes.update')->middleware(['tenant', 'throttle:60,1']);
    Route::delete('/events/{id}/ticketing/codes/{codeId}', [TicketingStudioController::class, 'deleteCode'])->name('events.ticketing.codes.destroy')->middleware('tenant');
    Route::post('/events/{id}/ticketing/promoters', [TicketingStudioController::class, 'saveAffiliate'])->name('events.ticketing.promoters.store')->middleware(['tenant', 'throttle:60,1']);
    Route::put('/events/{id}/ticketing/promoters/{affiliateId}', [TicketingStudioController::class, 'saveAffiliate'])->name('events.ticketing.promoters.update')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/events/{id}/ticketing/complimentary', [TicketingStudioController::class, 'issueComplimentary'])->name('events.ticketing.complimentary')->middleware(['tenant', 'throttle:30,1']);
    Route::post('/events/{id}/ticketing/waitlist/offer', [TicketingStudioController::class, 'offerWaitlist'])->name('events.ticketing.waitlist.offer')->middleware(['tenant', 'throttle:30,1']);
    Route::post('/events/{id}/ticketing/settings', [TicketingStudioController::class, 'saveSettings'])->name('events.ticketing.settings')->middleware('tenant');
    Route::get('/events/{id}/partners', [PartnersStudioController::class, 'show'])->name('events.partners')->middleware('tenant');
    Route::post('/events/{id}/partners/settings', [PartnersStudioController::class, 'saveSettings'])->name('events.partners.settings')->middleware('tenant');
    Route::post('/events/{id}/partners/offers', [PartnersStudioController::class, 'saveOffer'])->name('events.partners.offers.store')->middleware(['tenant', 'throttle:60,1']);
    Route::put('/events/{id}/partners/offers/{offerId}', [PartnersStudioController::class, 'saveOffer'])->name('events.partners.offers.update')->middleware(['tenant', 'throttle:60,1']);
    Route::delete('/events/{id}/partners/offers/{offerId}', [PartnersStudioController::class, 'deleteOffer'])->name('events.partners.offers.destroy')->middleware('tenant');
    Route::post('/events/{id}/partners/applications/{applicationId}/decision', [PartnersStudioController::class, 'decide'])->name('events.partners.applications.decide')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/events/{id}/partners/applications/{applicationId}/fee', [PartnersStudioController::class, 'feeStatus'])->name('events.partners.applications.fee')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/events/{id}/partners/applications/{applicationId}/contract', [PartnersStudioController::class, 'saveContract'])->name('events.partners.applications.contract')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/events/{id}/partners/applications/{applicationId}/payout', [PartnersStudioController::class, 'recordPayout'])->name('events.partners.applications.payout')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/events/{id}/partners/applications/{applicationId}/documents', [PartnersStudioController::class, 'addDocument'])->name('events.partners.applications.documents.store')->middleware(['tenant', 'throttle:30,1']);
    Route::delete('/events/{id}/partners/applications/{applicationId}/documents/{index}', [PartnersStudioController::class, 'removeDocument'])->whereNumber('index')->name('events.partners.applications.documents.destroy')->middleware(['tenant', 'throttle:30,1']);
    Route::get('/events/{id}/partners/applications/{applicationId}/documents/{index}/download', [PartnersStudioController::class, 'downloadDocument'])->whereNumber('index')->name('events.partners.applications.documents.download')->middleware('tenant');
    Route::post('/events/{id}/partners/applications/{applicationId}/sponsor', [PartnersStudioController::class, 'sponsorFromApplication'])->name('events.partners.applications.sponsor')->middleware('tenant');
    Route::post('/events/{id}/partners/packages', [PartnersStudioController::class, 'savePackage'])->name('events.partners.packages.store')->middleware('tenant');
    Route::put('/events/{id}/partners/packages/{packageId}', [PartnersStudioController::class, 'savePackage'])->name('events.partners.packages.update')->middleware('tenant');
    Route::delete('/events/{id}/partners/packages/{packageId}', [PartnersStudioController::class, 'deletePackage'])->name('events.partners.packages.destroy')->middleware('tenant');
    Route::post('/events/{id}/partners/sponsors', [PartnersStudioController::class, 'saveSponsor'])->name('events.partners.sponsors.store')->middleware(['tenant', 'throttle:30,1']);
    Route::put('/events/{id}/partners/sponsors/{sponsorId}', [PartnersStudioController::class, 'saveSponsor'])->name('events.partners.sponsors.update')->middleware(['tenant', 'throttle:30,1']);
    Route::delete('/events/{id}/partners/sponsors/{sponsorId}', [PartnersStudioController::class, 'deleteSponsor'])->name('events.partners.sponsors.destroy')->middleware('tenant');
    Route::get('/events/{id}/vendors/apply', [VendorApplicationController::class, 'create'])->name('vendors.apply');
    Route::post('/events/{id}/vendors/apply', [VendorApplicationController::class, 'store'])->name('vendors.apply.store')->middleware('throttle:10,1');
    Route::get('/vendor-applications', [VendorApplicationController::class, 'mine'])->name('vendors.mine');
    Route::post('/vendor-applications/{applicationId}/withdraw', [VendorApplicationController::class, 'withdraw'])->name('vendors.withdraw');
    Route::get('/events/{id}/venue-designer', [VenueDesignerController::class, 'show'])->name('events.venue-designer')->middleware('tenant');
    Route::post('/events/{id}/venue-designer', [VenueDesignerController::class, 'save'])->name('events.venue-designer.save')->middleware(['tenant', 'throttle:30,1']);
    Route::get('/events/{id}/schedule-studio', [ScheduleStudioController::class, 'show'])->name('events.schedule-studio')->middleware('tenant');
    Route::post('/events/{id}/schedule-studio/activities', [ScheduleStudioController::class, 'saveActivity'])->name('events.schedule-studio.activities.store')->middleware(['tenant', 'throttle:60,1']);
    Route::put('/events/{id}/schedule-studio/activities/{activityId}', [ScheduleStudioController::class, 'saveActivity'])->name('events.schedule-studio.activities.update')->middleware(['tenant', 'throttle:60,1']);
    Route::delete('/events/{id}/schedule-studio/activities/{activityId}', [ScheduleStudioController::class, 'deleteActivity'])->name('events.schedule-studio.activities.destroy')->middleware('tenant');
    Route::post('/events/{id}/schedule-studio/performers', [ScheduleStudioController::class, 'savePerformer'])->name('events.schedule-studio.performers.store')->middleware(['tenant', 'throttle:30,1']);
    Route::put('/events/{id}/schedule-studio/performers/{performerId}', [ScheduleStudioController::class, 'savePerformer'])->name('events.schedule-studio.performers.update')->middleware(['tenant', 'throttle:30,1']);
    Route::delete('/events/{id}/schedule-studio/performers/{performerId}', [ScheduleStudioController::class, 'deletePerformer'])->name('events.schedule-studio.performers.destroy')->middleware('tenant');
    Route::post('/events/{id}/schedule-studio/stages', [ScheduleStudioController::class, 'saveStage'])->name('events.schedule-studio.stages.store')->middleware(['tenant', 'throttle:60,1']);
    Route::put('/events/{id}/schedule-studio/stages/{stageId}', [ScheduleStudioController::class, 'saveStage'])->name('events.schedule-studio.stages.update')->middleware(['tenant', 'throttle:60,1']);
    Route::delete('/events/{id}/schedule-studio/stages/{stageId}', [ScheduleStudioController::class, 'deleteStage'])->name('events.schedule-studio.stages.destroy')->middleware('tenant');
    Route::get('/events/{id}/menu-studio', [MenuStudioController::class, 'show'])->name('events.menu-studio')->middleware('tenant');
    Route::post('/events/{id}/menu-studio/items', [MenuStudioController::class, 'storeItem'])->name('events.menu-studio.items.store')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/events/{id}/menu-studio/packages', [MenuStudioController::class, 'storePackage'])->name('events.menu-studio.packages.store')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/events/{id}/menu-studio/order', [MenuStudioController::class, 'reorder'])->name('events.menu-studio.order')->middleware(['tenant', 'throttle:120,1']);
    Route::put('/events/{id}/menu-studio/{itemId}', [MenuStudioController::class, 'update'])->name('events.menu-studio.update')->middleware(['tenant', 'throttle:60,1']);
    Route::delete('/events/{id}/menu-studio/{itemId}', [MenuStudioController::class, 'destroy'])->name('events.menu-studio.destroy')->middleware('tenant');
    // Venue address lookup through the configured mapping service
    Route::post('/events/location-lookup', [EventLocationController::class, 'lookup'])->name('events.location-lookup')->middleware('account.type:event_host')->middleware('throttle:30,1');

    // Event Menu Management (Event Owners)
    Route::post('/events/{eventSlug}/menu', [MenuController::class, 'store'])->name('events.menu.store')->middleware(['tenant', 'throttle:30,1']);
    Route::put('/events/{eventSlug}/menu/{itemId}', [MenuController::class, 'update'])->name('events.menu.update')->middleware('tenant');
    Route::delete('/events/{eventSlug}/menu/{itemId}', [MenuController::class, 'destroy'])->name('events.menu.destroy')->middleware('tenant');

    // Staff Claim Codes (Account Holder Self-Service)
    Route::post('/staff-codes/generate', [StaffAssignmentController::class, 'generateClaimCode'])->name('staff-codes.generate')->middleware('throttle:10,1');
    Route::post('/staff-codes/{id}/revoke', [StaffAssignmentController::class, 'revokeClaimCode'])->name('staff-codes.revoke');

    // Staff Assignment Offers (Recipient Response)
    Route::post('/staff-assignments/{id}/accept', [StaffAssignmentController::class, 'acceptAssignment'])->name('staff-assignments.accept');
    Route::post('/staff-assignments/{id}/decline', [StaffAssignmentController::class, 'declineAssignment'])->name('staff-assignments.decline');

    // Event Host Staff Management & Code Validation
    Route::get('/host/events/{event}/staff', [StaffAssignmentController::class, 'showEventStaff'])->name('host.events.staff')->middleware('tenant');
    Route::post('/host/events/{event}/staff/verify-code', [StaffAssignmentController::class, 'verifyClaimCode'])->name('host.events.staff.verify-code')->middleware(['tenant', 'throttle:20,1']);
    Route::post('/host/events/{event}/staff/assign', [StaffAssignmentController::class, 'assignStaff'])->name('host.events.staff.assign')->middleware('tenant');
    Route::post('/host/events/{event}/staff/{assignment}/revoke', [StaffAssignmentController::class, 'revokeAssignment'])->name('host.events.staff.revoke')->middleware('tenant');

    // 1. Attendee Dashboard & Orders Wallet
    Route::get('/attendee/dashboard', [AttendeeDashboardController::class, 'index'])->name('attendee.dashboard');
    Route::post('/attendee/orders/{orderId}/cancellation-requests', [AttendeeDashboardController::class, 'requestCancellation'])->name('attendee.cancellations.store')->middleware('throttle:10,1');
    Route::post('/attendee/retrieve-ticket', [AttendeeDashboardController::class, 'retrieveTicket'])->name('attendee.retrieve-ticket')->middleware('throttle:15,1');

    // Saved events (attendee bookmarks)
    Route::get('/saved', [SavedEventsController::class, 'index'])->name('saved.index');
    Route::post('/events/{event}/save', [SavedEventsController::class, 'toggle'])->name('events.save.toggle')->middleware('throttle:60,1');
    Route::post('/organizers/{organizer}/follow', [OrganizerFollowController::class, 'toggle'])->name('organizers.follow.toggle')->middleware('throttle:30,1');

    // Loyalty rewards (attendee wallet) and host reward campaigns
    Route::get('/rewards', [AttendeeDashboardController::class, 'rewards'])->name('attendee.rewards');
    Route::post('/rewards/redeem/{rewardId}', [RewardsController::class, 'redeem'])->name('attendee.rewards.redeem')->middleware('throttle:20,1');
    Route::get('/host/reward-campaigns', [HostDashboardController::class, 'rewardCampaigns'])->name('host.reward-campaigns')->middleware('account.type:event_host');
    Route::post('/host/reward-campaigns', [RewardsController::class, 'storeCampaign'])->name('host.reward-campaigns.store')->middleware('account.type:event_host')->middleware('throttle:30,1');
    Route::patch('/host/reward-campaigns/{campaignId}', [RewardsController::class, 'updateCampaign'])->name('host.reward-campaigns.update')->middleware('throttle:60,1');

    // 2. Event Host Command Center
    Route::get('/host/dashboard', [HostDashboardController::class, 'index'])->name('host.dashboard')->middleware('account.type:event_host');
    Route::get('/host/ai-copilot', [AICoPilotController::class, 'page'])->name('host.ai-copilot');
    Route::get('/host/live', [HostDashboardController::class, 'liveDashboard'])->name('host.live')->middleware('account.type:event_host');
    Route::get('/host/live/staff', [HostDashboardController::class, 'staffPerformance'])->name('host.live.staff')->middleware('account.type:event_host');
    Route::get('/host/settlements', [HostDashboardController::class, 'settlements'])->name('host.settlements')->middleware('account.type:event_host');
    Route::get('/host/tax-summary', [HostTaxSummaryController::class, 'index'])->name('host.tax-summary')->middleware('account.type:event_host');
    Route::get('/host/tax-summary/export', [HostTaxSummaryController::class, 'export'])->name('host.tax-summary.export')->middleware('account.type:event_host')->middleware('throttle:20,1');
    // Analytics chart data (JSON) + CSV export (?format=csv) for the dashboard charts.
    Route::get('/host/dashboard/chart-data', [HostDashboardController::class, 'chartData'])->name('host.dashboard.chart-data')->middleware('account.type:event_host');
    // GDPR attendee data export page; downloads go through the rate-limited API endpoint.
    Route::get('/host/events/{event}/attendees', [HostAttendeesController::class, 'index'])->name('host.events.attendees')->middleware('tenant');
    Route::get('/host/events/{event}/attendees/export', [HostDashboardController::class, 'attendeeExport'])->name('host.events.attendees.export')->middleware('account.type:event_host')->middleware('tenant');
    // Audience Intelligence: aggregate customer analytics for the host's organizers.
    Route::get('/host/audience', [HostAudienceController::class, 'index'])->name('host.audience')->middleware('account.type:event_host');
    Route::get('/host/audience/customers/{user}', [HostAudienceController::class, 'customer'])->name('host.audience.customer')->middleware('account.type:event_host');
    // Event Emergency Command Center.
    Route::get('/host/events/{event}/emergency', [HostEmergencyController::class, 'index'])->name('host.events.emergency')->middleware('tenant');
    Route::post('/host/events/{event}/emergency/profile', [HostEmergencyController::class, 'saveProfile'])->name('host.events.emergency.profile')->middleware(['tenant', 'throttle:30,1']);
    Route::post('/host/events/{event}/emergency/announce', [HostEmergencyController::class, 'announce'])->name('host.events.emergency.announce')->middleware(['tenant', 'throttle:20,1']);
    Route::post('/host/events/{event}/emergency/incidents', [HostEmergencyController::class, 'storeIncident'])->name('host.events.emergency.incidents.store')->middleware(['tenant', 'throttle:30,1']);
    Route::post('/host/events/{event}/emergency/incidents/{incident}/resolve', [HostEmergencyController::class, 'resolveIncident'])->name('host.events.emergency.incidents.resolve')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/host/events/{event}/emergency/lost-found', [HostEmergencyController::class, 'storeLostFound'])->name('host.events.emergency.lost-found.store')->middleware(['tenant', 'throttle:30,1']);
    Route::post('/host/events/{event}/emergency/lost-found/{item}', [HostEmergencyController::class, 'updateLostFound'])->name('host.events.emergency.lost-found.update')->middleware(['tenant', 'throttle:60,1']);
    // Ingredient inventory, recipes, stock movements and food-demand forecast.
    Route::get('/host/events/{event}/inventory', [HostInventoryController::class, 'index'])->name('host.events.inventory')->middleware('tenant');
    Route::post('/host/events/{event}/inventory/ingredients', [HostInventoryController::class, 'storeIngredient'])->name('host.events.inventory.ingredients.store')->middleware(['tenant', 'throttle:30,1']);
    Route::post('/host/events/{event}/inventory/ingredients/{ingredient}/movement', [HostInventoryController::class, 'recordMovement'])->name('host.events.inventory.movement')->middleware(['tenant', 'throttle:60,1']);
    Route::post('/host/events/{event}/inventory/recipes', [HostInventoryController::class, 'storeRecipe'])->name('host.events.inventory.recipes.store')->middleware(['tenant', 'throttle:30,1']);
    Route::delete('/host/events/{event}/inventory/recipes/{recipe}', [HostInventoryController::class, 'deleteRecipe'])->name('host.events.inventory.recipes.delete')->middleware(['tenant', 'throttle:30,1']);
    // Event Communication Center: Live Event Feed + host-to-attendee announcements.
    Route::get('/host/events/{event}/communication', [HostCommunicationController::class, 'index'])->name('host.events.communication')->middleware('tenant');
    Route::post('/host/events/{event}/communication/publish', [HostCommunicationController::class, 'publish'])->name('host.events.communication.publish')->middleware(['tenant', 'throttle:30,1']);
    Route::post('/host/events/{event}/communication/announce', [HostCommunicationController::class, 'announce'])->name('host.events.communication.announce')->middleware(['tenant', 'throttle:10,1']);
    Route::delete('/host/events/{event}/communication/posts/{post}', [HostCommunicationController::class, 'removePost'])->name('host.events.communication.posts.delete')->middleware(['tenant', 'throttle:30,1']);
    Route::post('/host/events/{event}/communication/inquiries/{inquiry}/reply', [HostCommunicationController::class, 'replyInquiry'])->name('host.events.communication.inquiries.reply')->middleware(['tenant', 'throttle:20,1']);
    Route::post('/host/events/{event}/communication/inquiries/{inquiry}/status', [HostCommunicationController::class, 'updateInquiryStatus'])->name('host.events.communication.inquiries.status')->middleware(['tenant', 'throttle:30,1']);
    // Event Insights: plain-language explanations of sales, food, finances and operations.
    Route::get('/host/events/{event}/insights', [HostInsightsController::class, 'index'])->name('host.events.insights')->middleware('tenant');
    // Event translations for the languages declared on the event.
    Route::get('/host/events/{event}/translations', [HostTranslationsController::class, 'edit'])->name('host.events.translations')->middleware('tenant');
    Route::post('/host/events/{event}/translations', [HostTranslationsController::class, 'save'])->name('host.events.translations.save')->middleware(['tenant', 'throttle:30,1']);
    // Business Suite: portfolio-level business management for professional organizers.
    Route::get('/host/business', [HostBusinessController::class, 'index'])->name('host.business');
    // Membership / season / multi-event passes: host products, issuance and revocation.
    Route::get('/host/passes', [HostPassController::class, 'index'])->name('host.passes');
    Route::post('/host/passes/products', [HostPassController::class, 'storeProduct'])->name('host.passes.products.store')->middleware('throttle:30,1');
    Route::post('/host/passes/products/{product}/toggle', [HostPassController::class, 'toggleProduct'])->name('host.passes.products.toggle')->middleware(['tenant:record', 'throttle:60,1']);
    Route::post('/host/passes/products/{product}/issue', [HostPassController::class, 'issue'])->name('host.passes.issue')->middleware(['tenant:record', 'throttle:30,1']);
    Route::post('/host/passes/purchases/{purchase}/revoke', [HostPassController::class, 'revoke'])->name('host.passes.revoke')->middleware(['tenant:record', 'throttle:60,1']);
    // Customer pass credential page.
    Route::get('/passes/{purchase}', [EventPassController::class, 'show'])->name('passes.show');
    // Any signed-in attendee/staff acknowledges an announcement; assigned staff can report incidents.
    Route::post('/events/{event}/emergency/ack/{announcement}', [HostEmergencyController::class, 'acknowledge'])->name('events.emergency.ack')->middleware('throttle:60,1');
    Route::post('/events/{event}/emergency/report', [HostEmergencyController::class, 'reportIncident'])->name('events.emergency.report')->middleware('throttle:30,1');
    Route::get('/host/events/{event}/table-cards', [QuickOrderController::class, 'tableCards'])->name('host.events.table-cards')->middleware(['tenant', 'throttle:20,1']);
    Route::get('/host/events/{event}/badges', [NameBadgeController::class, 'hostSheet'])->name('host.events.badges')->middleware(['tenant', 'throttle:20,1']);
    Route::get('/host/events/{event}/reviews', [EventReviewController::class, 'hostIndex'])->name('host.events.reviews')->middleware('tenant');
    Route::post('/host/events/{event}/reviews/{review}/toggle', [EventReviewController::class, 'hostToggle'])->name('host.events.reviews.toggle')->middleware(['tenant', 'throttle:30,1']);
    // Per-event finances: profitability plan, expenses and P&L.
    Route::get('/host/events/{event}/finances', [HostEventFinancesController::class, 'index'])->name('host.events.finances')->middleware('tenant');
    Route::post('/host/events/{event}/finances/plan', [HostEventFinancesController::class, 'savePlan'])->name('host.events.finances.plan')->middleware(['tenant', 'throttle:30,1']);
    Route::post('/host/events/{event}/finances/expenses', [HostEventFinancesController::class, 'storeExpense'])->name('host.events.finances.expenses.store')->middleware(['tenant', 'throttle:60,1']);
    Route::delete('/host/events/{event}/finances/expenses/{expense}', [HostEventFinancesController::class, 'destroyExpense'])->name('host.events.finances.expenses.destroy')->middleware(['tenant', 'throttle:60,1']);
    Route::get('/host/events/{event}/finances/export', [HostEventFinancesController::class, 'export'])->name('host.events.finances.export')->middleware('tenant');
    Route::get('/host/compliance', [HostComplianceController::class, 'index'])->name('host.compliance');
    Route::post('/events/{event}/safety-report', [SafetyReportController::class, 'store'])->name('events.safety-report')->middleware('throttle:5,10');
    Route::post('/host/compliance/policies', [HostComplianceController::class, 'acceptPolicies'])->name('host.compliance.policies')->middleware('throttle:20,1');
    Route::post('/host/cancellation-requests/{cancellationId}/review', [HostDashboardController::class, 'reviewCancellationRequest'])->name('host.cancellations.review')->middleware(['tenant:record', 'throttle:30,1']);
    Route::post('/host/cancellation-requests/{cancellationId}/refund', [HostDashboardController::class, 'recordCancellationRefund'])->name('host.cancellations.refund')->middleware(['tenant:record', 'throttle:10,1']);

    // Customer refund requests: organizer approve/deny review.
    Route::post('/host/refund-requests/{refundRequest}/review', [RefundRequestController::class, 'review'])->name('host.refund-requests.review')->middleware(['tenant:record', 'throttle:20,1']);

    // Embeddable event widgets: configure, embed snippet, analytics, host calendar file.
    Route::get('/host/events/{event}/widget', [WidgetController::class, 'manage'])->name('host.events.widget')->middleware('tenant');
    Route::post('/host/events/{event}/widget', [WidgetController::class, 'save'])->name('host.events.widget.save')->middleware(['tenant', 'throttle:30,1']);
    Route::get('/host/events/{event}/widget/analytics', [WidgetController::class, 'analytics'])->name('host.events.widget.analytics')->middleware('tenant');
    Route::get('/host/events/{event}/widget/calendar.ics', [WidgetController::class, 'calendar'])->name('host.events.widget.calendar')->middleware('tenant');

    // 3. Delegated Administrator Operations Desk (System Administrators also pass this gate)
    Route::middleware([EnsureAccountType::class.':admin', 'two-factor.enrolled'])->group(function () {
        Route::get('/admin/dashboard', [AdminDashboardController::class, 'index'])->name('admin.dashboard');
        Route::get('/admin/host-applications', [HostApplicationController::class, 'indexAdmin'])->name('admin.host-applications');
        Route::post('/admin/host-applications/{id}/approve', [HostApplicationController::class, 'approve'])->name('admin.host-applications.approve');
        Route::post('/admin/host-applications/{id}/reject', [HostApplicationController::class, 'reject'])->name('admin.host-applications.reject');
        Route::post('/admin/host-verifications/{verification}/status', [HostIdentityVerificationController::class, 'updateStatus'])->name('admin.host-verification.status')->middleware('throttle:identity-verification');
        Route::get('/admin/host-verifications/{verification}/document', [HostIdentityVerificationController::class, 'viewDocument'])->name('admin.host-verification.document')->middleware('throttle:identity-verification');
    });

    // 4. System Administrator Root Governance
    Route::get('/system-admin/dashboard', [SystemAdminDashboardController::class, 'index'])
        ->middleware([EnsureAccountType::class.':system_admin', 'two-factor.enrolled'])
        ->name('system-admin.dashboard');

    // Event-Worker Scoped Terminals (Payment Clerk, Ticket Checker, Food Station Worker, Supervisor)
    Route::prefix('worker/events/{event}')
        ->middleware(['auth', 'worker.active'])
        ->group(function () {
            Route::get('/terminal', [WorkerTerminalController::class, 'index'])->name('worker.terminal');
            // Gate throughput needs headroom: scanners legitimately run several checks per second
            // at peak entry; the cap still bounds scripted abuse.
            Route::post('/scan', [WorkerTerminalController::class, 'scanTicket'])
                ->name('worker.scan')
                ->middleware('throttle:120,1', 'worker.permission:scan_qr_tickets');
            Route::post('/cash', [WorkerTerminalController::class, 'recordCash'])
                ->name('worker.cash')
                ->middleware('throttle:60,1', 'worker.permission:record_cash_received');
            // Walk-up Box Office / Kitchen POS: sell at the desk and take cash in one audited step.
            Route::post('/walk-up', [WorkerTerminalController::class, 'walkUpSale'])
                ->name('worker.walk-up')
                ->middleware('throttle:60,1', 'worker.permission:record_cash_received');
            // Self check-in kiosk: guests scan in through worker.scan above, then their badge prints.
            Route::get('/kiosk', [WorkerKioskController::class, 'show'])->name('worker.kiosk')->middleware('worker.permission:scan_qr_tickets');
            Route::get('/kiosk/badge/{orderNumber}', [WorkerKioskController::class, 'badge'])->name('worker.kiosk.badge')
                ->middleware('throttle:60,1', 'worker.permission:scan_qr_tickets');
            Route::get('/stats', [WorkerTerminalController::class, 'stats'])->name('worker.stats')->middleware('throttle:60,1');
            Route::get('/payments', [WorkerTerminalController::class, 'pendingPayments'])->name('worker.payments')->middleware('throttle:60,1');
            Route::post('/lookup', [WorkerTerminalController::class, 'lookupOrder'])
                ->name('worker.lookup')
                ->middleware('throttle:60,1', 'worker.permission:view_assigned_food_items');
            Route::get('/food-queue', [WorkerTerminalController::class, 'foodQueue'])
                ->name('worker.food-queue')
                ->middleware('throttle:60,1', 'worker.permission:view_assigned_food_items');
            Route::post('/collect', [WorkerTerminalController::class, 'collectFood'])
                ->name('worker.collect')
                ->middleware('throttle:60,1', 'worker.permission:mark_quantities_collected');
        });
});

// Single-Page App JSON API (cookie session + XSRF token, served same-origin through the Vite proxy)
Route::prefix('api/v1')->group(function () {
    Route::get('/session', [SessionController::class, 'show'])->name('api.session.show');
    Route::post('/session', [SessionController::class, 'store'])->name('api.session.store')->middleware('throttle:login');
    Route::post('/register', [SessionController::class, 'register'])->name('api.register')->middleware('throttle:10,1');
    Route::get('/events', [CatalogController::class, 'events'])->name('api.events.index');
    Route::get('/locations', [LocationCatalogController::class, 'index'])->name('api.locations.index');
    Route::get('/cultural-catalog', [CulturalCatalogController::class, 'index'])->name('api.cultural-catalog.index');

    // Uploaded images: public for published events, otherwise only for accounts that manage the event
    Route::get('/media/events/{eventId}/flyer', [MediaController::class, 'flyer'])->name('api.media.flyer');
    // Labelled artwork drawn from a published event's own details, for events with no flyer (never stock photography).
    Route::get('/media/library/{photoId}', [MediaController::class, 'libraryPhoto'])->name('api.media.library-photo')->middleware('throttle:600,1');
    Route::get('/media/events/{id}/artwork.svg', [EventController::class, 'generatedFlyer'])->name('api.media.event-artwork')->middleware('throttle:240,1');
    Route::get('/media/menu/{itemId}/photo', [MediaController::class, 'menuPhoto'])->name('api.media.menu-photo');
    Route::get('/media/event-media/{mediaId}', [MediaController::class, 'eventMedia'])->name('api.media.event-media');
    Route::get('/media/performers/{performerId}/photo', [MediaController::class, 'performerPhoto'])->name('api.media.performer-photo');
    Route::get('/media/sponsors/{sponsorId}/logo', [MediaController::class, 'sponsorLogo'])->name('api.media.sponsor-logo');

    Route::middleware(['auth', 'active'])->group(function () {
        Route::middleware(['two-factor.enrolled', 'throttle:60,1'])->group(function () {
            Route::post('/admin/cultural-catalog/{type}', [AdminCulturalCatalogController::class, 'store'])->name('api.admin.cultural-catalog.store');
            Route::put('/admin/cultural-catalog/{type}/{id}', [AdminCulturalCatalogController::class, 'update'])->name('api.admin.cultural-catalog.update');
            Route::delete('/admin/cultural-catalog/{type}/{id}', [AdminCulturalCatalogController::class, 'deactivate'])->name('api.admin.cultural-catalog.deactivate');
        });
        Route::delete('/session', [SessionController::class, 'destroy'])->name('api.session.destroy');
        Route::put('/profile', [SessionController::class, 'updateProfile'])->name('api.profile.update');
        Route::put('/profile/password', [SessionController::class, 'updatePassword'])->name('api.profile.password')->middleware('throttle:10,1');
        Route::get('/notifications', [SessionController::class, 'notifications'])->name('api.notifications.index');
        Route::post('/notifications/read-all', [SessionController::class, 'markAllNotificationsRead'])->name('api.notifications.read-all');
        Route::post('/notifications/{id}/read', [SessionController::class, 'markNotificationRead'])->name('api.notifications.read');
        Route::post('/events/{eventSlug}/orders', [CatalogController::class, 'placeOrder'])->name('api.orders.store')->middleware('throttle:15,1');
        Route::get('/orders', [CatalogController::class, 'myOrders'])->name('api.orders.index');
        Route::post('/orders/{orderId}/cancellation-requests', [CatalogController::class, 'requestCancellation'])->name('api.orders.cancellations.store')->middleware('throttle:10,1');

        // Food commerce: pickup slot availability, order status polling and pre-cutoff modifications
        Route::get('/events/{event}/pickup-windows', [PickupWindowController::class, 'index'])->name('api.pickup-windows.index');
        Route::get('/orders/{order}/status', [OrderStatusController::class, 'show'])->name('api.orders.status');
        Route::get('/orders/{order}/stream', [OrderStatusController::class, 'stream'])->name('api.orders.stream')->middleware('throttle:120,1');
        Route::patch('/orders/{order}', [OrderStatusController::class, 'modify'])->name('api.orders.modify')->middleware('throttle:30,1');

        // Loyalty rewards: points, catalog, redemption (caller's own data only)
        Route::get('/rewards/points', [RewardsController::class, 'points'])->name('api.rewards.points');
        Route::get('/rewards/catalog', [RewardsController::class, 'catalog'])->name('api.rewards.catalog');
        Route::get('/rewards/redemptions', [RewardsController::class, 'redemptions'])->name('api.rewards.redemptions');
        Route::post('/rewards/redeem/{rewardId}', [RewardsController::class, 'redeem'])->name('api.rewards.redeem')->middleware('throttle:20,1');

        // Referrals: code + dashboard
        Route::get('/referrals', [ReferralController::class, 'dashboard'])->name('api.referrals.dashboard');
        Route::get('/referrals/code', [ReferralController::class, 'code'])->name('api.referrals.code');

        // Host verification & event-day scanner; access is checked per order against its organizer/event
        Route::get('/operations/orders', [OrderOperationsController::class, 'index'])->name('api.operations.orders');
        Route::post('/operations/lookup', [OrderOperationsController::class, 'lookup'])->name('api.operations.lookup')->middleware('throttle:60,1');
        Route::post('/operations/orders/{orderId}/payment', [OrderOperationsController::class, 'updatePayment'])->name('api.operations.payment')->middleware('tenant:order');
        Route::post('/operations/orders/{orderId}/fulfillment', [OrderOperationsController::class, 'updateFulfillment'])->name('api.operations.fulfillment')->middleware('tenant:order');
        Route::post('/operations/orders/{orderId}/items/{itemId}/handover', [OrderOperationsController::class, 'handover'])->name('api.operations.handover')->middleware('tenant:order');
        Route::post('/operations/orders/{orderId}/close', [OrderOperationsController::class, 'close'])->name('api.operations.close')->middleware('tenant:order');
        Route::post('/operations/orders/{orderId}/refund', [OrderOperationsController::class, 'refund'])->name('api.operations.refund')->middleware('tenant:order');
        Route::get('/operations/cancellation-requests', [OrderOperationsController::class, 'cancellationRequests'])->name('api.operations.cancellations.index');
        Route::post('/operations/cancellation-requests/{cancellationId}/review', [OrderOperationsController::class, 'reviewCancellation'])->name('api.operations.cancellations.review')->middleware(['tenant:record', 'throttle:30,1']);
        Route::get('/operations/cash', [OrderOperationsController::class, 'cashLedger'])->name('api.operations.cash.index');
        Route::post('/operations/cash', [OrderOperationsController::class, 'recordCash'])->name('api.operations.cash.store')->middleware('throttle:60,1');
        Route::post('/operations/cash/{receiptId}/reverse', [OrderOperationsController::class, 'reverseCash'])->name('api.operations.cash.reverse')->middleware('tenant:record');
        Route::get('/operations/notifications', [OrderOperationsController::class, 'notifications'])->name('api.operations.notifications');
        Route::post('/operations/notifications/{logId}/retry', [OrderOperationsController::class, 'retryNotification'])->name('api.operations.notifications.retry')->middleware(['tenant:record', 'throttle:30,1']);
        Route::post('/operations/events/{eventId}/reminders', [OrderOperationsController::class, 'sendReminders'])->name('api.operations.reminders')->middleware(['tenant', 'throttle:5,1']);

        // Offline gate scanning: signed manifest download, provisional-scan sync, queue status.
        // worker.active resolves the event from the {event} binding (download) or the event_id
        // payload field (sync); worker.permission enforces scan_qr_tickets for staff roles.
        Route::get('/events/{event}/offline-data', [OfflineDataController::class, 'data'])
            ->name('api.offline.data')
            ->middleware(['tenant', 'worker.active', 'worker.permission:scan_qr_tickets', 'throttle:30,1']);
        Route::post('/offline/sync', [OfflineSyncController::class, 'sync'])
            ->name('api.offline.sync')
            ->middleware(['worker.active', 'worker.permission:scan_qr_tickets', 'throttle:60,1']);
        Route::get('/offline/status', [OfflineSyncController::class, 'status'])
            ->name('api.offline.status')
            ->middleware('throttle:60,1');

        // Event Host editing of their own events and menus (organizer owners only; checked per event)
        Route::get('/host/dashboard', [HostDashboardController::class, 'index'])->name('api.host.dashboard')->middleware('account.type:event_host');
        Route::get('/host/compliance', [HostComplianceController::class, 'index'])->name('api.host.compliance');
        Route::post('/host/location-lookup', [EventLocationController::class, 'lookup'])->name('api.host.location-lookup')->middleware('account.type:event_host')->middleware('throttle:30,1');
        Route::get('/host/events', [HostEventsController::class, 'index'])->name('api.host.events');
        Route::post('/host/events', [HostEventsController::class, 'store'])->name('api.host.events.store')->middleware('throttle:30,1');
        Route::patch('/host/events/{eventId}', [HostEventsController::class, 'update'])->name('api.host.events.update')->middleware(['tenant', 'throttle:120,1']);
        Route::post('/host/events/{eventId}/status', [HostEventsController::class, 'setStatus'])->name('api.host.events.status')->middleware('tenant');
        Route::post('/host/events/{eventId}/menu', [HostEventsController::class, 'storeMenuItem'])->name('api.host.menu.store')->middleware('tenant');
        Route::put('/host/events/{eventId}/menu/{itemId}', [HostEventsController::class, 'updateMenuItem'])->name('api.host.menu.update')->middleware('tenant');
        Route::delete('/host/events/{eventId}/menu/{itemId}', [HostEventsController::class, 'destroyMenuItem'])->name('api.host.menu.destroy')->middleware('tenant');
        Route::post('/host/events/{eventId}/flyer', [HostEventsController::class, 'uploadFlyer'])->name('api.host.flyer.store')->middleware(['tenant', 'throttle:20,1']);
        Route::delete('/host/events/{eventId}/flyer', [HostEventsController::class, 'removeFlyer'])->name('api.host.flyer.destroy')->middleware('tenant');
        Route::post('/host/events/{eventId}/media', [HostEventsController::class, 'uploadEventMedia'])->name('api.host.event-media.store')->middleware(['tenant', 'throttle:30,1']);
        Route::delete('/host/events/{eventId}/media/{mediaId}', [HostEventsController::class, 'removeEventMedia'])->name('api.host.event-media.destroy')->middleware('tenant');
        Route::post('/host/events/{eventId}/menu/{itemId}/photo', [HostEventsController::class, 'uploadMenuPhoto'])->name('api.host.menu.photo')->middleware(['tenant', 'throttle:30,1']);

        // Event reports and analytics
        Route::get('/host/events/{eventId}/reports/financial', [EventReportsController::class, 'financialReport'])->name('api.host.events.reports.financial')->middleware('tenant');
        Route::get('/host/events/{eventId}/reports/check-in', [EventReportsController::class, 'checkInReport'])->name('api.host.events.reports.check-in')->middleware('tenant');
        Route::get('/host/events/{eventId}/reports/fulfillment', [EventReportsController::class, 'fulfillmentReport'])->name('api.host.events.reports.fulfillment')->middleware('tenant');

        // Live Event Command Center (Phase 2): real-time dashboard, staff performance, analytics, alerts, export
        Route::get('/host/live/overview', [LiveDashboardController::class, 'overview'])->name('api.host.live.overview')->middleware('account.type:event_host');
        Route::get('/host/live/alerts', [LiveDashboardController::class, 'alerts'])->name('api.host.live.alerts')->middleware('account.type:event_host');
        Route::get('/host/live/events/{eventId}', [LiveDashboardController::class, 'snapshot'])->name('api.host.live.snapshot')->middleware('tenant');
        Route::get('/host/live/events/{eventId}/staff', [LiveDashboardController::class, 'staff'])->name('api.host.live.staff')->middleware('tenant');
        Route::get('/host/live/events/{eventId}/analytics', [LiveDashboardController::class, 'analytics'])->name('api.host.live.analytics')->middleware('tenant');
        Route::get('/host/live/events/{eventId}/export', [LiveDashboardController::class, 'export'])->name('api.host.live.export')->middleware('tenant');

        // GDPR attendee/customer data export (csv, json, pdf) — ownership checked per event; rate-limited
        Route::get('/host/events/{eventId}/attendees/export', [AttendeeExportController::class, 'export'])->name('api.host.events.attendees.export')->middleware(['tenant', 'throttle:10,1']);
        Route::post('/host/live/events/{eventId}/staff/activity', [LiveDashboardController::class, 'logActivity'])->name('api.host.live.staff.activity')->middleware(['tenant', 'throttle:120,1']);

        // Host reward campaigns & catalog management (hosts only; checked per campaign)
        Route::get('/host/reward-campaigns', [RewardsController::class, 'campaigns'])->name('api.host.reward-campaigns.index');
        Route::post('/host/reward-campaigns', [RewardsController::class, 'storeCampaign'])->name('api.host.reward-campaigns.store')->middleware('account.type:event_host')->middleware('throttle:30,1');
        Route::patch('/host/reward-campaigns/{campaignId}', [RewardsController::class, 'updateCampaign'])->name('api.host.reward-campaigns.update')->middleware('throttle:60,1');
        Route::get('/host/reward-campaigns/{campaignId}/analytics', [RewardsController::class, 'campaignAnalytics'])->name('api.host.reward-campaigns.analytics');
        Route::get('/host/rewards', [RewardsController::class, 'hostRewards'])->name('api.host.rewards.index');
        Route::post('/host/rewards', [RewardsController::class, 'storeReward'])->name('api.host.rewards.store')->middleware('account.type:event_host')->middleware('throttle:30,1');

        // AI Event Co-pilot (host-facing; every route is additionally throttled and AI responses are cached)
        Route::get('/ai/status', [AICoPilotController::class, 'status'])->name('api.ai.status');
        Route::post('/ai/event-assist', [AICoPilotController::class, 'eventAssist'])->name('api.ai.event-assist')->middleware('throttle:20,1');
        Route::post('/ai/events/{eventId}/schedule', [AICoPilotController::class, 'optimizeSchedule'])->name('api.ai.schedule')->middleware(['tenant', 'throttle:20,1']);
        Route::get('/ai/events/{eventId}/performer-order', [AICoPilotController::class, 'performerOrder'])->name('api.ai.performer-order')->middleware(['tenant', 'throttle:30,1']);
        Route::get('/ai/events/{eventId}/schedule-conflicts', [AICoPilotController::class, 'scheduleConflicts'])->name('api.ai.schedule-conflicts')->middleware(['tenant', 'throttle:30,1']);
        Route::get('/ai/events/{eventId}/sales-forecast', [AICoPilotController::class, 'salesForecast'])->name('api.ai.sales-forecast')->middleware(['tenant', 'throttle:30,1']);
        Route::get('/ai/events/{eventId}/operations', [AICoPilotController::class, 'operations'])->name('api.ai.operations')->middleware(['tenant', 'throttle:30,1']);
        Route::get('/ai/events/{eventId}/report', [AICoPilotController::class, 'report'])->name('api.ai.report')->middleware(['tenant', 'throttle:20,1']);
        Route::post('/ai/events/{eventId}/marketing-copy', [AICoPilotController::class, 'marketingCopy'])->name('api.ai.marketing-copy')->middleware(['tenant', 'throttle:20,1']);

        // Host Payment Settings
        Route::get('/host/payment-settings', [HostPaymentSettingsController::class, 'index'])->name('api.host.payment-settings');
        Route::put('/host/payment-settings', [HostPaymentSettingsController::class, 'update'])->name('api.host.payment-settings.update');

        // Settlement & payout transparency (scoped to the caller's organizers)
        Route::get('/host/settlements', [SettlementController::class, 'index'])->name('api.host.settlements.index')->middleware('account.type:event_host');
        Route::get('/host/settlements/{settlementId}', [SettlementController::class, 'show'])->name('api.host.settlements.show')->middleware('account.type:event_host')->middleware('tenant:record');

        // Event Host worker assignments & staff claim code verification
        Route::get('/host/events/{event}/staff', [StaffAssignmentController::class, 'showEventStaff'])->name('api.host.events.staff')->middleware('tenant');
        Route::post('/host/events/{event}/staff/verify-code', [StaffAssignmentController::class, 'verifyClaimCode'])->name('api.host.events.staff.verify-code')->middleware(['tenant', 'throttle:20,1']);
        Route::post('/host/events/{event}/staff/assign', [StaffAssignmentController::class, 'assignStaff'])->name('api.host.events.staff.assign')->middleware('tenant');
        Route::post('/host/events/{event}/staff/{assignment}/revoke', [StaffAssignmentController::class, 'revokeAssignment'])->name('api.host.events.staff.revoke')->middleware('tenant');
        Route::post('/staff-codes/generate', [StaffAssignmentController::class, 'generateClaimCode'])->name('api.staff-codes.generate')->middleware('throttle:10,1');
        Route::post('/staff-codes/{id}/revoke', [StaffAssignmentController::class, 'revokeClaimCode'])->name('api.staff-codes.revoke');
        Route::post('/staff/assignments/{id}/accept', [StaffAssignmentController::class, 'acceptAssignment'])->name('api.staff.assignments.accept');
        Route::post('/staff/assignments/{id}/decline', [StaffAssignmentController::class, 'declineAssignment'])->name('api.staff.assignments.decline');

        // Attendee requests: Event Host applications, government ID verifications, and order disputes
        Route::get('/host-applications', [SupportRequestsController::class, 'myHostApplications'])->name('api.host-applications.mine');
        Route::post('/host-applications', [SupportRequestsController::class, 'submitHostApplication'])->name('api.host-applications.store')->middleware('throttle:5,1');
        Route::get('/host-verifications/status', [HostIdentityVerificationController::class, 'status'])->name('api.host-verifications.status');
        Route::post('/host-verifications', [HostIdentityVerificationController::class, 'store'])->name('api.host-verifications.store')->middleware('throttle:identity-verification');
        Route::get('/disputes', [SupportRequestsController::class, 'myDisputes'])->name('api.disputes.mine');
        Route::post('/disputes', [SupportRequestsController::class, 'submitDispute'])->name('api.disputes.store')->middleware('throttle:10,1');

        // Administrator review (System Administrators also pass this gate)
        Route::prefix('admin')->middleware([EnsureAccountType::class.':admin', 'two-factor.enrolled'])->group(function () {
            Route::get('/host-applications', [SupportRequestsController::class, 'adminHostApplications'])->name('api.admin.host-applications');
            Route::post('/host-applications/{id}/approve', [SupportRequestsController::class, 'approveHostApplication'])->name('api.admin.host-applications.approve');
            Route::post('/host-applications/{id}/reject', [SupportRequestsController::class, 'rejectHostApplication'])->name('api.admin.host-applications.reject');
            Route::get('/host-verifications', [HostIdentityVerificationController::class, 'indexAdmin'])->name('api.admin.host-verifications.index');
            Route::post('/host-verifications/breach-lockdown', [HostIdentityVerificationController::class, 'breachLockdown'])->name('api.admin.host-verifications.breach-lockdown')->middleware('throttle:identity-verification');
            Route::post('/host-verifications/{verification}/status', [HostIdentityVerificationController::class, 'updateStatus'])->name('api.admin.host-verifications.status')->middleware('throttle:identity-verification');
            Route::post('/host-verifications/{verification}/signed-link', [HostIdentityVerificationController::class, 'issueTemporaryLink'])->name('api.admin.host-verifications.signed-link')->middleware('throttle:identity-verification');
            Route::get('/disputes', [SupportRequestsController::class, 'adminDisputes'])->name('api.admin.disputes');
            Route::post('/disputes/{id}/status', [SupportRequestsController::class, 'updateDispute'])->name('api.admin.disputes.status');
        });
    });
});

// Public Event Detail - registered last so the {id} wildcard cannot shadow static paths such as /events/create
Route::get('/events/{id}', [EventController::class, 'show'])->name('events.show');
// A name badge's QR: signed, shows the name and ticket type only, never admits anyone.
Route::get('/badges/{ticket}', [NameBadgeController::class, 'verify'])->name('badges.verify')->middleware(['signed', 'throttle:60,1']);

// Administration console (permission-scoped platform oversight)
require __DIR__.'/admin.php';

// Customer ordering flow (tickets, food, checkout, digital ticket)
require __DIR__.'/customer.php';
