<?php

use App\Http\Controllers\Api\LocationCatalogController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\CalendarIntegrationController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventInquiryController;
use App\Http\Controllers\EventQrController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LegalPageController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\MobileAnalyticsController;
use App\Http\Controllers\MobileController;
use App\Http\Controllers\NotificationWebhookController;
use App\Http\Controllers\OrganizerStorefrontController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\PerformanceVitalsController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\RestaurantOrderController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\WidgetController;
use App\Http\Middleware\VerifyEmailWebhookSignature;
use App\Http\Middleware\VerifyTwilioSignature;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
| Public pages: discovery, legal and company pages, sitemaps, calendar files, embeds and beacons, and
| signature-verified provider webhooks. No account needed.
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
// Restaurant ordering against the organizer's standing menu (pickup/delivery/preorder; guests welcome).
Route::get('/organizers/{slug}/order', [RestaurantOrderController::class, 'create'])->name('organizers.order.create')->middleware('throttle:60,1');
Route::post('/organizers/{slug}/order', [RestaurantOrderController::class, 'place'])->name('organizers.order.place')->middleware('throttle:30,1');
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
